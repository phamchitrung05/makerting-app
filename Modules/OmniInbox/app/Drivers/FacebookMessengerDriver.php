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
 * =====================================================================
 */
class FacebookMessengerDriver implements InboxChannelDriverContract
{
    public function __construct(
        protected readonly ChannelTokenService $tokens,
        protected readonly CredentialVault $vault,
    ) {}

    public function platform(): string
    {
        return InboxPlatform::FacebookMessenger->value;
    }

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
     * Lấy tên & ảnh đại diện của khách hàng theo PSID từ Graph API (trả null nếu bị giới hạn quyền).
     *
     * @return array{name?: ?string, avatar_url?: ?string}|null
     */
    public function fetchSenderProfile(InboxChannel $channel, string $psid): ?array
    {
        $token = $this->resolvePageAccessToken($channel);
        if ($token === null || $psid === '') {
            return null;
        }

        try {
            $response = Http::timeout(8)->get($this->graphUrl("/{$psid}"), [
                'fields'       => 'first_name,last_name,name,profile_pic',
                'access_token' => $token,
            ]);
            if (! $response->successful()) {
                return null;
            }
            $data = $response->json();
            if (! is_array($data)) {
                return null;
            }
            $name = trim((string) ($data['name'] ?? trim(($data['first_name'] ?? '') . ' ' . ($data['last_name'] ?? ''))));

            return [
                'name'       => $name !== '' ? $name : null,
                'avatar_url' => isset($data['profile_pic']) ? (string) $data['profile_pic'] : null,
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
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
            $resolvedType = MessageType::Text->value;

            foreach ($rawAttachments as $att) {
                if (! is_array($att)) {
                    continue;
                }
                $type = (string) ($att['type'] ?? 'file');
                $url = data_get($att, 'payload.url');
                $attachments[] = array_filter([
                    'type'       => $type,
                    'url'        => is_string($url) ? $url : null,
                    'sticker_id' => data_get($att, 'payload.sticker_id'),
                ], static fn ($v) => $v !== null);

                if ($type === 'image') {
                    $resolvedType = ! empty(data_get($att, 'payload.sticker_id'))
                        ? MessageType::Sticker->value
                        : MessageType::Image->value;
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

    private function graphUrl(string $path): string
    {
        $base = rtrim((string) config('omniinbox.facebook.graph_base_url', 'https://graph.facebook.com'), '/');
        $version = trim((string) config('omniinbox.facebook.graph_version', 'v21.0'), '/');

        return "{$base}/{$version}/" . ltrim($path, '/');
    }

    private function resolvePageAccessToken(InboxChannel $channel): ?string
    {
        return $this->tokens->getCredential($channel, 'page_access_token')
            ?? $this->tokens->getCredential($channel, 'access_token');
    }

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
