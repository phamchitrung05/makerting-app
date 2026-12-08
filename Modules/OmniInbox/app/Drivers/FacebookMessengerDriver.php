<?php

namespace Modules\OmniInbox\Drivers;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Modules\Core\Services\CredentialVault;
use Modules\OmniInbox\Contracts\InboxChannelDriverContract;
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
 * CHỨC NĂNG FILE: Driver tích hợp Facebook Fanpage Messenger (Graph API).
 * =====================================================================
 *
 * Hỗ trợ:
 * - Xác minh Webhook challenge GET (`hub.verify_token` -> trả `hub.challenge`).
 * - Xác thực chữ ký POST Webhook bằng `X-Hub-Signature-256` (`App Secret`).
 * - Phân tích sự kiện tin nhắn text, ảnh, file và postback từ PSID (bỏ qua echo).
 * - Kiểm tra cửa sổ 24 giờ theo chính sách Meta Messenger trước khi gửi tự do.
 * - Gửi tin văn bản, hình ảnh, nút bấm Template qua `/me/messages`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(ChannelTokenService $tokens, CredentialVault $vault): inject dịch vụ token/mã hóa.
 * - platform(): trả mã nền tảng 'facebook_messenger'.
 * - verifyWebhook(InboxChannel $channel, Request $request): xác minh GET verify_token hoặc POST SHA-256.
 * - parseWebhook(InboxChannel $channel, Request $request): bóc tách danh sách sự kiện messaging thành DTO.
 * - checkReplyWindow(InboxChannel $channel, InboxConversation $conversation): kiểm tra cửa sổ 24 giờ.
 * - send(InboxChannel $channel, InboxConversation $conversation, OutboundMessageDto $message): gửi tin qua Graph API.
 * - testConnection(InboxChannel $channel): kiểm tra Page Access Token qua `/me` hoặc fallback `/me/picture`.
 * - fetchSenderProfile(InboxChannel $channel, string $psid): lấy tên & avatar khách theo PSID.
 * - parseMessagingEvent() / baseBody() / mapButtons() / postGraphMessages() / graphUrl() / resolve*(): helpers nội bộ.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboxChannel` kèm credentials đã mã hóa, `Request` webhook, `OutboundMessageDto`.
 * - OUTPUT: bool verify, danh sách `InboundMessageDto`, `ReplyWindowStatusDto`, kết quả gửi/test Graph API.
 * =====================================================================
 */
class FacebookMessengerDriver implements InboxChannelDriverContract
{
    /**
     * CHỨC NĂNG: Khởi tạo driver Facebook Messenger với ChannelTokenService và CredentialVault.
     * INPUT: ChannelTokenService $tokens, CredentialVault $vault. OUTPUT: instance driver.
     */
    public function __construct(
        protected readonly ChannelTokenService $tokens,
        protected readonly CredentialVault $vault,
    ) {}

    /**
     * CHỨC NĂNG: Trả về mã nền tảng tương ứng trong enum `InboxPlatform`.
     * INPUT: không. OUTPUT: string ('facebook_messenger').
     */
    public function platform(): string
    {
        return InboxPlatform::FacebookMessenger->value;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xác minh Webhook GET (verify_token) và POST (`X-Hub-Signature-256`).
     * =====================================================================
     *
     * INPUT:
     * - $channel: InboxChannel chứa `verify_token` và `app_secret` (hoặc `oauthApp` secret).
     * - $request: Request từ Meta Webhook.
     *
     * OUTPUT:
     * - bool: true nếu challenge hoặc chữ ký HMAC-SHA256 trùng khớp.
     * =====================================================================
     */
    public function verifyWebhook(InboxChannel $channel, Request $request): bool
    {
        if ($request->isMethod('GET')) {
            $mode = (string) ($request->query('hub_mode') ?? $request->query('hub.mode') ?? '');
            $token = (string) ($request->query('hub_verify_token') ?? $request->query('hub.verify_token') ?? '');
            $expectedVerifyToken = $this->tokens->getCredential($channel, 'verify_token');

            return $mode === 'subscribe'
                && $expectedVerifyToken !== null
                && hash_equals($expectedVerifyToken, $token);
        }

        $appSecret = $this->resolveAppSecret($channel);
        if ($appSecret === null) {
            return false;
        }

        $signature = trim((string) $request->header('X-Hub-Signature-256', ''));
        if ($signature === '' || ! str_starts_with($signature, 'sha256=')) {
            return false;
        }

        $expectedHash = 'sha256=' . hash_hmac('sha256', $request->getContent(), $appSecret);

        return hash_equals($expectedHash, $signature);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Bóc tách payload Webhook `object=page` thành các `InboundMessageDto`.
     * =====================================================================
     *
     * INPUT:
     * - $channel: InboxChannel (lọc khớp `external_channel_id` nếu đã cấu hình).
     * - $request: Request payload Meta Messenger.
     *
     * OUTPUT:
     * - list<InboundMessageDto>: các tin nhắn/postback hợp lệ từ khách (bỏ qua `is_echo`).
     *
     * @return list<InboundMessageDto>
     */
    public function parseWebhook(InboxChannel $channel, Request $request): array
    {
        $payload = $request->all();
        if (($payload['object'] ?? null) !== 'page') {
            return [];
        }

        $items = [];
        $entries = is_array($payload['entry'] ?? null) ? $payload['entry'] : [];

        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            // Nếu cấu hình external_channel_id, kiểm tra khớp Page ID tránh trộn sự kiện.
            $entryPageId = (string) ($entry['id'] ?? '');
            if ($channel->external_channel_id && $entryPageId !== '' && $entryPageId !== (string) $channel->external_channel_id) {
                continue;
            }

            $messaging = is_array($entry['messaging'] ?? null) ? $entry['messaging'] : [];
            foreach ($messaging as $event) {
                if (! is_array($event)) {
                    continue;
                }

                $dto = $this->parseMessagingEvent($channel, $event);
                if ($dto !== null) {
                    $items[] = $dto;
                }
            }
        }

        return $items;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra cửa sổ phản hồi miễn phí 24 giờ kể từ tin cuối của khách.
     * =====================================================================
     *
     * INPUT:
     * - $channel: InboxChannel.
     * - $conversation: InboxConversation có `last_customer_message_at`.
     *
     * OUTPUT:
     * - ReplyWindowStatusDto: trạng thái `canSendFreeReply`, `requiresTagOrTemplate`, `expiresAt`, `reason`.
     * =====================================================================
     */
    public function checkReplyWindow(InboxChannel $channel, InboxConversation $conversation): ReplyWindowStatusDto
    {
        if ($conversation->last_customer_message_at === null) {
            return new ReplyWindowStatusDto(
                canSendFreeReply: false,
                requiresTagOrTemplate: true,
                expiresAt: null,
                reason: 'Chưa ghi nhận tin nhắn đến từ khách hàng trên Fanpage.',
            );
        }

        $hours = (int) config('omniinbox.facebook.reply_window_hours', 24);
        $expiresAt = CarbonImmutable::instance($conversation->last_customer_message_at)->addHours($hours);
        $withinWindow = now()->lessThan($expiresAt);

        return new ReplyWindowStatusDto(
            canSendFreeReply: $withinWindow,
            requiresTagOrTemplate: ! $withinWindow,
            expiresAt: $expiresAt,
            reason: $withinWindow
                ? null
                : "Đã quá cửa sổ {$hours} giờ kể từ tin nhắn cuối của khách theo chính sách Meta Messenger.",
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Gửi tin nhắn văn bản, hình ảnh/file hoặc nút bấm Template qua Graph API.
     * =====================================================================
     *
     * INPUT:
     * - $channel: InboxChannel chứa `page_access_token`.
     * - $conversation: InboxConversation (dùng kiểm tra cửa sổ 24h nếu không truyền `tag`).
     * - $message: OutboundMessageDto chứa PSID người nhận, text, attachments, buttons.
     *
     * OUTPUT:
     * - array{external_message_id: ?string, delivery_status: string, raw: array<string, mixed>}.
     *
     * SIDE EFFECT:
     * - Gọi HTTP POST tới Graph API `/me/messages`.
     *
     * EXCEPTION/TRANSACTION:
     * - Ném `RuntimeException` nếu thiếu token, quá cửa sổ 24h mà không có `tag`, nội dung trống hoặc Graph API trả lỗi.
     * =====================================================================
     *
     * @return array{external_message_id: ?string, delivery_status: string, raw: array<string, mixed>}
     */
    public function send(InboxChannel $channel, InboxConversation $conversation, OutboundMessageDto $message): array
    {
        $pageAccessToken = $this->resolvePageAccessToken($channel);
        if ($pageAccessToken === null) {
            throw new RuntimeException('Kênh Facebook Messenger chưa có Page Access Token hợp lệ.');
        }

        $window = $this->checkReplyWindow($channel, $conversation);
        $explicitTag = isset($message->platformOptions['tag']) ? trim((string) $message->platformOptions['tag']) : null;
        if (! $window->canSendFreeReply && ($explicitTag === null || $explicitTag === '')) {
            throw new RuntimeException($window->reason ?? 'Ngoài cửa sổ 24 giờ của Meta Messenger.');
        }

        $messagingType = $explicitTag ? 'MESSAGE_TAG' : (string) ($message->platformOptions['messaging_type'] ?? 'RESPONSE');
        $lastMessageId = null;
        $lastRaw = [];

        // 1. Gửi nút bấm template nếu có buttons.
        if ($message->buttons !== [] && trim((string) $message->text) !== '') {
            $body = $this->baseBody($message->recipientExternalId, $messagingType, $explicitTag);
            $body['message'] = [
                'attachment' => [
                    'type' => 'template',
                    'payload' => [
                        'template_type' => 'button',
                        'text'          => (string) $message->text,
                        'buttons'       => $this->mapButtons($message->buttons),
                    ],
                ],
            ];

            $res = $this->postGraphMessages($pageAccessToken, $body);
            $lastMessageId = $res['message_id'] ?? null;
            $lastRaw = $res;
        } else {
            // 2. Gửi văn bản (nếu có).
            if (trim((string) $message->text) !== '') {
                $body = $this->baseBody($message->recipientExternalId, $messagingType, $explicitTag);
                $body['message'] = ['text' => (string) $message->text];

                $res = $this->postGraphMessages($pageAccessToken, $body);
                $lastMessageId = $res['message_id'] ?? null;
                $lastRaw = $res;
            }

            // 3. Gửi từng tệp/ảnh đính kèm (hỗ trợ gửi kèm ảnh sau text).
            foreach ($message->attachments as $att) {
                $url = trim((string) ($att['url'] ?? ''));
                if ($url === '') {
                    continue;
                }
                $attType = ($att['type'] ?? 'image') === 'file' ? 'file' : 'image';

                $body = $this->baseBody($message->recipientExternalId, $messagingType, $explicitTag);
                $body['message'] = [
                    'attachment' => [
                        'type' => $attType,
                        'payload' => [
                            'url'         => $url,
                            'is_reusable' => true,
                        ],
                    ],
                ];

                $res = $this->postGraphMessages($pageAccessToken, $body);
                $lastMessageId = $res['message_id'] ?? $lastMessageId;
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
     * CHỨC NĂNG: Kiểm tra Page Access Token bằng cách gọi Graph API `/me` (fallback `/me/picture`).
     * =====================================================================
     *
     * INPUT:
     * - $channel: InboxChannel cần kiểm tra kết nối.
     *
     * OUTPUT:
     * - array{ok: bool, message: string, profile?: array<string, mixed>}.
     *
     * SIDE EFFECT:
     * - Gọi HTTP GET tới Facebook Graph API.
     * =====================================================================
     *
     * @return array{ok: bool, message: string, profile?: array<string, mixed>}
     */
    public function testConnection(InboxChannel $channel): array
    {
        $pageAccessToken = $this->resolvePageAccessToken($channel);
        if ($pageAccessToken === null) {
            return [
                'ok'      => false,
                'message' => 'Chưa cấu hình Page Access Token cho kênh Facebook.',
            ];
        }

        $timeout = (int) config('omniinbox.facebook.timeout_seconds', 15);
        $response = Http::timeout($timeout)->get($this->graphUrl('/me'), [
            'fields'       => 'id,name,picture{url}',
            'access_token' => $pageAccessToken,
        ]);

        $json = $response->json();
        if ($response->successful() && is_array($json) && ! empty($json['id'])) {
            return [
                'ok'      => true,
                'message' => "Kết nối Fanpage \"{$json['name']}\" (ID: {$json['id']}) thành công.",
                'profile' => [
                    'id'         => (string) $json['id'],
                    'name'       => (string) ($json['name'] ?? ''),
                    'avatar_url' => data_get($json, 'picture.data.url'),
                ],
            ];
        }

        // Token sinh từ Use case "Engage with customers on Messenger" có thể chưa bật
        // `pages_read_engagement` nên `/me` trả mã lỗi #100 -> kiểm tra fallback qua `/me/picture`.
        if ((int) data_get($json, 'error.code') === 100) {
            $picResponse = Http::timeout($timeout)->get($this->graphUrl('/me/picture'), [
                'redirect'     => 0,
                'access_token' => $pageAccessToken,
            ]);
            $picJson = $picResponse->json();
            $avatarUrl = data_get($picJson, 'data.url');

            if ($picResponse->successful() && is_string($avatarUrl) && $avatarUrl !== '') {
                return [
                    'ok'      => true,
                    'message' => 'Page Access Token hợp lệ! (Lưu ý: token chỉ đang có quyền nhắn tin, chưa bật pages_read_engagement để đọc tên Page).',
                    'profile' => [
                        'id'         => $channel->external_channel_id ?: null,
                        'name'       => $channel->name,
                        'avatar_url' => $avatarUrl,
                    ],
                ];
            }
        }

        $errMsg = data_get($json, 'error.message') ?? ('HTTP ' . $response->status());

        return [
            'ok'      => false,
            'message' => "Kết nối Facebook Graph API thất bại: {$errMsg}",
        ];
    }

    /**
     * CHỨC NĂNG: Lấy tên và ảnh đại diện của khách hàng theo PSID từ Graph API.
     * Ưu tiên `GET /{psid}` (có cả `profile_pic` khi Meta duyệt Business Asset User Profile Access);
     * nếu bị lỗi thiếu quyền thì tự fallback sang `GET /{page_id}/conversations?user_id={psid}` để lấy tên thật.
     * INPUT: InboxChannel $channel, string $psid. OUTPUT: ?array{name?: ?string, avatar_url?: ?string}.
     *
     * @return array{name?: ?string, avatar_url?: ?string}|null
     */
    public function fetchSenderProfile(InboxChannel $channel, string $psid): ?array
    {
        $token = $this->resolvePageAccessToken($channel);
        if ($token === null || $psid === '') {
            return null;
        }

        $name = null;
        $avatarUrl = null;

        try {
            $response = Http::timeout(8)->get($this->graphUrl("/{$psid}"), [
                'fields'       => 'first_name,last_name,name,profile_pic',
                'access_token' => $token,
            ]);
            if ($response->successful()) {
                $data = $response->json();
                if (is_array($data)) {
                    $resolvedName = trim((string) ($data['name'] ?? trim(($data['first_name'] ?? '') . ' ' . ($data['last_name'] ?? ''))));
                    $name = $resolvedName !== '' ? $resolvedName : null;
                    $avatarUrl = isset($data['profile_pic']) && is_string($data['profile_pic']) && $data['profile_pic'] !== ''
                        ? $data['profile_pic']
                        : null;
                }
            }
        } catch (\Throwable) {
            // Tiếp tục thử fallback bên dưới nếu /{psid} thất bại
        }

        if ($name === null && ! empty($channel->external_channel_id)) {
            $name = $this->fetchNameFromPageConversations((string) $channel->external_channel_id, $psid, $token);
        }

        if ($name === null && $avatarUrl === null) {
            return null;
        }

        return [
            'name'       => $name,
            'avatar_url' => $avatarUrl,
        ];
    }

    /**
     * CHỨC NĂNG: Fallback lấy tên thật khách hàng từ danh sách participants của `/{page_id}/conversations`.
     * INPUT: string $pageId, string $psid, string $token. OUTPUT: ?string.
     */
    private function fetchNameFromPageConversations(string $pageId, string $psid, string $token): ?string
    {
        try {
            $response = Http::timeout(8)->get($this->graphUrl("/{$pageId}/conversations"), [
                'platform'     => 'messenger',
                'user_id'      => $psid,
                'fields'       => 'id,participants',
                'access_token' => $token,
            ]);
            if (! $response->successful()) {
                return null;
            }

            $participants = data_get($response->json(), 'data.0.participants.data', []);
            if (! is_array($participants)) {
                return null;
            }

            foreach ($participants as $participant) {
                if (! is_array($participant)) {
                    continue;
                }
                if ((string) ($participant['id'] ?? '') === $psid) {
                    $name = trim((string) ($participant['name'] ?? ''));

                    return $name !== '' ? $name : null;
                }
            }

            return null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * CHỨC NĂNG: Phân tích một phần tử sự kiện trong mảng `entry[].messaging[]` thành `InboundMessageDto`.
     * INPUT: InboxChannel $channel, array<string, mixed> $event. OUTPUT: ?InboundMessageDto.
     *
     * @param  array<string, mixed>  $event
     */
    private function parseMessagingEvent(InboxChannel $channel, array $event): ?InboundMessageDto
    {
        $senderId = trim((string) data_get($event, 'sender.id', ''));
        if ($senderId === '' || ($channel->external_channel_id && $senderId === (string) $channel->external_channel_id)) {
            return null;
        }

        $message = is_array($event['message'] ?? null) ? $event['message'] : null;
        $postback = is_array($event['postback'] ?? null) ? $event['postback'] : null;

        if ($message !== null && ! empty($message['is_echo'])) {
            return null;
        }

        $timestampMs = $event['timestamp'] ?? null;
        $sentAt = is_numeric($timestampMs)
            ? CarbonImmutable::createFromTimestampMs((int) $timestampMs)
            : CarbonImmutable::now();

        $context = [];
        if (is_array($event['referral'] ?? null)) {
            $context['referral'] = $event['referral'];
        } elseif (is_array($postback['referral'] ?? null)) {
            $context['referral'] = $postback['referral'];
        }

        if ($message !== null) {
            $mid = isset($message['mid']) ? (string) $message['mid'] : null;
            $text = isset($message['text']) ? (string) $message['text'] : null;
            $rawAttachments = is_array($message['attachments'] ?? null) ? $message['attachments'] : [];
            $attachments = [];
            $seenStickerKeys = [];
            $resolvedType = MessageType::Text->value;

            foreach ($rawAttachments as $att) {
                if (! is_array($att)) {
                    continue;
                }
                $rawType = strtolower((string) ($att['type'] ?? 'file'));
                $url = data_get($att, 'payload.url');
                $stickerId = data_get($att, 'payload.sticker_id');
                $isSticker = $rawType === MessageType::Sticker->value || ! empty($stickerId);
                $normalizedType = $isSticker ? MessageType::Sticker->value : $rawType;

                if ($isSticker) {
                    $dedupeKey = ! empty($stickerId)
                        ? 'id:' . (string) $stickerId
                        : (is_string($url) && $url !== '' ? 'url:' . $url : null);
                    if ($dedupeKey !== null && isset($seenStickerKeys[$dedupeKey])) {
                        $resolvedType = MessageType::Sticker->value;
                        continue;
                    }
                    if ($dedupeKey !== null) {
                        $seenStickerKeys[$dedupeKey] = true;
                    }
                }

                $attachments[] = array_filter([
                    'type'       => $normalizedType,
                    'url'        => is_string($url) ? $url : null,
                    'sticker_id' => $stickerId,
                ], static fn ($v) => $v !== null);

                if ($isSticker) {
                    $resolvedType = MessageType::Sticker->value;
                } elseif ($normalizedType === 'image') {
                    if ($resolvedType !== MessageType::Sticker->value) {
                        $resolvedType = MessageType::Image->value;
                    }
                } elseif ($resolvedType === MessageType::Text->value) {
                    $resolvedType = MessageType::File->value;
                }
            }

            if ($text === null && $attachments === []) {
                return null;
            }

            return new InboundMessageDto(
                externalUserId: $senderId,
                externalMessageId: $mid,
                messageType: $resolvedType,
                content: $text,
                attachments: $attachments,
                sentAt: $sentAt,
                context: $context,
                rawPayload: $event,
            );
        }

        if ($postback !== null) {
            $title = trim((string) ($postback['title'] ?? $postback['payload'] ?? ''));
            if ($title === '') {
                return null;
            }

            return new InboundMessageDto(
                externalUserId: $senderId,
                externalMessageId: isset($postback['mid']) ? (string) $postback['mid'] : ('pb_' . sha1($senderId . '|' . $timestampMs . '|' . $title)),
                messageType: MessageType::Text->value,
                content: $title,
                attachments: [],
                sentAt: $sentAt,
                context: array_merge($context, ['postback_payload' => $postback['payload'] ?? null]),
                rawPayload: $event,
            );
        }

        return null;
    }

    /**
     * CHỨC NĂNG: Tạo phần thân payload chuẩn `/me/messages` gồm `messaging_type`, `recipient` và `tag` (nếu có).
     * INPUT: string $recipientId, string $messagingType, ?string $tag. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    private function baseBody(string $recipientId, string $messagingType, ?string $tag): array
    {
        $body = [
            'messaging_type' => $messagingType,
            'recipient'      => ['id' => $recipientId],
        ];

        if ($tag !== null && $tag !== '') {
            $body['tag'] = $tag;
        }

        return $body;
    }

    /**
     * CHỨC NĂNG: Chuyển đổi danh sách tối đa 3 nút bấm sang chuẩn Button Template (`web_url` / `postback`) của Meta.
     * INPUT: list<array<string, mixed>> $buttons. OUTPUT: list<array<string, mixed>>.
     *
     * @param  list<array<string, mixed>>  $buttons
     * @return list<array<string, mixed>>
     */
    private function mapButtons(array $buttons): array
    {
        $mapped = [];
        foreach (array_slice($buttons, 0, 3) as $btn) {
            if (! is_array($btn)) {
                continue;
            }
            $title = mb_substr(trim((string) ($btn['title'] ?? 'Chọn')), 0, 20, 'UTF-8');
            if (! empty($btn['url'])) {
                $mapped[] = [
                    'type'  => 'web_url',
                    'url'   => (string) $btn['url'],
                    'title' => $title,
                ];
            } else {
                $mapped[] = [
                    'type'    => 'postback',
                    'title'   => $title,
                    'payload' => (string) ($btn['payload'] ?? $title),
                ];
            }
        }

        return $mapped;
    }

    /**
     * CHỨC NĂNG: Gửi HTTP POST tới endpoint `/me/messages` của Meta Graph API và ném lỗi rõ mã `[FB #code]` nếu thất bại.
     * INPUT: string $pageAccessToken, array<string, mixed> $body.
     * OUTPUT: array<string, mixed>. EXCEPTION: RuntimeException khi Graph API từ chối.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function postGraphMessages(string $pageAccessToken, array $body): array
    {
        $response = Http::timeout((int) config('omniinbox.facebook.timeout_seconds', 15))
            ->withQueryParameters(['access_token' => $pageAccessToken])
            ->post($this->graphUrl('/me/messages'), $body);

        $json = $response->json();
        if (! $response->successful() || ! is_array($json)) {
            $errMsg = data_get($json, 'error.message') ?? ('HTTP ' . $response->status());
            $errCode = data_get($json, 'error.code');
            $prefix = $errCode ? "[FB #{$errCode}] " : '';

            throw new RuntimeException($prefix . $errMsg);
        }

        return $json;
    }

    /**
     * CHỨC NĂNG: Ghép URL đầy đủ cho Facebook Graph API theo base URL và version cấu hình trong `config('omniinbox.facebook')`.
     * INPUT: string $path. OUTPUT: string URL.
     */
    private function graphUrl(string $path): string
    {
        $base = rtrim((string) config('omniinbox.facebook.graph_base_url', 'https://graph.facebook.com'), '/');
        $version = trim((string) config('omniinbox.facebook.graph_version', 'v21.0'), '/');

        return "{$base}/{$version}/" . ltrim($path, '/');
    }

    /**
     * CHỨC NĂNG: Đọc `page_access_token` (hoặc fallback `access_token`) đã giải mã của kênh.
     * INPUT: InboxChannel $channel. OUTPUT: ?string.
     */
    private function resolvePageAccessToken(InboxChannel $channel): ?string
    {
        return $this->tokens->getCredential($channel, 'page_access_token')
            ?? $this->tokens->getCredential($channel, 'access_token');
    }

    /**
     * CHỨC NĂNG: Lấy `app_secret` từ credentials kênh hoặc fallback `client_secret` của `oauthApp` liên kết.
     * INPUT: InboxChannel $channel. OUTPUT: ?string.
     */
    private function resolveAppSecret(InboxChannel $channel): ?string
    {
        $secret = $this->tokens->getCredential($channel, 'app_secret');
        if ($secret !== null) {
            return $secret;
        }

        if ($channel->oauthApp !== null) {
            return $this->vault->clientSecret($channel->oauthApp);
        }

        return null;
    }
}
