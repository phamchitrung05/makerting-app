<?php

namespace Modules\OmniInbox\Drivers\Zalo;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Modules\OmniInbox\DTOs\InboundMessageDto;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Services\ChannelTokenService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Xác thực chữ ký & bóc tách sự kiện Webhook Zalo OA.
 * =====================================================================
 * Tách riêng toàn bộ logic bảo mật `X-ZEvent-Signature` (`sha256(app_id +
 * rawBody + timestamp + oa_secret_key)`) và chuẩn hóa các sự kiện tin nhắn
 * đến `user_send_*` (text, image, gif, sticker, file, audio, video, link,
 * location) sang danh sách `InboundMessageDto`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - verifyWebhook()          : Kiểm tra GET verify_token hoặc chữ ký POST `X-ZEvent-Signature`.
 * - parseWebhook()           : Bóc tách payload `user_send_*` thành list<InboundMessageDto>.
 * - hasWebhookSecret()       : Kiểm tra kênh đã cấu hình `oa_secret_key` hay chưa.
 * - extractZaloAttachments() : Chuẩn hóa đính kèm, loại tin nhắn & text suy diễn (link/location).
 * - resolveWebhookSecret()   : Đọc `oa_secret_key` từ credentials kênh (không fallback app_secret).
 * =====================================================================
 */
class ZaloOaWebhookParser
{
    public function __construct(
        protected readonly ChannelTokenService $tokens,
    ) {}

    /**
     * CHỨC NĂNG: Xác minh chữ ký Webhook Zalo OA qua GET verify_token hoặc header `X-ZEvent-Signature`.
     * INPUT: InboxChannel $channel, Request $request.
     * OUTPUT: bool (true nếu chữ ký khớp hoặc GET ping hợp lệ).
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
     * CHỨC NĂNG: Bóc tách payload Webhook Zalo OA (`user_send_*`) thành danh sách `InboundMessageDto`.
     * INPUT: InboxChannel $channel, Request $request.
     * OUTPUT: list<InboundMessageDto> (bỏ qua sự kiện echo `oa_send_*` hoặc sai OA ID).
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
        $isInbound = str_starts_with($eventName, 'user_send_');
        $isEcho = str_starts_with($eventName, 'oa_send_');

        if ($eventName === '' || (! $isInbound && ! $isEcho)) {
            return [];
        }

        $senderId = trim((string) data_get($payload, 'sender.id', ''));
        $recipientId = trim((string) data_get($payload, 'recipient.id', ''));

        if ($isEcho) {
            $oaId = $senderId;
            if (
                $channel->external_channel_id
                && $oaId !== ''
                && $oaId !== (string) $channel->external_channel_id
            ) {
                return [];
            }

            $customerExternalId = $recipientId;
            if ($customerExternalId === '' || ($channel->external_channel_id && $customerExternalId === (string) $channel->external_channel_id)) {
                return [];
            }
        } else {
            $oaId = $recipientId;
            if (
                $channel->external_channel_id
                && $oaId !== ''
                && $oaId !== (string) $channel->external_channel_id
            ) {
                return [];
            }

            $customerExternalId = $senderId;
            if ($customerExternalId === '' || ($channel->external_channel_id && $customerExternalId === (string) $channel->external_channel_id)) {
                return [];
            }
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

        $context = [
            'event_name' => $eventName,
            'oa_id'      => $oaId !== '' ? $oaId : $channel->external_channel_id,
            'app_id'     => isset($payload['app_id']) ? (string) $payload['app_id'] : null,
        ];
        if ($isEcho) {
            $context['source'] = 'zalo_oa_echo';
            $adminId = data_get($payload, 'sender.admin_id');
            if ($adminId !== null && $adminId !== '') {
                $context['admin_id'] = (string) $adminId;
            }
        }

        return [
            new InboundMessageDto(
                externalUserId: $customerExternalId,
                externalMessageId: $msgId,
                messageType: $messageType,
                content: $finalContent,
                attachments: $attachments,
                sentAt: $sentAt,
                context: $context,
                rawPayload: $payload,
                isEcho: $isEcho,
            ),
        ];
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
     * CHỨC NĂNG: Lấy OA Secret Key (Webhook Secret) dùng tính `X-ZEvent-Signature` (không fallback `app_secret`).
     * INPUT: InboxChannel $channel. OUTPUT: ?string.
     */
    private function resolveWebhookSecret(InboxChannel $channel): ?string
    {
        return $this->tokens->getCredential($channel, 'oa_secret_key');
    }
}
