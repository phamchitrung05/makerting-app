<?php

namespace Modules\OmniInbox\Drivers;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Core\Services\CredentialVault;
use Modules\OmniInbox\Contracts\InboxChannelDriverContract;
use Modules\OmniInbox\Contracts\OAuthCapableDriverContract;
use Modules\OmniInbox\DTOs\ChannelTokenDto;
use Modules\OmniInbox\DTOs\InboundMessageDto;
use Modules\OmniInbox\DTOs\OutboundMessageDto;
use Modules\OmniInbox\DTOs\ReplyWindowStatusDto;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Services\ChannelTokenService;
use RuntimeException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Driver tích hợp Zalo Official Account (Zalo OA v3 & OAuth v4 PKCE).
 * =====================================================================
 *
 * Cung cấp đầy đủ năng lực tương tác 2 chiều với Zalo OA:
 * - OAuth v4 PKCE: tạo URL ủy quyền `/v4/oa/permission`, đổi `code` -> token
 *   và xoay vòng Refresh Token dùng 1 lần tại `/v4/oa/access_token`.
 * - Webhook: xác thực chữ ký `X-ZEvent-Signature` (`sha256(app_id + rawBody + timestamp + oa_secret_key)`),
 *   bóc tách sự kiện `user_send_text`, `user_send_image`, `user_send_file`, `user_send_sticker`,
 *   `user_send_gif`, `user_send_link`, bỏ qua sự kiện `oa_send_*`.
 * - Cửa sổ trả lời: kiểm tra quy định 48 giờ miễn phí của Zalo OA.
 * - Gửi tin đi: tự động đảm bảo Access Token hợp lệ qua `ChannelTokenService::ensureValidAccessToken()`
 *   và gọi `POST /v3.0/oa/message/cs`.
 * - Hồ sơ OA & khách hàng: kiểm tra kết nối `/v2.0/oa/getoa` và lấy tên/avatar `/v3.0/oa/user/detail`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(ChannelTokenService $tokens, CredentialVault $vault): inject dịch vụ token/vault.
 * - platform(): trả mã nền tảng `zalo_oa`.
 * - buildOAuthRedirectUrl() / exchangeOAuthCode() / refreshToken(): chuẩn hóa OAuth v4 PKCE.
 * - verifyWebhook() / parseWebhook(): xác thực `X-ZEvent-Signature` & bóc tách sự kiện Webhook.
 * - checkReplyWindow() / send(): kiểm tra cửa sổ 48h và gửi tin CS v3.0.
 * - testConnection() / fetchSenderProfile(): đọc hồ sơ OA và hồ sơ khách hàng Zalo.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboxChannel` (chứa credentials/OAuthApp), `Request` webhook, `OutboundMessageDto`.
 * - OUTPUT: URL OAuth, `ChannelTokenDto`, danh sách `InboundMessageDto`, kết quả gửi/test API Zalo.
 * =====================================================================
 */
class ZaloOaDriver implements InboxChannelDriverContract, OAuthCapableDriverContract
{
    private const PKCE_CACHE_PREFIX = 'omni-inbox:zalo-pkce:';

    /**
     * CHỨC NĂNG: Khởi tạo driver Zalo OA với ChannelTokenService và CredentialVault.
     * INPUT: ChannelTokenService $tokens, CredentialVault $vault. OUTPUT: instance driver.
     */
    public function __construct(
        protected readonly ChannelTokenService $tokens,
        protected readonly CredentialVault $vault,
    ) {}

    /**
     * CHỨC NĂNG: Trả về mã nền tảng tương ứng trong enum `InboxPlatform`.
     * INPUT: không. OUTPUT: string ('zalo_oa').
     */
    public function platform(): string
    {
        return InboxPlatform::ZaloOa->value;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo URL chuyển hướng admin OA sang màn hình ủy quyền OAuth v4 PKCE của Zalo.
     * =====================================================================
     *
     * INPUT:
     * - $channel: InboxChannel Zalo OA (cung cấp `app_id` từ credentials hoặc `oauthApp`).
     * - $state: chuỗi CSRF/state ngẫu nhiên gắn với phiên kết nối.
     *
     * OUTPUT:
     * - string: URL đầy đủ `https://oauth.zaloapp.com/v4/oa/permission?...`.
     *
     * SIDE EFFECT:
     * - Lưu `code_verifier` PKCE vào Cache 15 phút (nếu controller chưa gán sẵn) theo `$state`.
     *
     * EXCEPTION:
     * - RuntimeException nếu chưa cấu hình Zalo `app_id`.
     * =====================================================================
     */
    public function buildOAuthRedirectUrl(InboxChannel $channel, string $state): string
    {
        $appId = $this->resolveAppId($channel);
        if ($appId === null) {
            throw new RuntimeException('Chưa cấu hình Zalo App ID cho kênh Zalo OA.');
        }

        $cacheKey = self::PKCE_CACHE_PREFIX . $state;
        $codeVerifier = Cache::get($cacheKey);
        if (! is_string($codeVerifier) || strlen($codeVerifier) < 43) {
            $codeVerifier = $this->generateCodeVerifier();
            Cache::put($cacheKey, $codeVerifier, now()->addMinutes(15));
        }

        $codeChallenge = $this->encodeCodeChallenge($codeVerifier);
        $redirectUri = $this->resolveRedirectUri($channel);
        $oauthBase = rtrim((string) config('omniinbox.zalo_oa.oauth_base_url', 'https://oauth.zaloapp.com'), '/');

        return $oauthBase . '/v4/oa/permission?' . http_build_query([
            'app_id'         => $appId,
            'redirect_uri'   => $redirectUri,
            'code_challenge' => $codeChallenge,
            'state'          => $state,
        ]);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đổi Authorization Code lấy OA Access Token (25h) & Refresh Token (3 tháng).
     * =====================================================================
     *
     * INPUT:
     * - $channel: InboxChannel Zalo OA.
     * - $code: mã `code` từ callback OAuth v4 của Zalo.
     * - $params: mảng phụ chứa `code_verifier` (hoặc `state` để tra cứu từ Cache).
     *
     * OUTPUT:
     * - ChannelTokenDto: chứa access_token, refresh_token và thời điểm hết hạn.
     *
     * EXCEPTION:
     * - RuntimeException nếu thiếu `app_id`, `secret_key`, `code_verifier` hoặc Zalo API trả lỗi.
     * =====================================================================
     *
     * @param  array<string, mixed>  $params
     */
    public function exchangeOAuthCode(InboxChannel $channel, string $code, array $params = []): ChannelTokenDto
    {
        $appId = $this->resolveAppId($channel);
        $secretKey = $this->resolveAppSecret($channel);
        if ($appId === null || $secretKey === null) {
            throw new RuntimeException('Thiếu Zalo App ID hoặc App Secret / OA Secret Key để đổi token.');
        }

        $codeVerifier = isset($params['code_verifier']) ? trim((string) $params['code_verifier']) : '';
        if ($codeVerifier === '' && ! empty($params['state'])) {
            $cached = Cache::pull(self::PKCE_CACHE_PREFIX . (string) $params['state']);
            $codeVerifier = is_string($cached) ? $cached : '';
        }
        if ($codeVerifier === '') {
            throw new RuntimeException('Thiếu PKCE code_verifier hợp lệ hoặc phiên ủy quyền đã hết hạn.');
        }

        $payload = $this->requestOAuthToken($secretKey, [
            'app_id'        => $appId,
            'code'          => $code,
            'code_verifier' => $codeVerifier,
            'grant_type'    => 'authorization_code',
        ]);

        return $this->mapTokenDto($payload);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Làm mới OA Access Token bằng Refresh Token (chỉ dùng 1 lần của Zalo v4).
     * =====================================================================
     *
     * INPUT:
     * - $channel: InboxChannel Zalo OA.
     * - $refreshToken: refresh token hiện tại.
     *
     * OUTPUT:
     * - ChannelTokenDto: access_token mới + refresh_token mới vừa được xoay vòng.
     *
     * EXCEPTION:
     * - RuntimeException nếu thiếu `app_id`/`secret_key` hoặc Zalo từ chối refresh.
     * =====================================================================
     */
    public function refreshToken(InboxChannel $channel, string $refreshToken): ChannelTokenDto
    {
        $appId = $this->resolveAppId($channel);
        $secretKey = $this->resolveAppSecret($channel);
        if ($appId === null || $secretKey === null) {
            throw new RuntimeException('Thiếu Zalo App ID hoặc Secret Key để làm mới Access Token.');
        }

        $payload = $this->requestOAuthToken($secretKey, [
            'app_id'        => $appId,
            'refresh_token' => $refreshToken,
            'grant_type'    => 'refresh_token',
        ]);

        return $this->mapTokenDto($payload);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xác minh chữ ký Webhook Zalo OA qua header `X-ZEvent-Signature`.
     * =====================================================================
     *
     * Công thức Zalo: `sha256(app_id + rawBody + timestamp + oa_secret_key)`.
     * Hỗ trợ cả định dạng `mac=<hex>` hoặc `<hex>` thuần từ `X-ZEvent-Signature`.
     *
     * INPUT:
     * - $channel: InboxChannel chứa `oa_secret_key` (fallback `app_secret` / `oauthApp`).
     * - $request: Request HTTP webhook từ Zalo.
     *
     * OUTPUT:
     * - bool: true nếu chữ ký khớp (hoặc GET ping hợp lệ khi test cấu hình).
     * =====================================================================
     */
    public function verifyWebhook(InboxChannel $channel, Request $request): bool
    {
        if ($request->isMethod('GET')) {
            $token = (string) ($request->query('verify_token') ?? '');
            $expected = $this->tokens->getCredential($channel, 'verify_token');

            return $expected !== null ? hash_equals($expected, $token) : true;
        }

        $oaSecretKey = $this->resolveWebhookSecret($channel);
        if ($oaSecretKey === null) {
            return false;
        }

        $headerSignature = trim((string) $request->header('X-ZEvent-Signature', ''));
        if ($headerSignature === '') {
            return false;
        }

        $providedMac = str_starts_with($headerSignature, 'mac=')
            ? substr($headerSignature, 4)
            : $headerSignature;
        if ($providedMac === '') {
            return false;
        }

        $rawBody = $request->getContent();
        $decoded = json_decode($rawBody, true, 512, JSON_BIGINT_AS_STRING);
        if (! is_array($decoded)) {
            return false;
        }

        $appId = (string) ($decoded['app_id'] ?? '');
        $timestamp = (string) ($decoded['timestamp'] ?? '');
        if ($appId === '' || $timestamp === '') {
            return false;
        }

        $expectedMac = hash('sha256', $appId . $rawBody . $timestamp . $oaSecretKey);

        return hash_equals(strtolower($expectedMac), strtolower($providedMac));
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Bóc tách payload Webhook Zalo OA thành danh sách `InboundMessageDto`.
     * =====================================================================
     *
     * Xử lý các sự kiện khách hàng nhắn vào OA (`user_send_text`, `user_send_image`,
     * `user_send_file`, `user_send_sticker`, `user_send_gif`, `user_send_link`,
     * `user_send_audio`, `user_send_video`, `user_send_location`) và bỏ qua echo (`oa_send_*`).
     *
     * INPUT:
     * - $channel: InboxChannel đích.
     * - $request: Request POST webhook từ Zalo OA.
     *
     * OUTPUT:
     * - list<InboundMessageDto>.
     * =====================================================================
     *
     * @return list<InboundMessageDto>
     */
    public function parseWebhook(InboxChannel $channel, Request $request): array
    {
        $rawBody = $request->getContent();
        $payload = $rawBody !== ''
            ? json_decode($rawBody, true, 512, JSON_BIGINT_AS_STRING)
            : $request->all();

        if (! is_array($payload)) {
            return [];
        }

        $eventName = trim((string) ($payload['event_name'] ?? ''));
        if ($eventName === '' || ! str_starts_with($eventName, 'user_send_')) {
            return [];
        }

        $recipientOaId = trim((string) data_get($payload, 'recipient.id', ''));
        if (
            $channel->external_channel_id
            && $recipientOaId !== ''
            && $recipientOaId !== (string) $channel->external_channel_id
        ) {
            return [];
        }

        $senderId = trim((string) data_get($payload, 'sender.id', ''));
        if ($senderId === '' || ($channel->external_channel_id && $senderId === (string) $channel->external_channel_id)) {
            return [];
        }

        $message = is_array($payload['message'] ?? null) ? $payload['message'] : [];
        $msgId = isset($message['msg_id']) ? (string) $message['msg_id'] : null;
        $text = isset($message['text']) ? (string) $message['text'] : null;

        $timestampMs = $payload['timestamp'] ?? null;
        $sentAt = is_numeric($timestampMs)
            ? CarbonImmutable::createFromTimestampMs((int) $timestampMs)
            : CarbonImmutable::now();

        [$messageType, $attachments, $derivedText] = $this->extractZaloAttachments($eventName, $message);
        $finalContent = $text ?? $derivedText;

        if ($finalContent === null && $attachments === []) {
            return [];
        }

        return [
            new InboundMessageDto(
                externalUserId: $senderId,
                externalMessageId: $msgId,
                messageType: $messageType,
                content: $finalContent,
                attachments: $attachments,
                sentAt: $sentAt,
                context: [
                    'event_name' => $eventName,
                    'oa_id'      => $recipientOaId !== '' ? $recipientOaId : $channel->external_channel_id,
                    'app_id'     => isset($payload['app_id']) ? (string) $payload['app_id'] : null,
                ],
                rawPayload: $payload,
            ),
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra cửa sổ trả lời miễn phí 48 giờ của Zalo OA.
     * =====================================================================
     *
     * INPUT:
     * - $channel: InboxChannel Zalo OA.
     * - $conversation: InboxConversation chứa `last_customer_message_at`.
     *
     * OUTPUT:
     * - ReplyWindowStatusDto.
     * =====================================================================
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
     * =====================================================================
     * CHỨC NĂNG: Gửi tin nhắn chăm sóc khách hàng qua Zalo OA v3.0 (`/v3.0/oa/message/cs`).
     * =====================================================================
     *
     * Tự động gọi `ChannelTokenService::ensureValidAccessToken()` trước khi gửi để
     * xoay vòng Access Token (25h) nếu sắp hết hạn.
     *
     * INPUT:
     * - $channel: InboxChannel Zalo OA.
     * - $conversation: InboxConversation cần phản hồi.
     * - $message: OutboundMessageDto chứa `recipientExternalId`, text, attachments, buttons.
     *
     * OUTPUT:
     * - array{external_message_id: ?string, delivery_status: string, raw: array<string, mixed>}.
     *
     * EXCEPTION:
     * - RuntimeException nếu thiếu token, quá cửa sổ 48h, nội dung rỗng hoặc Zalo trả `error != 0`.
     * =====================================================================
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
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra kết nối Zalo OA và lấy hồ sơ OA qua `/v2.0/oa/getoa`.
     * =====================================================================
     *
     * INPUT:
     * - $channel: InboxChannel cần kiểm tra kết nối.
     *
     * OUTPUT:
     * - array{ok: bool, message: string, profile?: array<string, mixed>}.
     * =====================================================================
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
     * =====================================================================
     * CHỨC NĂNG: Lấy tên hiển thị và avatar khách hàng Zalo qua `/v3.0/oa/user/detail`.
     * =====================================================================
     *
     * INPUT:
     * - $channel: InboxChannel Zalo OA.
     * - $zaloUserId: mã `user_id` của khách trên OA.
     *
     * OUTPUT:
     * - ?array{name?: ?string, avatar_url?: ?string}: trả null nếu gọi lỗi hoặc thiếu quyền.
     * =====================================================================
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
     * CHỨC NĂNG: Gửi POST tới Zalo Customer Service API `/v3.0/oa/message/cs` và kiểm tra lỗi.
     * INPUT: string $accessToken, array<string, mixed> $body.
     * OUTPUT: array<string, mixed>.
     * EXCEPTION: RuntimeException nếu HTTP lỗi hoặc `error !== 0`.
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
     * CHỨC NĂNG: Gửi form POST tới endpoint OAuth v4 `/v4/oa/access_token` kèm header `secret_key`.
     * INPUT: string $secretKey, array<string, string> $formParams.
     * OUTPUT: array<string, mixed>.
     *
     * @param  array<string, string>  $formParams
     * @return array<string, mixed>
     */
    private function requestOAuthToken(string $secretKey, array $formParams): array
    {
        $timeout = (int) config('omniinbox.zalo_oa.timeout_seconds', 15);
        $oauthBase = rtrim((string) config('omniinbox.zalo_oa.oauth_base_url', 'https://oauth.zaloapp.com'), '/');

        $response = Http::timeout($timeout)
            ->withHeaders(['secret_key' => $secretKey])
            ->asForm()
            ->post($oauthBase . '/v4/oa/access_token', $formParams);

        $json = $response->json();
        if (! $response->successful() || ! is_array($json) || empty($json['access_token'])) {
            $errMsg = is_array($json)
                ? (string) ($json['error_description'] ?? $json['error_name'] ?? $json['message'] ?? ('error ' . ($json['error'] ?? '?')))
                : ('HTTP ' . $response->status());

            throw new RuntimeException("Zalo OAuth v4 thất bại: {$errMsg}");
        }

        return $json;
    }

    /**
     * CHỨC NĂNG: Chuyển JSON response từ `/v4/oa/access_token` sang `ChannelTokenDto` kèm mốc hết hạn.
     * INPUT: array<string, mixed> $payload. OUTPUT: ChannelTokenDto.
     *
     * @param  array<string, mixed>  $payload
     */
    private function mapTokenDto(array $payload): ChannelTokenDto
    {
        $expiresInSeconds = is_numeric($payload['expires_in'] ?? null)
            ? max(60, (int) $payload['expires_in'])
            : 90000;

        $refreshToken = isset($payload['refresh_token']) && is_string($payload['refresh_token'])
            ? trim($payload['refresh_token'])
            : null;

        // Refresh Token Zalo OA v4 có hiệu lực ~3 tháng (90 ngày).
        $refreshExpiresAt = $refreshToken !== null && $refreshToken !== ''
            ? CarbonImmutable::now()->addDays(90)
            : null;

        return new ChannelTokenDto(
            accessToken: (string) $payload['access_token'],
            refreshToken: $refreshToken !== '' ? $refreshToken : null,
            accessTokenExpiresAt: CarbonImmutable::now()->addSeconds($expiresInSeconds),
            refreshTokenExpiresAt: $refreshExpiresAt,
        );
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa đính kèm & loại tin nhắn từ payload sự kiện `user_send_*` của Zalo OA.
     * INPUT: string $eventName, array<string, mixed> $message.
     * OUTPUT: array{0: string, 1: list<array<string, mixed>>, 2: ?string}.
     *
     * @param  array<string, mixed>  $message
     * @return array{0: string, 1: list<array<string, mixed>>, 2: ?string}
     */
    private function extractZaloAttachments(string $eventName, array $message): array
    {
        $rawAttachments = is_array($message['attachments'] ?? null) ? $message['attachments'] : [];
        $attachments = [];
        $derivedText = null;
        $resolvedType = MessageType::Text->value;

        foreach ($rawAttachments as $att) {
            if (! is_array($att)) {
                continue;
            }
            $type = (string) ($att['type'] ?? '');
            $attPayload = is_array($att['payload'] ?? null) ? $att['payload'] : [];

            if ($type === 'image' || $type === 'gif') {
                $resolvedType = MessageType::Image->value;
                $attachments[] = array_filter([
                    'type'        => $type,
                    'url'         => $attPayload['url'] ?? null,
                    'thumbnail'   => $attPayload['thumbnail'] ?? null,
                    'description' => $attPayload['description'] ?? null,
                ], static fn ($v) => $v !== null);
            } elseif ($type === 'sticker') {
                $resolvedType = MessageType::Sticker->value;
                $attachments[] = array_filter([
                    'type'       => 'sticker',
                    'url'        => $attPayload['url'] ?? null,
                    'sticker_id' => $attPayload['id'] ?? null,
                ], static fn ($v) => $v !== null);
            } elseif ($type === 'file' || $type === 'audio' || $type === 'video') {
                $resolvedType = MessageType::File->value;
                $attachments[] = array_filter([
                    'type' => $type,
                    'url'  => $attPayload['url'] ?? null,
                    'name' => $attPayload['name'] ?? null,
                    'size' => $attPayload['size'] ?? null,
                ], static fn ($v) => $v !== null);
            } elseif ($type === 'link') {
                $url = isset($attPayload['url']) ? (string) $attPayload['url'] : '';
                $title = isset($attPayload['title']) ? trim((string) $attPayload['title']) : '';
                $attachments[] = array_filter([
                    'type'  => 'link',
                    'url'   => $url !== '' ? $url : null,
                    'title' => $title !== '' ? $title : null,
                ], static fn ($v) => $v !== null);
                $derivedText = trim($title . ($url !== '' ? "\n{$url}" : '')) ?: null;
            } elseif ($type === 'location') {
                $lat = data_get($attPayload, 'coordinates.latitude');
                $lng = data_get($attPayload, 'coordinates.longitude');
                if ($lat !== null && $lng !== null) {
                    $derivedText = "[Vị trí: {$lat}, {$lng}]";
                }
            }
        }

        if ($resolvedType === MessageType::Text->value) {
            $resolvedType = match ($eventName) {
                'user_send_image', 'user_send_gif' => MessageType::Image->value,
                'user_send_sticker' => MessageType::Sticker->value,
                'user_send_file', 'user_send_audio', 'user_send_video' => MessageType::File->value,
                default => MessageType::Text->value,
            };
        }

        return [$resolvedType, $attachments, $derivedText];
    }

    /**
     * CHỨC NĂNG: Sinh chuỗi PKCE `code_verifier` 43 ký tự `[A-Za-z0-9]` chuẩn Zalo OAuth v4.
     * INPUT: không. OUTPUT: string.
     */
    private function generateCodeVerifier(): string
    {
        return Str::random(43);
    }

    /**
     * CHỨC NĂNG: Mã hóa `code_verifier` thành `code_challenge` dạng Base64URL(SHA-256).
     * INPUT: string $verifier. OUTPUT: string.
     */
    private function encodeCodeChallenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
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

    /**
     * CHỨC NĂNG: Lấy Zalo App ID từ credentials kênh hoặc từ `OAuthClientApp` liên kết.
     * INPUT: InboxChannel $channel. OUTPUT: ?string.
     */
    private function resolveAppId(InboxChannel $channel): ?string
    {
        $fromChannel = $this->tokens->getCredential($channel, 'app_id');
        if ($fromChannel !== null) {
            return $fromChannel;
        }

        $clientId = trim((string) ($channel->oauthApp?->client_id ?? ''));

        return $clientId !== '' ? $clientId : null;
    }

    /**
     * CHỨC NĂNG: Lấy App Secret Key phục vụ đổi/làm mới OAuth token từ credentials hoặc `OAuthClientApp`.
     * INPUT: InboxChannel $channel. OUTPUT: ?string.
     */
    private function resolveAppSecret(InboxChannel $channel): ?string
    {
        $fromCreds = $this->tokens->getCredential($channel, 'app_secret')
            ?? $this->tokens->getCredential($channel, 'oa_secret_key');
        if ($fromCreds !== null) {
            return $fromCreds;
        }

        $encrypted = $channel->oauthApp?->client_secret_encrypted;
        if (! is_string($encrypted) || $encrypted === '') {
            return null;
        }

        $decrypted = $this->vault->decrypt($encrypted);

        return $decrypted !== '' ? $decrypted : null;
    }

    /**
     * CHỨC NĂNG: Kiểm tra kênh Zalo OA đã cấu hình `oa_secret_key` để xác thực webhook hay chưa.
     * INPUT: InboxChannel $channel. OUTPUT: bool.
     */
    public function hasWebhookSecret(InboxChannel $channel): bool
    {
        return $this->resolveWebhookSecret($channel) !== null;
    }

    /**
     * CHỨC NĂNG: Lấy OA Secret Key (Webhook Secret) dùng để tính `X-ZEvent-Signature`.
     * Không fallback sang `app_secret` để phân biệt rõ bước chờ điền `oa_secret_key` sau khi lưu link Webhook.
     * INPUT: InboxChannel $channel. OUTPUT: ?string.
     */
    private function resolveWebhookSecret(InboxChannel $channel): ?string
    {
        return $this->tokens->getCredential($channel, 'oa_secret_key');
    }

    /**
     * CHỨC NĂNG: Xác định Callback URI cho OAuth v4 Zalo OA (ưu tiên `oauthApp->redirect_uri`, fallback route nội bộ).
     * INPUT: InboxChannel $channel. OUTPUT: string.
     */
    private function resolveRedirectUri(InboxChannel $channel): string
    {
        $custom = trim((string) ($channel->oauthApp?->redirect_uri ?? ''));
        if ($custom !== '') {
            return $custom;
        }

        return url('/api/v1/admin/omni-inbox/channels/oauth/zalo_oa/callback');
    }
}
