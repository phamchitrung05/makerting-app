<?php

namespace Modules\OmniInbox\Drivers;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Modules\Core\Services\CredentialVault;
use Modules\OmniInbox\Contracts\InboxChannelDriverContract;
use Modules\OmniInbox\Contracts\OAuthCapableDriverContract;
use Modules\OmniInbox\Drivers\Zalo\ZaloOaOAuthClient;
use Modules\OmniInbox\Drivers\Zalo\ZaloOaWebhookParser;
use Modules\OmniInbox\DTOs\ChannelTokenDto;
use Modules\OmniInbox\DTOs\OutboundMessageDto;
use Modules\OmniInbox\DTOs\ReplyWindowStatusDto;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Services\ChannelTokenService;
use RuntimeException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Driver Facade tích hợp Zalo Official Account (OA v3 & OAuth v4 PKCE).
 * =====================================================================
 * Giữ nguyên toàn bộ hợp đồng `InboxChannelDriverContract`, `OAuthCapableDriverContract`
 * và `hasWebhookSecret()`; ủy quyền OAuth v4 PKCE sang `ZaloOaOAuthClient` và
 * xác thực/bóc tách Webhook sang `ZaloOaWebhookParser`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - platform() / checkReplyWindow() / send() / testConnection() / fetchSenderProfile() : Giao tiếp OpenAPI Zalo OA.
 * - buildOAuthRedirectUrl() / exchangeOAuthCode() / refreshToken() : Ủy quyền sang ZaloOaOAuthClient.
 * - verifyWebhook() / parseWebhook() / hasWebhookSecret()          : Ủy quyền sang ZaloOaWebhookParser.
 * - postCsMessage() / apiUrl()                                     : Helper gọi Zalo OpenAPI.
 * =====================================================================
 */
class ZaloOaDriver implements InboxChannelDriverContract, OAuthCapableDriverContract
{
    private readonly ZaloOaOAuthClient $oauth;
    private readonly ZaloOaWebhookParser $webhook;

    /**
     * CHỨC NĂNG: Khởi tạo driver Zalo OA với ChannelTokenService, CredentialVault và 2 sub-client tùy chọn.
     * INPUT: ChannelTokenService $tokens, CredentialVault $vault, ?ZaloOaOAuthClient $oauth, ?ZaloOaWebhookParser $webhook.
     * OUTPUT: instance driver.
     */
    public function __construct(
        protected readonly ChannelTokenService $tokens,
        protected readonly CredentialVault $vault,
        ?ZaloOaOAuthClient $oauth = null,
        ?ZaloOaWebhookParser $webhook = null,
    ) {
        $this->oauth = $oauth ?? new ZaloOaOAuthClient($tokens, $vault);
        $this->webhook = $webhook ?? new ZaloOaWebhookParser($tokens);
    }

    /**
     * CHỨC NĂNG: Trả về mã nền tảng tương ứng trong enum `InboxPlatform`.
     * INPUT: không. OUTPUT: string ('zalo_oa').
     */
    public function platform(): string
    {
        return InboxPlatform::ZaloOa->value;
    }

    /**
     * CHỨC NĂNG: Tạo URL chuyển hướng admin OA sang màn hình ủy quyền OAuth v4 PKCE của Zalo.
     * INPUT: InboxChannel $channel, string $state. OUTPUT: string URL ủy quyền.
     */
    public function buildOAuthRedirectUrl(InboxChannel $channel, string $state): string
    {
        return $this->oauth->buildOAuthRedirectUrl($channel, $state);
    }

    /**
     * CHỨC NĂNG: Đổi Authorization Code lấy OA Access Token (25h) & Refresh Token (3 tháng).
     * INPUT: InboxChannel $channel, string $code, array<string, mixed> $params. OUTPUT: ChannelTokenDto.
     *
     * @param  array<string, mixed>  $params
     */
    public function exchangeOAuthCode(InboxChannel $channel, string $code, array $params = []): ChannelTokenDto
    {
        return $this->oauth->exchangeOAuthCode($channel, $code, $params);
    }

    /**
     * CHỨC NĂNG: Làm mới OA Access Token bằng Refresh Token dùng 1 lần của Zalo OAuth v4.
     * INPUT: InboxChannel $channel, string $refreshToken. OUTPUT: ChannelTokenDto.
     */
    public function refreshToken(InboxChannel $channel, string $refreshToken): ChannelTokenDto
    {
        return $this->oauth->refreshToken($channel, $refreshToken);
    }

    /**
     * CHỨC NĂNG: Xác minh chữ ký Webhook Zalo OA qua header `X-ZEvent-Signature` hoặc GET ping.
     * INPUT: InboxChannel $channel, Request $request. OUTPUT: bool.
     */
    public function verifyWebhook(InboxChannel $channel, Request $request): bool
    {
        return $this->webhook->verifyWebhook($channel, $request);
    }

    /**
     * CHỨC NĂNG: Bóc tách payload Webhook Zalo OA (`user_send_*`) thành danh sách `InboundMessageDto`.
     * INPUT: InboxChannel $channel, Request $request. OUTPUT: list<InboundMessageDto>.
     *
     * @return list<\Modules\OmniInbox\DTOs\InboundMessageDto>
     */
    public function parseWebhook(InboxChannel $channel, Request $request): array
    {
        return $this->webhook->parseWebhook($channel, $request);
    }

    /**
     * CHỨC NĂNG: Kiểm tra kênh Zalo OA đã cấu hình `oa_secret_key` để xác thực webhook hay chưa.
     * INPUT: InboxChannel $channel. OUTPUT: bool.
     */
    public function hasWebhookSecret(InboxChannel $channel): bool
    {
        return $this->webhook->hasWebhookSecret($channel);
    }

    /**
     * CHỨC NĂNG: Kiểm tra cửa sổ trả lời miễn phí 48 giờ của Zalo OA kể từ tin nhắn cuối của khách.
     * INPUT: InboxChannel $channel, InboxConversation $conversation. OUTPUT: ReplyWindowStatusDto.
     */
    public function checkReplyWindow(InboxChannel $channel, InboxConversation $conversation): ReplyWindowStatusDto
    {
        if ($conversation->last_customer_message_at === null) {
            return new ReplyWindowStatusDto(
                canSendFreeReply: false,
                requiresTagOrTemplate: true,
                expiresAt: null,
                reason: 'Chưa ghi nhận tin nhắn đến từ khách hàng trên Zalo OA.',
            );
        }

        $hours = (int) config('omniinbox.zalo_oa.free_window_hours', 48);
        $expiresAt = CarbonImmutable::instance($conversation->last_customer_message_at)->addHours($hours);
        $withinWindow = now()->lessThan($expiresAt);

        return new ReplyWindowStatusDto(
            canSendFreeReply: $withinWindow,
            requiresTagOrTemplate: ! $withinWindow,
            expiresAt: $expiresAt,
            reason: $withinWindow
                ? null
                : "Đã quá cửa sổ tương tác {$hours} giờ của Zalo OA kể từ tin nhắn cuối của khách.",
        );
    }

    /**
     * CHỨC NĂNG: Gửi tin nhắn chăm sóc khách hàng qua Zalo OA v3.0 (`/v3.0/oa/message/cs`).
     * INPUT: InboxChannel $channel, InboxConversation $conversation, OutboundMessageDto $message.
     * OUTPUT: array{external_message_id: ?string, delivery_status: string, raw: array<string, mixed>}.
     * EXCEPTION: RuntimeException nếu thiếu token, quá cửa sổ 48h, nội dung rỗng hoặc Zalo trả error != 0.
     *
     * @return array{external_message_id: ?string, delivery_status: string, raw: array<string, mixed>}
     */
    public function send(InboxChannel $channel, InboxConversation $conversation, OutboundMessageDto $message): array
    {
        $accessToken = $this->tokens->ensureValidAccessToken($channel);
        if ($accessToken === null) {
            throw new RuntimeException('Kênh Zalo OA chưa có Access Token hợp lệ. Vui lòng ủy quyền OAuth hoặc nhập token.');
        }

        $window = $this->checkReplyWindow($channel, $conversation);
        $allowTransaction = ! empty($message->platformOptions['allow_out_of_window']);
        if (! $window->canSendFreeReply && ! $allowTransaction) {
            throw new RuntimeException($window->reason ?? 'Ngoài cửa sổ 48 giờ của Zalo OA.');
        }

        $lastMessageId = null;
        $lastRaw = [];

        $text = trim((string) ($message->text ?? ''));
        if ($text !== '') {
            if ($message->buttons !== []) {
                $buttonHints = collect($message->buttons)
                    ->map(static fn (array $btn): string => trim((string) ($btn['title'] ?? '')) . (! empty($btn['url']) ? " ({$btn['url']})" : ''))
                    ->filter()
                    ->implode(' | ');
                if ($buttonHints !== '') {
                    $text .= "\n\n" . $buttonHints;
                }
            }

            $res = $this->postCsMessage($accessToken, [
                'recipient' => ['user_id' => $message->recipientExternalId],
                'message'   => ['text' => $text],
            ]);
            $lastMessageId = data_get($res, 'data.message_id');
            $lastRaw = $res;
        }

        foreach ($message->attachments as $att) {
            $url = trim((string) ($att['url'] ?? ''));
            $attachmentId = trim((string) ($att['attachment_id'] ?? ''));
            $attType = (string) ($att['type'] ?? 'image');

            if ($attType === 'image' && ($attachmentId !== '' || $url !== '')) {
                $element = ['media_type' => 'image'];
                if ($attachmentId !== '') {
                    $element['attachment_id'] = $attachmentId;
                } else {
                    $element['url'] = $url;
                }

                $res = $this->postCsMessage($accessToken, [
                    'recipient' => ['user_id' => $message->recipientExternalId],
                    'message'   => [
                        'attachment' => [
                            'type'    => 'template',
                            'payload' => [
                                'template_type' => 'media',
                                'elements'      => [$element],
                            ],
                        ],
                    ],
                ]);
                $lastMessageId = data_get($res, 'data.message_id') ?? $lastMessageId;
                $lastRaw = $res;
            } elseif ($url !== '') {
                $res = $this->postCsMessage($accessToken, [
                    'recipient' => ['user_id' => $message->recipientExternalId],
                    'message'   => ['text' => 'Tệp đính kèm: ' . $url],
                ]);
                $lastMessageId = data_get($res, 'data.message_id') ?? $lastMessageId;
                $lastRaw = $res;
            }
        }

        if ($lastRaw === []) {
            throw new RuntimeException('Nội dung gửi đi trống, không có văn bản hoặc tệp đính kèm.');
        }

        return [
            'external_message_id' => is_string($lastMessageId) ? $lastMessageId : null,
            'delivery_status'     => 'sent',
            'raw'                 => $lastRaw,
        ];
    }

    /**
     * CHỨC NĂNG: Kiểm tra kết nối Zalo OA và lấy hồ sơ OA qua `/v2.0/oa/getoa`.
     * INPUT: InboxChannel $channel.
     * OUTPUT: array{ok: bool, message: string, profile?: array<string, mixed>}.
     *
     * @return array{ok: bool, message: string, profile?: array<string, mixed>}
     */
    public function testConnection(InboxChannel $channel): array
    {
        try {
            $accessToken = $this->tokens->ensureValidAccessToken($channel);
        } catch (\Throwable $e) {
            return [
                'ok'      => false,
                'message' => 'Làm mới token Zalo OA thất bại: ' . $e->getMessage(),
            ];
        }

        if ($accessToken === null) {
            return [
                'ok'      => false,
                'message' => 'Chưa cấu hình Access Token hoặc chưa ủy quyền OAuth cho kênh Zalo OA.',
            ];
        }

        $timeout = (int) config('omniinbox.zalo_oa.timeout_seconds', 15);
        $response = Http::timeout($timeout)
            ->withHeaders(['access_token' => $accessToken])
            ->get($this->apiUrl('/v2.0/oa/getoa'));

        $json = $response->json();
        if ($response->successful() && is_array($json) && (int) ($json['error'] ?? -1) === 0 && is_array($json['data'] ?? null)) {
            $data = $json['data'];
            $oaId = (string) ($data['oa_id'] ?? $channel->external_channel_id ?? '');
            $oaName = (string) ($data['name'] ?? $channel->name);

            return [
                'ok'      => true,
                'message' => "Kết nối Zalo OA \"{$oaName}\" (OA ID: {$oaId}) thành công.",
                'profile' => [
                    'id'         => $oaId !== '' ? $oaId : null,
                    'name'       => $oaName,
                    'avatar_url' => isset($data['avatar']) ? (string) $data['avatar'] : null,
                ],
            ];
        }

        $errMsg = is_array($json) && ! empty($json['message'])
            ? "{$json['message']} (code " . ($json['error'] ?? '?') . ')'
            : ('HTTP ' . $response->status());

        return [
            'ok'      => false,
            'message' => "Kết nối Zalo OpenAPI thất bại: {$errMsg}",
        ];
    }

    /**
     * CHỨC NĂNG: Lấy tên hiển thị và avatar khách hàng Zalo qua `/v3.0/oa/user/detail`.
     * INPUT: InboxChannel $channel, string $zaloUserId.
     * OUTPUT: ?array{name?: ?string, avatar_url?: ?string}.
     *
     * @return array{name?: ?string, avatar_url?: ?string}|null
     */
    public function fetchSenderProfile(InboxChannel $channel, string $zaloUserId): ?array
    {
        if ($zaloUserId === '') {
            return null;
        }

        try {
            $accessToken = $this->tokens->ensureValidAccessToken($channel);
            if ($accessToken === null) {
                return null;
            }

            $response = Http::timeout(8)
                ->withHeaders(['access_token' => $accessToken])
                ->get($this->apiUrl('/v3.0/oa/user/detail'), [
                    'data' => json_encode(['user_id' => $zaloUserId], JSON_UNESCAPED_UNICODE),
                ]);

            if (! $response->successful()) {
                return null;
            }

            $json = $response->json();
            if (! is_array($json) || (int) ($json['error'] ?? -1) !== 0 || ! is_array($json['data'] ?? null)) {
                return null;
            }

            $data = $json['data'];
            $name = trim((string) (
                $data['display_name']
                ?? $data['user_alias']
                ?? data_get($data, 'shared_info.name', '')
            ));
            $avatar = $data['avatar'] ?? data_get($data, 'avatars.240') ?? data_get($data, 'avatars.120');

            return [
                'name'       => $name !== '' ? $name : null,
                'avatar_url' => is_string($avatar) && $avatar !== '' ? $avatar : null,
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * CHỨC NĂNG: Gửi POST tới Zalo Customer Service API `/v3.0/oa/message/cs` và kiểm tra mã lỗi.
     * INPUT: string $accessToken, array<string, mixed> $body.
     * OUTPUT: array<string, mixed>. EXCEPTION: RuntimeException.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function postCsMessage(string $accessToken, array $body): array
    {
        $timeout = (int) config('omniinbox.zalo_oa.timeout_seconds', 15);
        $response = Http::timeout($timeout)
            ->withHeaders(['access_token' => $accessToken])
            ->asJson()
            ->post($this->apiUrl('/v3.0/oa/message/cs'), $body);

        $json = $response->json();
        if (! $response->successful() || ! is_array($json) || (int) ($json['error'] ?? -1) !== 0) {
            $errMsg = is_array($json) && ! empty($json['message'])
                ? "{$json['message']} (error: " . ($json['error'] ?? '?') . ')'
                : ('HTTP ' . $response->status());

            throw new RuntimeException("Zalo OA gửi tin thất bại: {$errMsg}");
        }

        return $json;
    }

    /**
     * CHỨC NĂNG: Nối đường dẫn OpenAPI endpoint với base URL cấu hình của Zalo OA.
     * INPUT: string $path. OUTPUT: string.
     */
    private function apiUrl(string $path): string
    {
        $base = rtrim((string) config('omniinbox.zalo_oa.api_base_url', 'https://openapi.zalo.me'), '/');

        return $base . '/' . ltrim($path, '/');
    }
}
