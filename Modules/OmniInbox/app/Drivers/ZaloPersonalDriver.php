<?php

namespace Modules\OmniInbox\Drivers;

use Illuminate\Http\Request;
use Modules\Core\Services\CredentialVault;
use Modules\OmniInbox\Contracts\InboxChannelDriverContract;
use Modules\OmniInbox\Contracts\QrSessionCapableDriverContract;
use Modules\OmniInbox\Contracts\TypingIndicatorDriverContract;
use Modules\OmniInbox\Drivers\ZaloPersonal\ZaloPersonalBridgeClient;
use Modules\OmniInbox\Drivers\ZaloPersonal\ZaloPersonalDirectoryClient;
use Modules\OmniInbox\Drivers\ZaloPersonal\ZaloPersonalSessionManager;
use Modules\OmniInbox\Drivers\ZaloPersonal\ZaloPersonalWebhookParser;
use Modules\OmniInbox\DTOs\OutboundMessageDto;
use Modules\OmniInbox\DTOs\ReplyWindowStatusDto;
use Modules\OmniInbox\Enums\ChannelAuthType;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Services\ChannelTokenService;
use RuntimeException;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Driver Facade tích hợp Zalo Cá nhân (`zalo_personal`)
 * thông qua `zca-bridge` hỗ trợ cả chat 1-1 (`user`) và Nhóm (`group`).
 * =====================================================================
 *
 * Cấu trúc tương đồng `ZaloOaDriver`:
 * - Implement `InboxChannelDriverContract`, `TypingIndicatorDriverContract`
 *   và `QrSessionCapableDriverContract`.
 * - Ủy quyền gọi HTTP nội bộ sang `ZaloPersonalBridgeClient` và xác thực/bóc
 *   tách Webhook HMAC sang `ZaloPersonalWebhookParser`.
 * - Lưu credentials phiên QR (`cookie`, `imei`, `user_agent`, `own_uid`) đã
 *   mã hóa qua `ChannelTokenService` / `CredentialVault`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - platform() / verifyWebhook() / parseWebhook() / checkReplyWindow() / send() / testConnection()
 * - sendTypingIndicator()
 * - startQrLogin() / pollQrStatus() / restoreSession() / disconnectSession()
 * - findUserByPhone()
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboxChannel`, `InboxConversation`, `Request`, `OutboundMessageDto`.
 * - OUTPUT: Trạng thái QR/session, danh sách `InboundMessageDto`, kết quả gửi tin.
 * =====================================================================
 */
class ZaloPersonalDriver implements InboxChannelDriverContract, QrSessionCapableDriverContract, TypingIndicatorDriverContract
{
    private readonly ZaloPersonalBridgeClient $bridge;
    private readonly ZaloPersonalWebhookParser $webhook;
    private readonly ZaloPersonalSessionManager $sessions;
    private readonly ZaloPersonalDirectoryClient $directory;

    public function __construct(
        protected readonly ChannelTokenService $tokens,
        protected readonly CredentialVault $vault,
        ?ZaloPersonalBridgeClient $bridge = null,
        ?ZaloPersonalWebhookParser $webhook = null,
        ?ZaloPersonalSessionManager $sessions = null,
        ?ZaloPersonalDirectoryClient $directory = null,
    ) {
        $this->bridge = $bridge ?? new ZaloPersonalBridgeClient($tokens);
        $this->webhook = $webhook ?? new ZaloPersonalWebhookParser($tokens);
        $this->sessions = $sessions ?? new ZaloPersonalSessionManager($tokens, $this->bridge);
        $this->directory = $directory ?? new ZaloPersonalDirectoryClient($tokens, $this->bridge);
    }

    /**
     * CHỨC NĂNG: Trả về mã nền tảng tương ứng trong enum `InboxPlatform`.
     * INPUT: không. OUTPUT: string ('zalo_personal').
     */
    public function platform(): string
    {
        return InboxPlatform::ZaloPersonal->value;
    }

    /**
     * CHỨC NĂNG: Xác minh Webhook GET (`verify_token`) hoặc POST (`X-Zca-Bridge-Signature`).
     * INPUT: InboxChannel $channel, Request $request. OUTPUT: bool.
     */
    public function verifyWebhook(InboxChannel $channel, Request $request): bool
    {
        return $this->webhook->verifyWebhook($channel, $request);
    }

    /**
     * CHỨC NĂNG: Bóc tách sự kiện từ `zca-bridge` thành danh sách `InboundMessageDto`.
     * INPUT: InboxChannel $channel, Request $request. OUTPUT: list<InboundMessageDto>.
     *
     * @return list<\Modules\OmniInbox\DTOs\InboundMessageDto>
     */
    public function parseWebhook(InboxChannel $channel, Request $request): array
    {
        return $this->webhook->parseWebhook($channel, $request);
    }

    /**
     * CHỨC NĂNG: Kiểm tra cửa sổ trả lời (Zalo cá nhân không bị khóa 48h như Zalo OA).
     * INPUT: InboxChannel $channel, InboxConversation $conversation. OUTPUT: ReplyWindowStatusDto.
     */
    public function checkReplyWindow(InboxChannel $channel, InboxConversation $conversation): ReplyWindowStatusDto
    {
        return new ReplyWindowStatusDto(
            canSendFreeReply: true,
            requiresTagOrTemplate: false,
            expiresAt: null,
            reason: null,
        );
    }

    /**
     * CHỨC NĂNG: Gửi tin nhắn văn bản hoặc hình ảnh/tệp cho User hoặc Group qua `zca-bridge`.
     * INPUT: InboxChannel $channel, InboxConversation $conversation, OutboundMessageDto $message.
     * OUTPUT: array{external_message_id: ?string, delivery_status: string, raw: array<string, mixed>}.
     * EXCEPTION: RuntimeException khi nội dung trống hoặc Bridge trả lỗi.
     *
     * @return array{external_message_id: ?string, delivery_status: string, raw: array<string, mixed>}
     */
    public function send(InboxChannel $channel, InboxConversation $conversation, OutboundMessageDto $message): array
    {
        $text = trim((string) ($message->text ?? ''));
        if ($text !== '' && $message->buttons !== []) {
            $buttonHints = collect($message->buttons)
                ->map(static fn (array $btn): string => trim((string) ($btn['title'] ?? '')) . (! empty($btn['url']) ? " ({$btn['url']})" : ''))
                ->filter()
                ->implode(' | ');
            if ($buttonHints !== '') {
                $text .= "\n\n" . $buttonHints;
            }
        }

        $attachments = [];
        foreach ($message->attachments as $att) {
            if (! is_array($att)) {
                continue;
            }
            $url = $this->resolveAbsoluteAttachmentUrl((string) ($att['url'] ?? ''));
            if ($url !== '') {
                $attachments[] = array_filter([
                    'url'      => $url,
                    'filename' => isset($att['filename']) && is_string($att['filename']) ? trim($att['filename']) : null,
                ], static fn ($v): bool => $v !== null && $v !== '');
            }
        }

        if ($text === '' && $attachments === []) {
            throw new RuntimeException('Nội dung gửi đi trống, không có văn bản hoặc tệp đính kèm.');
        }

        $threadType = strtolower(trim((string) ($conversation->thread_type ?: 'user'))) === 'group'
            ? 'group'
            : 'user';

        $mentions = $threadType === 'group' && $text !== ''
            ? $this->sanitizeOutgoingMentions($message->platformOptions['mentions'] ?? [])
            : [];

        $quoteMeta = $this->sanitizeOutgoingQuote($message->platformOptions['quote'] ?? null);

        $payload = [
            'thread_id'   => $message->recipientExternalId,
            'thread_type' => $threadType,
            'content'     => $text,
            'attachments' => $attachments,
        ];
        if ($mentions !== []) {
            $payload['mentions'] = $mentions;
        }
        if ($quoteMeta !== null) {
            $payload['quote'] = $quoteMeta;
        }

        try {
            $res = $this->bridge->sendMessage($channel, $payload);
        } catch (Throwable $e) {
            if ($quoteMeta === null) {
                throw $e;
            }
            // Fallback an toàn: nếu Zalo từ chối /quote (tin cũ/không tương thích), gửi lại tin thường để không mất tin.
            unset($payload['quote']);
            $res = $this->bridge->sendMessage($channel, $payload);
        }

        $externalMsgId = isset($res['external_message_id']) && $res['external_message_id'] !== ''
            ? (string) $res['external_message_id']
            : null;

        return [
            'external_message_id' => $externalMsgId,
            'delivery_status'     => 'sent',
            'raw'                 => $res,
        ];
    }

    /**
     * CHỨC NĂNG: Gửi hoặc duy trì/dừng trạng thái đang nhập (`typing_on` | `typing_keepalive` | `typing_off`) qua `zca-bridge`.
     * INPUT: InboxChannel $channel, InboxConversation $conversation, string $action. OUTPUT: void.
     */
    public function sendTypingIndicator(
        InboxChannel $channel,
        InboxConversation $conversation,
        string $action = 'typing_on',
    ): void {
        if (! in_array($action, ['typing_on', 'typing_keepalive', 'typing_off'], true)) {
            return;
        }

        $conversation->loadMissing('contact');
        $threadId = trim((string) ($conversation->contact?->external_user_id ?? ''));
        if ($threadId === '') {
            return;
        }

        $threadType = strtolower(trim((string) ($conversation->thread_type ?: 'user'))) === 'group'
            ? 'group'
            : 'user';

        $options = match ($action) {
            'typing_keepalive' => [
                'action'      => 'typing_on',
                'keepalive'   => true,
                'interval_ms' => 3500,
                'ttl_ms'      => max(20, app(\Modules\OmniInbox\Services\OmniInboxConfigService::class)->aiTimeoutSeconds() + 15) * 1000,
            ],
            'typing_off' => [
                'action' => 'typing_off',
            ],
            default => [],
        };

        try {
            $this->bridge->sendTyping($channel, $threadId, $threadType, $options);
        } catch (Throwable) {
            // Best-effort: lỗi typing tuyệt đối không được chặn luồng gửi tin chính.
        }
    }

    /**
     * CHỨC NĂNG: Kiểm tra trạng thái phiên Zalo Cá nhân đang chạy trên `zca-bridge`.
     * INPUT: InboxChannel $channel.
     * OUTPUT: array{ok: bool, message: string, profile?: array<string, mixed>}.
     *
     * @return array{ok: bool, message: string, profile?: array<string, mixed>}
     */
    public function testConnection(InboxChannel $channel): array
    {
        try {
            $status = $this->bridge->getSessionStatus($channel, consumeCredentials: false);
        } catch (Throwable $e) {
            return [
                'ok'      => false,
                'message' => $e->getMessage(),
            ];
        }

        $state = (string) ($status['state'] ?? 'disconnected');
        if ($state !== 'connected') {
            $detail = ! empty($status['last_error']) ? " ({$status['last_error']})" : '';

            return [
                'ok'      => false,
                'message' => "Phiên Zalo Cá nhân đang ở trạng thái [{$state}]{$detail}. Vui lòng quét lại mã QR hoặc khôi phục phiên.",
            ];
        }

        $ownUid = (string) ($status['own_uid'] ?? $channel->external_channel_id ?? '');
        $displayName = (string) ($status['display_name'] ?? $channel->name);

        return [
            'ok'      => true,
            'message' => "Kết nối Zalo Cá nhân \"{$displayName}\" (UID: {$ownUid}) thành công.",
            'profile' => [
                'id'         => $ownUid !== '' ? $ownUid : null,
                'name'       => $displayName,
                'avatar_url' => isset($status['avatar_url']) ? (string) $status['avatar_url'] : null,
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function startQrLogin(InboxChannel $channel): array
    {
        return $this->sessions->startQrLogin($channel);
    }

    /** @return array<string, mixed> */
    public function pollQrStatus(InboxChannel $channel): array
    {
        return $this->sessions->pollQrStatus($channel);
    }

    /** @return array<string, mixed> */
    public function restoreSession(InboxChannel $channel): array
    {
        return $this->sessions->restoreSession($channel);
    }

    /** @return array<string, mixed> */
    public function disconnectSession(InboxChannel $channel): array
    {
        return $this->sessions->disconnectSession($channel);
    }

    /** @return array<string, mixed> */
    public function findUserByPhone(InboxChannel $channel, string $phone): array
    {
        return $this->directory->findUserByPhone($channel, $phone);
    }

    /** @return array{name?: ?string, avatar_url?: ?string}|null */
    public function fetchSenderProfile(InboxChannel $channel, string $externalUserId): ?array
    {
        return $this->directory->fetchSenderProfile($channel, $externalUserId);
    }

    /** @return array{group: array<string, mixed>, members: list<array<string, mixed>>, source: string} */
    public function fetchGroupMembers(InboxChannel $channel, InboxConversation $conversation): array
    {
        return $this->directory->fetchGroupMembers($channel, $conversation);
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa URL đính kèm tương đối (`/storage/...`) thành URL đầy đủ `http(s)://...`
     * để `zca-bridge` tải được Buffer trên cả local lẫn VPS.
     * INPUT: string $rawUrl. OUTPUT: string.
     */
    private function resolveAbsoluteAttachmentUrl(string $rawUrl): string
    {
        $url = trim($rawUrl);
        if ($url === '') {
            return '';
        }

        if (preg_match('/^https?:\/\//i', $url) === 1) {
            return $url;
        }

        if (str_starts_with($url, '//')) {
            return 'https:' . $url;
        }

        $baseUrl = rtrim(trim((string) (
            config('omniinbox.zca_bridge.webhook_base_url')
            ?: config('app.url')
            ?: url('/')
        )), '/');

        if ($baseUrl === '' || preg_match('/^https?:\/\//i', $baseUrl) !== 1) {
            return url($url);
        }

        return $baseUrl . '/' . ltrim($url, '/');
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa danh sách `@mention` hợp lệ gửi sang `zca-bridge` cho Nhóm Zalo.
     * INPUT: mixed $rawMentions. OUTPUT: list<array<string, mixed>>.
     *
     * @return list<array<string, mixed>>
     */
    private function sanitizeOutgoingMentions(mixed $rawMentions): array
    {
        if (! is_array($rawMentions)) {
            return [];
        }

        $mentions = [];
        foreach ($rawMentions as $item) {
            if (! is_array($item)) {
                continue;
            }
            $uid = trim((string) ($item['uid'] ?? ''));
            if ($uid === '') {
                continue;
            }

            $entry = [
                'uid' => $uid,
                'pos' => max(0, (int) ($item['pos'] ?? 0)),
                'len' => max(0, (int) ($item['len'] ?? 0)),
            ];
            if (! empty($item['mention_text']) && is_string($item['mention_text'])) {
                $entry['mention_text'] = $item['mention_text'];
                if ($entry['len'] <= 0) {
                    $entry['len'] = mb_strlen($entry['mention_text'], 'UTF-8');
                }
            }
            if ($entry['len'] > 0 || ! empty($entry['mention_text'])) {
                $mentions[] = $entry;
            }
        }

        return $mentions;
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa payload `quote_meta` gửi sang `zca-bridge` cho API Reply Quote Zalo.
     * INPUT: mixed $rawQuoteOption (`platformOptions['quote']`). OUTPUT: ?array<string, mixed>.
     *
     * @return array<string, mixed>|null
     */
    private function sanitizeOutgoingQuote(mixed $rawQuoteOption): ?array
    {
        if (! is_array($rawQuoteOption)) {
            return null;
        }

        $meta = is_array($rawQuoteOption['quote_meta'] ?? null)
            ? $rawQuoteOption['quote_meta']
            : $rawQuoteOption;

        $uidFrom = trim((string) ($meta['uidFrom'] ?? ''));
        $msgId = trim((string) ($meta['msgId'] ?? ''));
        $cliMsgId = trim((string) ($meta['cliMsgId'] ?? ''));
        $msgType = trim((string) ($meta['msgType'] ?? 'webchat'));
        $ts = trim((string) ($meta['ts'] ?? ''));

        if ($uidFrom === '' || $msgId === '' || $cliMsgId === '' || $ts === '') {
            return null;
        }
        if ($msgType === 'group.poll') {
            return null;
        }

        $content = $meta['content'] ?? ($rawQuoteOption['content'] ?? '');
        if ($msgType === 'webchat' && ! is_string($content)) {
            return null;
        }

        return [
            'uidFrom'  => $uidFrom,
            'msgId'    => $msgId,
            'cliMsgId' => $cliMsgId,
            'msgType'  => $msgType !== '' ? $msgType : 'webchat',
            'ts'       => $ts,
            'content'  => $content ?? '',
            'ttl'      => isset($meta['ttl']) && is_numeric($meta['ttl']) ? max(0, (int) $meta['ttl']) : 0,
        ];
    }
}
