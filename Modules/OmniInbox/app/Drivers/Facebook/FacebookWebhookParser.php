<?php

namespace Modules\OmniInbox\Drivers\Facebook;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Modules\Core\Services\CredentialVault;
use Modules\OmniInbox\DTOs\InboundMessageDto;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Services\ChannelTokenService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Xác thực & bóc tách Webhook Facebook Fanpage Messenger.
 * =====================================================================
 * Tách riêng logic xác minh challenge GET (`hub.verify_token`), chữ ký POST
 * HMAC-SHA256 (`X-Hub-Signature-256`) và phân tích payload `entry[].messaging[]`
 * (tin nhắn text, ảnh, sticker chống trùng, tệp, postback, referral; bỏ qua echo).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - verifyWebhook()       : Xác minh GET challenge hoặc chữ ký POST `X-Hub-Signature-256`.
 * - parseWebhook()        : Duyệt `entry[].messaging[]` lọc khớp Page ID sang list<InboundMessageDto>.
 * - parseMessagingEvent() : Chuẩn hóa 1 sự kiện message/postback thành InboundMessageDto.
 * - resolveAppSecret()    : Lấy `app_secret` từ credentials kênh hoặc `oauthApp` liên kết.
 * =====================================================================
 */
class FacebookWebhookParser
{
    public function __construct(
        protected readonly ChannelTokenService $tokens,
        protected readonly CredentialVault $vault,
    ) {}

    /**
     * CHỨC NĂNG: Xác minh Webhook GET (`hub.verify_token`) và POST (`X-Hub-Signature-256`).
     * INPUT: InboxChannel $channel, Request $request. OUTPUT: bool.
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
     * CHỨC NĂNG: Bóc tách payload Webhook `object=page` thành danh sách `InboundMessageDto`.
     * INPUT: InboxChannel $channel, Request $request. OUTPUT: list<InboundMessageDto>.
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
     * CHỨC NĂNG: Phân tích một phần tử sự kiện trong `entry[].messaging[]` thành `InboundMessageDto`.
     * INPUT: InboxChannel $channel, array<string, mixed> $event. OUTPUT: ?InboundMessageDto.
     *
     * @param  array<string, mixed>  $event
     */
    private function parseMessagingEvent(InboxChannel $channel, array $event): ?InboundMessageDto
    {
        $senderId = trim((string) data_get($event, 'sender.id', ''));
        $recipientId = trim((string) data_get($event, 'recipient.id', ''));
        $message = is_array($event['message'] ?? null) ? $event['message'] : null;
        $postback = is_array($event['postback'] ?? null) ? $event['postback'] : null;
        $isEcho = $message !== null && ! empty($message['is_echo']);

        if ($isEcho) {
            if ($channel->external_channel_id && $senderId !== '' && $senderId !== (string) $channel->external_channel_id) {
                return null;
            }
            if ($recipientId === '' || ($channel->external_channel_id && $recipientId === (string) $channel->external_channel_id)) {
                return null;
            }

            $ownAppId = $this->resolveOwnAppId($channel);
            $echoAppId = isset($message['app_id']) ? trim((string) $message['app_id']) : '';
            if ($ownAppId !== null && $echoAppId !== '' && $echoAppId === $ownAppId) {
                return null;
            }

            $customerExternalId = $recipientId;
        } else {
            if ($senderId === '' || ($channel->external_channel_id && $senderId === (string) $channel->external_channel_id)) {
                return null;
            }

            $customerExternalId = $senderId;
        }

        $timestampMs = $event['timestamp'] ?? null;
        $sentAt = is_numeric($timestampMs)
            ? CarbonImmutable::createFromTimestampMs((int) $timestampMs)
            : CarbonImmutable::now();

        $context = [];
        if ($isEcho) {
            $context['source'] = 'facebook_echo';
            if (! empty($message['app_id'])) {
                $context['echo_app_id'] = (string) $message['app_id'];
            }
        }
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
                externalUserId: $customerExternalId,
                externalMessageId: $mid,
                messageType: $resolvedType,
                content: $text,
                attachments: $attachments,
                sentAt: $sentAt,
                context: $context,
                rawPayload: $event,
                isEcho: $isEcho,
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

    /**
     * CHỨC NĂNG: Lấy Facebook App ID của chính hệ thống để lọc echo do chính OmniInbox gửi qua Graph API.
     * INPUT: InboxChannel $channel. OUTPUT: ?string.
     */
    private function resolveOwnAppId(InboxChannel $channel): ?string
    {
        $appId = trim((string) ($this->tokens->getCredential($channel, 'app_id') ?? ''));
        if ($appId !== '') {
            return $appId;
        }

        $oauthClientId = trim((string) ($channel->oauthApp?->client_id ?? ''));

        return $oauthClientId !== '' ? $oauthClientId : null;
    }
}
