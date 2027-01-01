<?php

namespace Modules\OmniInbox\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\OmniInbox\Contracts\OAuthCapableDriverContract;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\OmniInbox\Enums\ChannelAuthType;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Http\Resources\InboxChannelResource;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Services\ChannelTokenService;
use Modules\Settings\Services\AdminPathResolver;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller xử lý luồng OAuth & Refresh Token cho các
 * kênh OmniInbox (`ChannelOAuthController`) tách khỏi `InboxChannelController`.
 * =====================================================================
 */
class ChannelOAuthController extends Controller
{
    public function __construct(
        protected readonly ChannelTokenService $tokens,
        protected readonly InboxDriverManager $drivers,
        protected readonly AdminPathResolver $adminPaths,
    ) {}

    /**
     * CHỨC NĂNG: Sinh URL chuyển hướng OAuth (hỗ trợ PKCE) cho kênh hỗ trợ OAuth.
     */
    public function oauthRedirect(Request $request, InboxChannel $channel): JsonResponse
    {
        if (! $this->drivers->supports((string) $channel->platform)) {
            return BaseResponse::error("Nền tảng [{$channel->platform}] chưa hỗ trợ kết nối OAuth.", 422);
        }

        $driver = $this->drivers->driver((string) $channel->platform);
        if (! $driver instanceof OAuthCapableDriverContract) {
            return BaseResponse::error("Nền tảng [{$channel->platform}] không sử dụng luồng OAuth.", 422);
        }

        $state = Str::random(32);

        try {
            $redirectUrl = $driver->buildOAuthRedirectUrl($channel, $state);
        } catch (\Throwable $e) {
            return BaseResponse::error($e->getMessage(), 422);
        }

        Cache::put("omni-inbox:oauth-state:{$state}", [
            'channel_id' => $channel->id,
            'platform'   => (string) $channel->platform,
            'user_id'    => $request->user()?->id,
        ], now()->addMinutes(15));

        return BaseResponse::success([
            'redirect_url' => $redirectUrl,
            'state'        => $state,
            'callback_url' => url("/api/v1/admin/omni-inbox/channels/oauth/{$channel->platform}/callback"),
        ], 'Tạo liên kết ủy quyền OAuth thành công');
    }

    /**
     * CHỨC NĂNG: Xử lý OAuth callback từ nền tảng ngoài, đổi `code` lấy token và lưu mã hóa.
     */
    public function oauthCallback(Request $request, string $platform): JsonResponse|RedirectResponse
    {
        $error = trim((string) ($request->query('error_description') ?? $request->query('error') ?? ''));
        if ($error !== '') {
            return $this->oauthCallbackFailure($request, "Ủy quyền OAuth bị từ chối: {$error}");
        }

        $code = trim((string) $request->query('code', ''));
        $state = trim((string) $request->query('state', ''));
        if ($code === '' || $state === '') {
            return $this->oauthCallbackFailure($request, 'Thiếu mã xác thực code hoặc state từ nền tảng.');
        }

        $statePayload = Cache::pull("omni-inbox:oauth-state:{$state}");
        if (! is_array($statePayload) || ($statePayload['platform'] ?? null) !== $platform) {
            return $this->oauthCallbackFailure($request, 'Phiên ủy quyền OAuth đã hết hạn hoặc không hợp lệ.');
        }

        $channel = InboxChannel::query()->find((int) ($statePayload['channel_id'] ?? 0));
        if ($channel === null || ! $this->drivers->supports($platform)) {
            return $this->oauthCallbackFailure($request, 'Không tìm thấy kênh OmniInbox tương ứng.');
        }

        $driver = $this->drivers->driver($platform);
        if (! $driver instanceof OAuthCapableDriverContract) {
            return $this->oauthCallbackFailure($request, "Nền tảng [{$platform}] không hỗ trợ OAuth.");
        }

        try {
            $tokenDto = $driver->exchangeOAuthCode($channel, $code, [
                'state' => $state,
                'oa_id' => $request->query('oa_id'),
            ]);
        } catch (\Throwable $e) {
            return $this->oauthCallbackFailure($request, $e->getMessage());
        }

        $this->tokens->writeCredentials($channel, array_merge([
            'access_token'  => $tokenDto->accessToken,
            'refresh_token' => $tokenDto->refreshToken,
        ], $tokenDto->extraCredentials));

        $oaId = trim((string) $request->query('oa_id', ''));
        $resolvedOaId = $channel->external_channel_id ?: ($oaId !== '' ? $oaId : null);
        $this->releaseArchivedExternalChannelId((string) $channel->platform, $resolvedOaId);

        $channel->forceFill([
            'auth_type'                => ChannelAuthType::OAuth->value,
            'external_channel_id'      => $resolvedOaId,
            'token_expires_at'         => $tokenDto->accessTokenExpiresAt,
            'refresh_token_expires_at' => $tokenDto->refreshTokenExpiresAt,
            'status'                   => ChannelStatus::Active->value,
        ])->save();

        $testResult = $driver->testConnection($channel->fresh());
        if (! empty($testResult['ok']) && ! empty($testResult['profile'])) {
            $profileId = $channel->external_channel_id ?: ($testResult['profile']['id'] ?? null);
            $this->releaseArchivedExternalChannelId((string) $channel->platform, is_string($profileId) ? $profileId : null);
            $channel->forceFill([
                'external_channel_id' => $profileId,
                'avatar_url'          => $testResult['profile']['avatar_url'] ?? $channel->avatar_url,
            ])->save();
        }

        $fresh = $channel->fresh()->loadCount('conversations');

        if ($request->expectsJson()) {
            return BaseResponse::success([
                'channel' => (new InboxChannelResource($fresh))->resolve($request),
            ], 'Ủy quyền OAuth cho kênh thành công');
        }

        return redirect()->to(url($this->adminPaths->external('/admin/omni-inbox/channels')) . '?' . http_build_query([
            'oauth_status' => 'success',
            'channel_id'   => $fresh->id,
            'channel_name' => $fresh->name,
        ]));
    }

    /**
     * CHỨC NĂNG: Ép làm mới Access Token qua Refresh Token ngay lập tức cho kênh OAuth.
     */
    public function refreshToken(Request $request, InboxChannel $channel): JsonResponse
    {
        if (! $this->drivers->supports((string) $channel->platform)) {
            return BaseResponse::error("Nền tảng [{$channel->platform}] chưa hỗ trợ.", 422);
        }

        $driver = $this->drivers->driver((string) $channel->platform);
        if (! $driver instanceof OAuthCapableDriverContract) {
            return BaseResponse::error("Kênh [{$channel->name}] không sử dụng OAuth Refresh Token.", 422);
        }

        try {
            $this->tokens->refreshAccessToken($channel, true);
        } catch (\Throwable $e) {
            return BaseResponse::error('Làm mới token thất bại: ' . $e->getMessage(), 422);
        }

        return BaseResponse::success([
            'channel' => (new InboxChannelResource($channel->fresh()->loadCount('conversations')))->resolve($request),
        ], 'Đã làm mới Access Token thành công');
    }

    private function oauthCallbackFailure(Request $request, string $message): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return BaseResponse::error($message, 422);
        }

        return redirect()->to(url($this->adminPaths->external('/admin/omni-inbox/channels')) . '?' . http_build_query([
            'oauth_status'  => 'error',
            'oauth_message' => $message,
        ]));
    }

    private function releaseArchivedExternalChannelId(string $platform, ?string $externalChannelId): void
    {
        if ($externalChannelId === null || $externalChannelId === '') {
            return;
        }

        InboxChannel::onlyTrashed()
            ->where('platform', $platform)
            ->where('external_channel_id', $externalChannelId)
            ->get()
            ->each(function (InboxChannel $trashed): void {
                $settings = $trashed->settings_json ?? [];
                $settings['archived_external_channel_id'] = $trashed->external_channel_id;
                $trashed->forceFill([
                    'external_channel_id' => null,
                    'settings_json'       => $settings,
                ])->save();
            });
    }
}
