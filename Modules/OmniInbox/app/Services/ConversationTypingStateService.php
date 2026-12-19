<?php

namespace Modules\OmniInbox\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Modules\OmniInbox\Events\InboxRealtimeBroadcast;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Quản lý trạng thái "khách đang gõ tin nhắn" (`typing`)
 * trong Cache (TTL ngắn) phục vụ Adaptive Debounce và hiển thị real-time
 * trên Live Chat OmniInbox (`ConversationTypingStateService`).
 * =====================================================================
 *
 * Nguyên tắc hoạt động:
 * - Khi `zca-bridge` đẩy webhook `event_type = 'typing'`, chỉ ghi nhận nếu
 *   người gõ là khách hàng (bỏ qua chính nick kênh và `owner_zalo_uids`).
 * - Lưu khóa Cache `omni_inbox:typing:{conversationId}` với TTL 6 giây
 *   (không ghi DB) và phát `InboxRealtimeBroadcast` (`inbox.conversation.typing`).
 * - Khi có tin nhắn thật từ khách đi vào DB, xóa ngay xung `typing` cũ để
 *   không trì hoãn thừa sau lúc khách vừa bấm Gửi.
 * - `ProcessInboundDebounceJob` hỏi `shouldDeferForTyping()`: chừng nào
 *   xung `typing` còn sống và chưa chạm trần an toàn (120 giây), job tự hoãn
 *   thêm 4 giây để gom trọn chuỗi tin nhắn của khách rồi mới gọi AI 1 lần.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - recordInboundTyping(): ghi Cache typing + phát broadcast real-time cho hội thoại.
 * - clearForConversation(): xóa trạng thái typing cũ khi tin nhắn thật vừa tới.
 * - getActiveTypingState(): đọc trạng thái typing đang hiệu lực của hội thoại.
 * - shouldDeferForTyping(): quyết định có gia hạn chờ thêm 4s hay không (có trần 120s).
 * - clearBurstTracker(): xóa mốc bắt đầu chuỗi chờ khi AI bắt đầu xử lý.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboxChannel`, payload webhook `typing`, hoặc `int $conversationId`.
 * - OUTPUT: Trạng thái typing đang hoạt động hoặc số giây cần gia hạn chờ (`?int`).
 * =====================================================================
 */
class ConversationTypingStateService
{
    /** Thời gian sống của mỗi xung `typing` kể từ xung cuối cùng (giây). */
    public const TYPING_TTL_SECONDS = 6;

    /** Số giây gia hạn mỗi nhịp khi phát hiện khách vẫn đang gõ. */
    public const EXTENSION_DELAY_SECONDS = 4;

    /** Trần chờ an toàn tối đa cho 1 chuỗi typing liên tục tránh kẹt vô hạn (giây). */
    public const MAX_TYPING_WAIT_SECONDS = 120;

    public function __construct(
        protected readonly ChannelTokenService $tokens,
        protected readonly OmniInboxConfigService $config,
    ) {}

    /**
     * CHỨC NĂNG: Ghi nhận xung `typing` từ webhook nền tảng (Zalo Cá nhân) vào Cache
     * và phát sự kiện real-time `inbox.conversation.typing` xuống Live Chat.
     * INPUT: InboxChannel $channel, array<string, mixed> $payload.
     * OUTPUT: ?array<string, mixed> trạng thái đã lưu (null nếu bỏ qua hoặc không tìm thấy hội thoại).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    public function recordInboundTyping(InboxChannel $channel, array $payload): ?array
    {
        if (! empty($payload['is_self'])) {
            return null;
        }

        $threadId = trim((string) ($payload['thread_id'] ?? ''));
        if ($threadId === '') {
            return null;
        }

        $senderUid = trim((string) ($payload['sender_uid'] ?? ''));
        $ownUid = trim((string) ($this->tokens->getCredential($channel, 'own_uid') ?? $channel->external_channel_id ?? ''));
        if ($ownUid !== '' && $senderUid !== '' && $senderUid === $ownUid) {
            return null;
        }

        $ownerUids = $this->config->ownerUids($channel);
        if ($senderUid !== '' && in_array($senderUid, $ownerUids, true)) {
            return null;
        }

        $contact = InboxContact::query()
            ->where('inbox_channel_id', $channel->id)
            ->where('external_user_id', $threadId)
            ->first();

        if ($contact === null) {
            return null;
        }

        $conversation = InboxConversation::query()
            ->where('inbox_channel_id', $channel->id)
            ->where('inbox_contact_id', $contact->id)
            ->first();

        if ($conversation === null || $conversation->isInternalAssistantRoom()) {
            return null;
        }

        $rawSenderName = trim((string) ($payload['sender_name'] ?? ''));
        $resolvedSenderName = $rawSenderName !== ''
            ? $rawSenderName
            : ($conversation->thread_type === 'group' ? 'Khách hàng' : ($contact->display_name ?: 'Khách hàng'));

        $nowMs = (int) round(microtime(true) * 1000);
        $ttlMs = self::TYPING_TTL_SECONDS * 1000;

        $state = [
            'conversation_id' => (int) $conversation->id,
            'channel_id'      => (int) $channel->id,
            'thread_type'     => (string) ($conversation->thread_type ?: 'user'),
            'sender_uid'      => $senderUid !== '' ? $senderUid : null,
            'sender_name'     => $resolvedSenderName,
            'last_typing_at'  => $nowMs,
            'expires_at_ms'   => $nowMs + $ttlMs,
        ];

        Cache::put(
            $this->typingCacheKey((int) $conversation->id),
            $state,
            now()->addSeconds(self::TYPING_TTL_SECONDS),
        );

        try {
            event(new InboxRealtimeBroadcast((int) $conversation->id, 'inbox.conversation.typing', [
                'event'           => 'inbox.conversation.typing',
                'conversation_id' => (int) $conversation->id,
                'is_typing'       => true,
                'sender_uid'      => $state['sender_uid'],
                'sender_name'     => $state['sender_name'],
                'thread_type'     => $state['thread_type'],
                'ttl_ms'          => $ttlMs,
                'sent_at'         => now()->toIso8601String(),
            ]));
        } catch (Throwable $e) {
            Log::warning('OmniInbox typing realtime broadcast failed', [
                'conversation_id' => $conversation->id,
                'error'           => $e->getMessage(),
            ]);
        }

        return $state;
    }

    /**
     * CHỨC NĂNG: Xóa xung `typing` cũ khi khách vừa gửi xong tin nhắn thật để tránh trì hoãn thừa.
     * INPUT: int $conversationId. OUTPUT: void.
     */
    public function clearForConversation(int $conversationId): void
    {
        Cache::forget($this->typingCacheKey($conversationId));
    }

    /**
     * CHỨC NĂNG: Đọc trạng thái `typing` đang còn hiệu lực của một cuộc hội thoại.
     * INPUT: int $conversationId. OUTPUT: ?array<string, mixed>.
     *
     * @return array<string, mixed>|null
     */
    public function getActiveTypingState(int $conversationId): ?array
    {
        $state = Cache::get($this->typingCacheKey($conversationId));
        if (! is_array($state)) {
            return null;
        }

        $nowMs = (int) round(microtime(true) * 1000);
        if ((int) ($state['expires_at_ms'] ?? 0) <= $nowMs) {
            Cache::forget($this->typingCacheKey($conversationId));

            return null;
        }

        return $state;
    }

    /**
     * CHỨC NĂNG: Kiểm tra Job gom tin có cần gia hạn chờ thêm vì khách vẫn đang gõ hay không.
     * Nếu còn xung `typing` hợp lệ và chưa vượt `MAX_TYPING_WAIT_SECONDS` (120s) thì trả số giây cần hoãn (4s),
     * ngược lại dọn mốc burst và trả `null` để AI tiến hành xử lý.
     * INPUT: int $conversationId. OUTPUT: ?int.
     */
    public function shouldDeferForTyping(int $conversationId): ?int
    {
        if ($this->getActiveTypingState($conversationId) === null) {
            $this->clearBurstTracker($conversationId);

            return null;
        }

        $burstKey = $this->burstStartCacheKey($conversationId);
        $nowTs = now()->getTimestamp();
        $startedAt = Cache::get($burstKey);

        if (! is_numeric($startedAt)) {
            $startedAt = $nowTs;
            Cache::put($burstKey, $startedAt, now()->addSeconds(self::MAX_TYPING_WAIT_SECONDS + 60));
        }

        if (($nowTs - (int) $startedAt) >= self::MAX_TYPING_WAIT_SECONDS) {
            $this->clearBurstTracker($conversationId);

            return null;
        }

        return self::EXTENSION_DELAY_SECONDS;
    }

    /**
     * CHỨC NĂNG: Xóa mốc bắt đầu phiên chờ typing khi AI chính thức chạy xử lý hội thoại.
     * INPUT: int $conversationId. OUTPUT: void.
     */
    public function clearBurstTracker(int $conversationId): void
    {
        Cache::forget($this->burstStartCacheKey($conversationId));
    }

    /**
     * CHỨC NĂNG: Tạo khóa Cache lưu trạng thái đang gõ cho từng hội thoại.
     */
    public function typingCacheKey(int $conversationId): string
    {
        return "omni_inbox:typing:{$conversationId}";
    }

    /**
     * CHỨC NĂNG: Tạo khóa Cache lưu mốc bắt đầu chuỗi gia hạn chờ typing của hội thoại.
     */
    public function burstStartCacheKey(int $conversationId): string
    {
        return "omni_inbox:typing_burst_start:{$conversationId}";
    }
}
