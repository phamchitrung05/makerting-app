<?php

namespace Modules\OmniInbox\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\OmniInbox\Contracts\OAuthCapableDriverContract;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\OmniInbox\Enums\ChannelAuthType;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\ConversationOutcome;
use Modules\OmniInbox\Enums\ConversationStatus;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Http\Requests\StoreInboxChannelRequest;
use Modules\OmniInbox\Http\Requests\UpdateInboxChannelRequest;
use Modules\OmniInbox\Http\Resources\InboxChannelResource;
use Modules\AiAgentStudio\Ai\Presets\CentralAssistantPreset;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\Identity\Models\User;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Services\ChannelTokenService;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\WritingStyle\Models\WritingProfile;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller CRUD kênh kết nối & cấp options cho OmniInbox.
 * =====================================================================
 *
 * Quản lý danh sách kênh kết nối (Facebook Messenger, Zalo OA, Website Chat),
 * lưu credentials mã hóa qua `ChannelTokenService`, kiểm tra kết nối trực tiếp
 * qua driver và trả metadata cấu hình dùng chung cho UI Admin.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(...): inject `ChannelTokenService`, `InboxDriverManager`, `OmniInboxConfigService`.
 * - options(): trả danh sách enum nền tảng, trạng thái, AI modes, WritingProfile, VisualStyle, AI Agents & global defaults.
 * - index(Request $request): lọc danh sách kênh theo `platform`, `status`, `search`.
 * - store(StoreInboxChannelRequest $request): tạo mới kênh kết nối kèm mã hóa credentials trong transaction.
 * - show(Request $request, InboxChannel $channel): trả chi tiết một kênh kèm đếm hội thoại.
 * - update(UpdateInboxChannelRequest $request, InboxChannel $channel): cập nhật kênh và merge credentials mới.
 * - destroy(InboxChannel $channel): xóa mềm kênh kết nối.
 * - testConnection(Request $request, InboxChannel $channel): kiểm tra kết nối qua driver nền tảng và đồng bộ avatar/Page ID.
 * - oauthRedirect(Request $request, InboxChannel $channel): tạo URL chuyển hướng ủy quyền OAuth cho Zalo OA.
 * - oauthCallback(Request $request, string $platform): nhận callback OAuth, đổi code lấy token và lưu mã hóa.
 * - refreshToken(Request $request, InboxChannel $channel): làm mới Access Token chủ động qua Refresh Token.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP requests quản lý kênh kết nối OmniInbox (`auth:sanctum`).
 * - OUTPUT: JSON chuẩn `BaseResponse` bọc `InboxChannelResource` hoặc options cấu hình.
 * =====================================================================
 */
class InboxChannelController extends Controller
{
    /**
     * CHỨC NĂNG: Khởi tạo controller với token service, driver manager và config service.
     * INPUT: ChannelTokenService $tokens, InboxDriverManager $drivers, OmniInboxConfigService $config.
     * OUTPUT: instance controller.
     */
    public function __construct(
        protected readonly ChannelTokenService $tokens,
        protected readonly InboxDriverManager $drivers,
        protected readonly OmniInboxConfigService $config,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Cung cấp toàn bộ danh mục options và giá trị mặc định cho UI OmniInbox.
     * =====================================================================
     *
     * INPUT:
     * - Không có.
     *
     * OUTPUT:
     * - JsonResponse: `platforms`, `auth_types`, `channel_statuses`, `conversation_statuses`,
     *   `ai_modes`, `outcomes`, `writing_profiles`, `visual_styles`, `ai_agents` và `defaults`.
     * =====================================================================
     */
    public function options(): JsonResponse
    {
        $writingProfiles = class_exists(WritingProfile::class)
            ? WritingProfile::query()->usable()->orderBy('name')->get(['id', 'name', 'content_type'])->toArray()
            : [];

        $visualStyles = class_exists(VisualStyle::class)
            ? VisualStyle::query()->enabled()->orderBy('name')->get(['id', 'name', 'status'])->toArray()
            : [];

        $aiAgents = [];
        if (class_exists(AiAgent::class)) {
            $aiAgents = AiAgent::query()
                ->active()
                ->where('module_scope', AiAgent::SCOPE_OMNI_INBOX)
                ->orderByDesc('is_system')
                ->orderBy('name')
                ->get(['id', 'code', 'name', 'module_scope', 'is_system'])
                ->toArray();
        }
        if (class_exists(AgentPresetRegistry::class) && app()->bound(AgentPresetRegistry::class)) {
            $existingCodes = array_column($aiAgents, 'code');
            foreach (app(AgentPresetRegistry::class)->all() as $preset) {
                if ($preset->moduleScope() === AiAgent::SCOPE_OMNI_INBOX && ! in_array($preset->code(), $existingCodes, true)) {
                    $def = $preset->definition();
                    array_unshift($aiAgents, [
                        'id'           => null,
                        'code'         => $preset->code(),
                        'name'         => (string) ($def['name'] ?? $preset->code()),
                        'module_scope' => $preset->moduleScope(),
                        'is_system'    => true,
                    ]);
                }
            }
        }

        $executiveAgent = [
            'code' => class_exists(CentralAssistantPreset::class) ? CentralAssistantPreset::CODE : 'studio.central_assistant',
            'name' => 'Trợ lý Điều hành Trung tâm (Center Agent)',
        ];
        if (class_exists(AiAgent::class) && class_exists(CentralAssistantPreset::class)) {
            $execRecord = AiAgent::query()
                ->where('code', CentralAssistantPreset::CODE)
                ->first(['code', 'name']);
            if ($execRecord !== null) {
                $executiveAgent = [
                    'code' => $execRecord->code,
                    'name' => $execRecord->name,
                ];
            }
        }

        return BaseResponse::success([
            'platforms' => array_map(static fn (InboxPlatform $p): array => [
                'value'          => $p->value,
                'label'          => $p->label(),
                'icon'           => $p->icon(),
                'color'          => $p->color(),
                'phase1_ready'   => $p->isImplementedInPhase1(),
                'is_ready'       => $p->isImplemented(),
            ], InboxPlatform::cases()),
            'auth_types' => array_map(static fn (ChannelAuthType $a): array => [
                'value' => $a->value,
                'label' => $a->label(),
            ], ChannelAuthType::cases()),
            'channel_statuses' => array_map(static fn (ChannelStatus $s): array => [
                'value' => $s->value,
                'label' => $s->label(),
            ], ChannelStatus::cases()),
            'conversation_statuses' => array_map(static fn (ConversationStatus $s): array => [
                'value' => $s->value,
                'label' => $s->label(),
            ], ConversationStatus::cases()),
            'ai_modes' => array_map(static fn (ConversationAiMode $m): array => [
                'value' => $m->value,
                'label' => $m->label(),
            ], ConversationAiMode::cases()),
            'outcomes' => array_map(static fn (ConversationOutcome $o): array => [
                'value' => $o->value,
                'label' => $o->label(),
            ], ConversationOutcome::cases()),
            'writing_profiles' => $writingProfiles,
            'visual_styles'    => $visualStyles,
            'ai_agents'        => $aiAgents,
            'executive_agent'  => $executiveAgent,
            'admin_users'      => class_exists(User::class)
                ? User::query()->orderBy('name')->get(['id', 'name', 'email'])->toArray()
                : [],
            'defaults'         => $this->config->globalDefaults(),
        ], 'Lấy cấu hình OmniInbox thành công');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Liệt kê các kênh kết nối kèm số lượng hội thoại và bộ lọc tìm kiếm.
     * =====================================================================
     *
     * INPUT:
     * - $request: Request hỗ trợ query `platform`, `status`, `search`.
     *
     * OUTPUT:
     * - JsonResponse: danh sách `InboxChannelResource` sắp xếp giảm dần theo `id`.
     * =====================================================================
     */
    public function index(Request $request): JsonResponse
    {
        $query = InboxChannel::query()->withCount('conversations');

        if ($platform = trim((string) $request->query('platform', ''))) {
            $query->where('platform', $platform);
        }
        if ($status = trim((string) $request->query('status', ''))) {
            $query->where('status', $status);
        }
        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($sub) use ($search): void {
                $sub->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")
                    ->orWhere('external_channel_id', 'like', "%{$search}%");
            });
        }

        $channels = $query->orderByDesc('id')->get();

        return BaseResponse::success([
            'items' => InboxChannelResource::collection($channels)->resolve($request),
        ], 'Lấy danh sách kênh OmniInbox thành công');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo mới một kênh kết nối và mã hóa credentials vào DB.
     * =====================================================================
     *
     * INPUT:
     * - $request: StoreInboxChannelRequest đã validate tên, mã kênh, nền tảng, AI mode và credentials.
     *
     * OUTPUT:
     * - JsonResponse: HTTP 201 (`BaseResponse::created`) trả `InboxChannelResource`.
     *
     * SIDE EFFECT / TRANSACTION:
     * - Thực hiện trong `DB::transaction()`: tạo `InboxChannel` (tự sinh `code` slug nếu trống)
     *   và gọi `ChannelTokenService::writeCredentials()` với `$merge = false`.
     * =====================================================================
     */
    public function store(StoreInboxChannelRequest $request): JsonResponse
    {
        $data = $request->validated();
        $userId = $request->user()?->id;

        $channel = DB::transaction(function () use ($data, $userId): InboxChannel {
            $code = trim((string) ($data['code'] ?? ''));
            if ($code === '') {
                $base = Str::slug((string) $data['name']);
                $code = ($base !== '' ? Str::limit($base, 48, '') : 'channel') . '-' . Str::lower(Str::random(6));
            }

            $externalChannelId = isset($data['external_channel_id']) ? trim((string) $data['external_channel_id']) ?: null : null;
            $this->releaseArchivedExternalChannelId((string) $data['platform'], $externalChannelId);

            /** @var InboxChannel $channel */
            $channel = InboxChannel::query()->create([
                'code'                       => $code,
                'platform'                   => $data['platform'],
                'auth_type'                  => $data['auth_type'] ?? ChannelAuthType::Token->value,
                'oauth_client_app_id'        => $data['oauth_client_app_id'] ?? null,
                'channel_group_id'           => $data['channel_group_id'] ?? null,
                'external_channel_id'        => $externalChannelId,
                'name'                       => trim((string) $data['name']),
                'default_ai_mode'            => $data['default_ai_mode'] ?? $this->config->defaultAiMode(),
                'default_writing_profile_id' => $data['default_writing_profile_id'] ?? null,
                'default_visual_style_id'    => $data['default_visual_style_id'] ?? null,
                'settings_json'              => $this->normalizeChannelSettings(
                    is_array($data['settings_json'] ?? null)
                        ? $data['settings_json']
                        : [
                            'debounce_seconds'    => $this->config->debounceSeconds(),
                            'human_pause_minutes' => $this->config->humanPauseMinutes(),
                        ]
                ),
                'status'                     => $data['status'] ?? ChannelStatus::Active->value,
                'created_by'                 => $userId,
                'updated_by'                 => $userId,
            ]);

            if (! empty($data['credentials']) && is_array($data['credentials'])) {
                $this->tokens->writeCredentials($channel, $data['credentials'], false);
            }

            return $channel->fresh()->loadCount('conversations');
        });

        return BaseResponse::created(
            (new InboxChannelResource($channel))->resolve($request),
            'Tạo kênh kết nối thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy thông tin chi tiết một kênh kết nối kèm số hội thoại.
     * =====================================================================
     *
     * INPUT:
     * - $request: Request.
     * - $channel: InboxChannel cần xem.
     *
     * OUTPUT:
     * - JsonResponse: `InboxChannelResource` đã che giấu secret.
     * =====================================================================
     */
    public function show(Request $request, InboxChannel $channel): JsonResponse
    {
        $channel->loadCount('conversations');

        return BaseResponse::success(
            (new InboxChannelResource($channel))->resolve($request),
            'Lấy chi tiết kênh thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cập nhật cấu hình kênh kết nối và merge credentials mới (nếu gửi lên).
     * =====================================================================
     *
     * INPUT:
     * - $request: UpdateInboxChannelRequest đã validate.
     * - $channel: InboxChannel cần cập nhật.
     *
     * OUTPUT:
     * - JsonResponse: `InboxChannelResource` sau khi làm mới dữ liệu.
     *
     * SIDE EFFECT / TRANSACTION:
     * - Trong `DB::transaction()`: cập nhật các trường cấu hình, merge `settings_json` và
     *   gọi `ChannelTokenService::writeCredentials(..., merge: true)` nếu có credentials mới.
     * =====================================================================
     */
    public function update(UpdateInboxChannelRequest $request, InboxChannel $channel): JsonResponse
    {
        $data = $request->validated();
        $userId = $request->user()?->id;

        $updated = DB::transaction(function () use ($channel, $data, $userId): InboxChannel {
            $updates = ['updated_by' => $userId];
            foreach ([
                'name',
                'auth_type',
                'oauth_client_app_id',
                'channel_group_id',
                'external_channel_id',
                'default_ai_mode',
                'default_writing_profile_id',
                'default_visual_style_id',
                'status',
            ] as $field) {
                if (array_key_exists($field, $data)) {
                    $updates[$field] = is_string($data[$field]) ? trim($data[$field]) : $data[$field];
                }
            }

            if (array_key_exists('external_channel_id', $updates)) {
                $updates['external_channel_id'] = trim((string) ($updates['external_channel_id'] ?? '')) ?: null;
                $this->releaseArchivedExternalChannelId((string) $channel->platform, $updates['external_channel_id']);
            }

            if (array_key_exists('settings_json', $data) && is_array($data['settings_json'])) {
                $updates['settings_json'] = $this->normalizeChannelSettings(
                    array_merge($channel->settings_json ?? [], $data['settings_json'])
                );
            }

            $channel->fill($updates)->save();

            if (! empty($data['credentials']) && is_array($data['credentials'])) {
                $this->tokens->writeCredentials($channel, $data['credentials'], true);
            }

            return $channel->fresh()->loadCount('conversations');
        });

        return BaseResponse::success(
            (new InboxChannelResource($updated))->resolve($request),
            'Cập nhật kênh kết nối thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa mềm kênh kết nối khỏi danh sách hoạt động.
     * =====================================================================
     *
     * INPUT:
     * - $channel: InboxChannel cần xóa.
     *
     * OUTPUT:
     * - JsonResponse: HTTP 204 No Content.
     *
     * SIDE EFFECT:
     * - Đặt `deleted_at` trên bảng `inbox_channels`.
     * =====================================================================
     */
    public function destroy(InboxChannel $channel): JsonResponse
    {
        // Giải phóng cặp (platform, external_channel_id) khỏi ràng buộc UNIQUE khi xóa mềm để có thể kết nối lại sau này.
        if ($channel->external_channel_id !== null && $channel->external_channel_id !== '') {
            $settings = $channel->settings_json ?? [];
            $settings['archived_external_channel_id'] = $channel->external_channel_id;
            $channel->forceFill([
                'external_channel_id' => null,
                'settings_json'       => $settings,
            ])->save();
        }

        $channel->delete();

        return BaseResponse::noContent();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra kết nối API trực tiếp với nền tảng ngoài cho kênh.
     * =====================================================================
     *
     * INPUT:
     * - $request: Request.
     * - $channel: InboxChannel cần kiểm tra token/profile.
     *
     * OUTPUT:
     * - JsonResponse: `test_result` + `channel` nếu thành công, hoặc lỗi 422 nếu nền tảng chưa hỗ trợ / token lỗi.
     *
     * SIDE EFFECT:
     * - Gọi HTTP ra nền tảng qua driver; cập nhật `external_channel_id`, `avatar_url` và đặt `status = active` nếu đọc được profile.
     * =====================================================================
     */
    public function testConnection(Request $request, InboxChannel $channel): JsonResponse
    {
        if (! $this->drivers->supports((string) $channel->platform)) {
            return BaseResponse::error("Nền tảng [{$channel->platform}] chưa hỗ trợ kiểm tra kết nối ở Phase 1.", 422);
        }

        $result = $this->drivers->driver((string) $channel->platform)->testConnection($channel);
        if (! $result['ok']) {
            return BaseResponse::error($result['message'], 422, [], $result);
        }

        if (! empty($result['profile']['id'])) {
            $resolvedExtId = $channel->external_channel_id ?: (string) $result['profile']['id'];
            $this->releaseArchivedExternalChannelId((string) $channel->platform, $resolvedExtId);
            $channel->forceFill([
                'external_channel_id' => $resolvedExtId,
                'avatar_url'          => $result['profile']['avatar_url'] ?? $channel->avatar_url,
                'status'              => ChannelStatus::Active->value,
            ])->save();
        }

        return BaseResponse::success([
            'test_result' => $result,
            'channel'     => (new InboxChannelResource($channel->fresh()->loadCount('conversations')))->resolve($request),
        ], $result['message']);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Sinh URL chuyển hướng OAuth (hỗ trợ PKCE) cho kênh hỗ trợ `OAuthCapableDriverContract`.
     * =====================================================================
     *
     * INPUT:
     * - $request: Request.
     * - $channel: InboxChannel cần kết nối OAuth (vd Zalo OA).
     *
     * OUTPUT:
     * - JsonResponse: `redirect_url`, `state`, `callback_url` hoặc lỗi 422.
     *
     * SIDE EFFECT:
     * - Lưu phiên state vào Cache 15 phút (`omni-inbox:oauth-state:{state}`) để đối chiếu ở callback.
     * =====================================================================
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
     * =====================================================================
     * CHỨC NĂNG: Xử lý OAuth callback từ nền tảng ngoài, đổi `code` lấy token
     * và lưu mã hóa vào `InboxChannel`.
     * =====================================================================
     *
     * INPUT:
     * - $request: Request chứa `code`, `state`, `oa_id` (từ Zalo/Meta redirect).
     * - $platform: mã nền tảng (`zalo_oa`).
     *
     * OUTPUT:
     * - RedirectResponse về trang `/admin/omni-inbox/channels` kèm query `oauth_status`,
     *   hoặc JsonResponse nếu request yêu cầu JSON (`Accept: application/json`).
     *
     * SIDE EFFECT:
     * - Lưu `access_token`, `refresh_token`, `token_expires_at`, `refresh_token_expires_at`,
     *   `external_channel_id` (nếu Zalo trả `oa_id`) và cập nhật profile OA.
     * =====================================================================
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

        // Đồng bộ ngay hồ sơ OA (tên, avatar_url) sau khi nhận token mới.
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

        return redirect()->to(url('/admin/omni-inbox/channels') . '?' . http_build_query([
            'oauth_status' => 'success',
            'channel_id'   => $fresh->id,
            'channel_name' => $fresh->name,
        ]));
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Ép làm mới Access Token qua Refresh Token ngay lập tức cho kênh OAuth.
     * =====================================================================
     *
     * INPUT:
     * - $request: Request.
     * - $channel: InboxChannel cần gia hạn token.
     *
     * OUTPUT:
     * - JsonResponse: `InboxChannelResource` đã cập nhật `token_expires_at` hoặc lỗi 422.
     * =====================================================================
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

    /**
     * CHỨC NĂNG: Trả phản hồi lỗi cho luồng OAuth callback (JSON hoặc Redirect kèm thông báo lỗi).
     * INPUT: Request $request, string $message. OUTPUT: JsonResponse|RedirectResponse.
     */
    private function oauthCallbackFailure(Request $request, string $message): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return BaseResponse::error($message, 422);
        }

        return redirect()->to(url('/admin/omni-inbox/channels') . '?' . http_build_query([
            'oauth_status'  => 'error',
            'oauth_message' => $message,
        ]));
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa các khóa text tùy chọn trong `settings_json` của kênh (trim khoảng trắng và chuyển chuỗi rỗng thành null).
     * INPUT: array<string, mixed> $settings.
     * OUTPUT: array<string, mixed>.
     */
    private function normalizeChannelSettings(array $settings): array
    {
        foreach (['ai_persona_name', 'ai_agent_preset_key'] as $optionalTextKey) {
            if (array_key_exists($optionalTextKey, $settings)) {
                $normalized = trim((string) ($settings[$optionalTextKey] ?? ''));
                $settings[$optionalTextKey] = $normalized !== '' ? $normalized : null;
            }
        }

        if (array_key_exists('is_executive_channel', $settings)) {
            $settings['is_executive_channel'] = filter_var($settings['is_executive_channel'], FILTER_VALIDATE_BOOLEAN);
        }

        if (! empty($settings['is_executive_channel'])) {
            // Kênh Điều hành Nội bộ dùng duy nhất Center Agent, xóa `ai_agent_preset_key` tư vấn.
            $settings['ai_agent_preset_key'] = null;
        }

        if (array_key_exists('executive_admin_user_id', $settings)) {
            $rawId = $settings['executive_admin_user_id'];
            $settings['executive_admin_user_id'] = is_numeric($rawId) && (int) $rawId > 0 ? (int) $rawId : null;
        }

        return $settings;
    }

    /**
     * CHỨC NĂNG: Giải phóng `external_channel_id` đang bị bản ghi đã xóa mềm nắm giữ để tránh lỗi SQL 1062 khi kết nối lại.
     * INPUT: string $platform, ?string $externalChannelId. OUTPUT: void.
     */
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
