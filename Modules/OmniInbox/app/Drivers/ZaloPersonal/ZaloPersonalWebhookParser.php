<?php

namespace Modules\OmniInbox\Drivers\ZaloPersonal;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Modules\OmniInbox\DTOs\InboundMessageDto;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Services\ChannelTokenService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Xác thực HMAC & bóc tách Webhook từ `services/zca-bridge`
 * cho nền tảng Zalo Cá nhân (`zalo_personal`).
 * =====================================================================
 *
 * Bảo vệ endpoint webhook bằng chữ ký `X-Zca-Bridge-Signature` (`sha256=<hmac>`),
 * cập nhật trạng thái kênh khi mất phiên (`session.disconnected`), phân biệt
 * người nhắn trong nhóm (`owner_zalo_uids` / `is_self` -> `isEcho = true`) và
 * chuẩn hóa thành `InboundMessageDto`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - verifyWebhook(InboxChannel $channel, Request $request): kiểm tra HMAC-SHA256 hoặc GET verify_token.
 * - parseWebhook(InboxChannel $channel, Request $request): phân tích sự kiện `message` & `session.disconnected`.
 * - resolveWebhookSecret(InboxChannel $channel): đọc khóa bí mật xác thực chữ ký Bridge.
 * - normalizeAttachments(array $rawAttachments, string $fallbackType): chuẩn hóa ảnh/sticker/file.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboxChannel`, `Request` từ `zca-bridge`.
 * - OUTPUT: bool (verifyWebhook) hoặc `list<InboundMessageDto>` (parseWebhook).
 * =====================================================================
 */
class ZaloPersonalWebhookParser
{
    public function __construct(
        protected readonly ChannelTokenService $tokens,
    ) {}

    /**
     * CHỨC NĂNG: Xác minh chữ ký Webhook `X-Zca-Bridge-Signature` (`sha256=<hex>`) hoặc GET verify_token.
     * INPUT: InboxChannel $channel, Request $request. OUTPUT: bool.
     */
    public function verifyWebhook(InboxChannel $channel, Request $request): bool
    {
        if ($request->isMethod('GET')) {
            $token = (string) ($request->query('verify_token') ?? '');
            $expected = $this->tokens->getCredential($channel, 'verify_token');

            return $expected !== null && hash_equals($expected, $token);
        }

        $secret = $this->resolveWebhookSecret($channel);
        if ($secret === null) {
            return false;
        }

        $signature = trim((string) $request->header('X-Zca-Bridge-Signature', ''));
        if ($signature === '' || ! str_starts_with($signature, 'sha256=')) {
            return false;
        }

        $expected = 'sha256=' . hash_hmac('sha256', (string) $request->getContent(), $secret);

        return hash_equals(strtolower($expected), strtolower($signature));
    }

    /**
     * CHỨC NĂNG: Bóc tách payload Webhook từ `zca-bridge` thành danh sách `InboundMessageDto`.
     * INPUT: InboxChannel $channel, Request $request. OUTPUT: list<InboundMessageDto>.
     * SIDE EFFECT: nếu `event_type === 'session.disconnected'`, cập nhật `channel.status = error`.
     *
     * @return list<InboundMessageDto>
     */
    public function parseWebhook(InboxChannel $channel, Request $request): array
    {
        $rawBody = (string) $request->getContent();
        $payload = $rawBody !== ''
            ? json_decode($rawBody, true, 512, JSON_BIGINT_AS_STRING)
            : $request->all();

        if (! is_array($payload)) {
            return [];
        }

        $eventType = trim((string) ($payload['event_type'] ?? ''));

        if ($eventType === 'session.disconnected') {
            $channel->forceFill([
                'status' => ChannelStatus::Disconnected->value,
            ])->save();

            return [];
        }

        if ($eventType !== 'message') {
            return [];
        }

        $threadId = trim((string) ($payload['thread_id'] ?? ''));
        if ($threadId === '') {
            return [];
        }

        $threadType = strtolower(trim((string) ($payload['thread_type'] ?? 'user'))) === 'group'
            ? 'group'
            : 'user';

        $senderUid = trim((string) ($payload['sender_uid'] ?? ''));
        $ownUid = trim((string) ($this->tokens->getCredential($channel, 'own_uid') ?? $channel->external_channel_id ?? ''));
        $ownerUids = $this->resolveOwnerUids($channel);

        $isSelf = ! empty($payload['is_self']) || ($ownUid !== '' && $senderUid !== '' && $senderUid === $ownUid);
        $isOwner = $senderUid !== '' && in_array($senderUid, $ownerUids, true);
        $isEcho = $isSelf || $isOwner;

        $rawAttachments = is_array($payload['attachments'] ?? null) ? $payload['attachments'] : [];
        $rawMsgType = strtolower(trim((string) ($payload['message_type'] ?? 'text')));
        $rawZaloMsgType = strtolower(trim((string) ($payload['raw_msg_type'] ?? '')));
        [$messageType, $attachments] = $this->normalizeAttachments($rawAttachments, $rawMsgType, $rawZaloMsgType);

        $content = isset($payload['content']) && is_string($payload['content'])
            ? $payload['content']
            : null;
        if (($content === null || trim($content) === '') && ($attachments[0]['type'] ?? null) === 'contact_card') {
            $cardTitle = trim((string) ($attachments[0]['title'] ?? ''));
            $content = $cardTitle !== '' ? $cardTitle : 'Danh thiếp Zalo';
        }
        if (($content === null || trim($content) === '') && $attachments === []) {
            return [];
        }

        $sentAtMs = $payload['sent_at_ms'] ?? null;
        $sentAt = is_numeric($sentAtMs) && (int) $sentAtMs > 0
            ? CarbonImmutable::createFromTimestampMs((int) $sentAtMs)
            : CarbonImmutable::now();

        $threadName = isset($payload['thread_name']) && is_string($payload['thread_name'])
            ? trim($payload['thread_name'])
            : null;
        $threadAvatar = isset($payload['thread_avatar']) && is_string($payload['thread_avatar'])
            ? trim($payload['thread_avatar'])
            : null;
        $senderName = isset($payload['sender_name']) && is_string($payload['sender_name'])
            ? trim($payload['sender_name'])
            : null;
        $senderAvatar = isset($payload['sender_avatar']) && is_string($payload['sender_avatar'])
            ? trim($payload['sender_avatar'])
            : null;

        // Với Nhóm: giữ tên & avatar nhóm; với 1-1: ưu tiên tên & avatar khách (kể cả khi echo dùng thread_name/thread_avatar của khách).
        $contactDisplayName = $threadType === 'group'
            ? ($threadName ?: null)
            : ($isEcho
                ? (($threadName && ! str_starts_with($threadName, 'Khách Zalo ') && $threadName !== $channel->name) ? $threadName : null)
                : ($senderName ?: $threadName ?: null));
        $contactAvatar = $threadType === 'group'
            ? ($threadAvatar !== '' ? $threadAvatar : null)
            : ($isEcho
                ? ($threadAvatar !== '' ? $threadAvatar : null)
                : ($senderAvatar !== '' ? $senderAvatar : ($threadAvatar !== '' ? $threadAvatar : null)));

        $senderRole = $isOwner ? 'owner' : ($isSelf ? 'assistant' : 'customer');
        $enrichedPayload = array_merge($payload, [
            'thread_type' => $threadType,
            'thread_name' => $threadName,
            'sender_uid'  => $senderUid,
            'sender_name' => $senderName,
            'sender_role' => $senderRole,
        ]);

        $externalMessageId = isset($payload['external_message_id']) && $payload['external_message_id'] !== ''
            ? (string) $payload['external_message_id']
            : (isset($payload['event_id']) ? (string) $payload['event_id'] : null);

        return [
            new InboundMessageDto(
                externalUserId: $threadId,
                externalMessageId: $externalMessageId,
                messageType: $messageType,
                content: $content,
                attachments: $attachments,
                sentAt: $sentAt,
                senderDisplayName: $contactDisplayName !== '' ? $contactDisplayName : null,
                senderAvatarUrl: $contactAvatar,
                context: [
                    'thread_type' => $threadType,
                    'thread_name' => $threadName,
                ],
                rawPayload: $enrichedPayload,
                isEcho: $isEcho,
                threadType: $threadType,
                threadTitle: $threadName !== '' ? $threadName : null,
                senderRole: $senderRole,
                senderUid: $senderUid !== '' ? $senderUid : null,
            ),
        ];
    }

    /**
     * CHỨC NĂNG: Lấy khóa bí mật xác thực HMAC-SHA256 của Webhook `zca-bridge`.
     * INPUT: InboxChannel $channel. OUTPUT: ?string.
     */
    public function resolveWebhookSecret(InboxChannel $channel): ?string
    {
        $candidates = [
            $this->tokens->getCredential($channel, 'bridge_secret'),
            config('omniinbox.zca_bridge.webhook_hmac_secret'),
            config('omniinbox.zca_bridge.secret'),
        ];

        foreach ($candidates as $candidate) {
            $secret = trim((string) ($candidate ?? ''));
            if ($secret !== '') {
                return $secret;
            }
        }

        return null;
    }

    /**
     * CHỨC NĂNG: Đọc danh sách UID Zalo của chủ shop / nhân viên nội bộ từ `settings_json`.
     * INPUT: InboxChannel $channel. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    protected function resolveOwnerUids(InboxChannel $channel): array
    {
        $raw = data_get($channel->settings_json, 'owner_zalo_uids', []);
        if (is_string($raw)) {
            $raw = preg_split('/[\s,;]+/', $raw) ?: [];
        }
        if (! is_array($raw)) {
            return [];
        }

        $uids = [];
        foreach ($raw as $uid) {
            $clean = trim((string) $uid);
            if ($clean !== '') {
                $uids[] = $clean;
            }
        }

        return array_values(array_unique($uids));
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa mảng tệp đính kèm từ payload Bridge và suy ra `MessageType` chuẩn.
     * INPUT: array<int, mixed> $rawAttachments, string $fallbackType.
     * OUTPUT: array{0: string, 1: list<array<string, mixed>>}.
     *
     * @param  array<int, mixed>  $rawAttachments
     * @return array{0: string, 1: list<array<string, mixed>>}
     */
    protected function normalizeAttachments(array $rawAttachments, string $fallbackType, string $rawZaloMsgType = ''): array
    {
        $attachments = [];
        $resolvedType = match ($fallbackType) {
            'image'   => MessageType::Image->value,
            'sticker' => MessageType::Sticker->value,
            'file'    => MessageType::File->value,
            default   => MessageType::Text->value,
        };
        if (str_contains($rawZaloMsgType, 'recommended') || $fallbackType === 'contact_card') {
            $resolvedType = MessageType::Text->value;
        }

        foreach ($rawAttachments as $att) {
            if (! is_array($att)) {
                continue;
            }

            $type = strtolower(trim((string) ($att['type'] ?? 'file')));
            $url = isset($att['url']) && is_string($att['url']) ? trim($att['url']) : null;
            $thumb = isset($att['thumb']) && is_string($att['thumb']) ? trim($att['thumb']) : null;
            $title = isset($att['title']) && is_string($att['title']) ? trim($att['title']) : null;
            $stickerId = isset($att['sticker_id']) ? (string) $att['sticker_id'] : null;

            $isContactCard = $type === 'contact_card'
                || str_contains($type, 'recommended')
                || $fallbackType === 'contact_card'
                || str_contains($rawZaloMsgType, 'recommended')
                || (strtolower((string) $url) === 'https://zaloapp.com' && $title !== null && $title !== '');
            if ($isContactCard) {
                $type = 'contact_card';
            }

            $item = array_filter([
                'type'         => $type !== '' ? $type : 'file',
                'url'          => $url !== '' ? $url : null,
                'thumb'        => $thumb !== '' ? $thumb : null,
                'webp_url'     => isset($att['webp_url']) && is_string($att['webp_url']) ? trim($att['webp_url']) : null,
                'sprite_url'   => isset($att['sprite_url']) && is_string($att['sprite_url']) ? trim($att['sprite_url']) : null,
                'total_frames' => isset($att['total_frames']) && is_numeric($att['total_frames']) && (int) $att['total_frames'] > 0
                    ? (int) $att['total_frames']
                    : null,
                'duration'     => isset($att['duration']) && is_numeric($att['duration']) && (int) $att['duration'] > 0
                    ? (int) $att['duration']
                    : null,
                'sticker_id'   => $stickerId !== '' ? $stickerId : null,
                'title'        => $title !== '' ? $title : null,
                'phone'        => isset($att['phone']) && is_string($att['phone']) ? trim($att['phone']) : null,
                'contact_uid'  => isset($att['contact_uid']) && is_string($att['contact_uid']) ? trim($att['contact_uid']) : null,
            ], static fn ($v): bool => $v !== null && $v !== '');

            if ($item === []) {
                continue;
            }

            $attachments[] = $item;

            if ($type === MessageType::Sticker->value || $stickerId !== null) {
                $resolvedType = MessageType::Sticker->value;
            } elseif ($type === 'contact_card') {
                // Danh thiếp Zalo hiển thị như tin nhắn kèm thẻ liên hệ, không coi là tệp tin thiết kế.
                if ($resolvedType === MessageType::File->value) {
                    $resolvedType = MessageType::Text->value;
                }
            } elseif ($type === MessageType::Image->value && $resolvedType !== MessageType::Sticker->value) {
                $resolvedType = MessageType::Image->value;
            } elseif ($resolvedType === MessageType::Text->value) {
                $resolvedType = MessageType::File->value;
            }
        }

        return [$resolvedType, $attachments];
    }
}
