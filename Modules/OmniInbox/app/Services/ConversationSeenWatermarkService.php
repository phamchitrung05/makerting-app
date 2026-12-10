<?php

namespace Modules\OmniInbox\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service quản lý "dấu kẹp trang" (`staff_last_seen_message_id`)
 * theo dõi mốc tin nhắn mới nhất nhân viên thực sự đã xem trên từng hội thoại.
 * =====================================================================
 *
 * Đảm bảo:
 * - Dấu kẹp chỉ tiến lên đơn điệu (không bao giờ lùi) khi nhân viên chủ động xem,
 *   gửi tin nhắn hoặc duyệt nháp AI.
 * - Không bị ảnh hưởng khi polling chạy ngầm (`mark_seen=0`) hoặc `AI Auto` trả lời.
 * - Với hội thoại cũ chưa từng có dấu kẹp (`null`), tự fallback về tin nhắn gần nhất
 *   do nhân viên gửi (`sender_type = staff`) để tính chính xác số tin mới phát sinh.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - advanceToLatest(): đẩy dấu kẹp tới tin nhắn mới nhất (hoặc `upToMessageId`) & xóa unread nếu cần.
 * - staffMessageAttributes(): sinh mảng cột watermark để gộp khi nhân viên gửi tin / duyệt nháp.
 * - resolveEffectiveCheckpointId(): xác định mốc ID tin nhắn đã xem hiệu lực (có fallback).
 * - countUnseenSinceCheckpoint(): đếm số tin phát sinh sau mốc đã xem cho 1 hội thoại.
 * - attachUnseenCounts(): gắn hàng loạt `unseen_since_checkpoint_count` cho danh sách hội thoại (tránh N+1).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboxConversation` (đơn lẻ hoặc danh sách) và tùy chọn `upToMessageId`.
 * - OUTPUT: Hội thoại đã cập nhật watermark / số lượng tin chưa xem sau mốc dấu kẹp.
 * =====================================================================
 */
class ConversationSeenWatermarkService
{
    /**
     * CHỨC NĂNG: Tiến `staff_last_seen_message_id` lên tin mới nhất (hoặc tới `upToMessageId`).
     * INPUT: InboxConversation $conversation, ?int $upToMessageId, bool $clearUnread, bool $touchTimestamp.
     * OUTPUT: InboxConversation. SIDE EFFECT: UPDATE `inbox_conversations` khi có thay đổi.
     */
    public function advanceToLatest(
        InboxConversation $conversation,
        ?int $upToMessageId = null,
        bool $clearUnread = true,
        bool $touchTimestamp = false,
    ): InboxConversation {
        $msgQuery = InboxMessage::query()->where('conversation_id', $conversation->id);
        if ($upToMessageId !== null && $upToMessageId > 0) {
            $msgQuery->where('id', '<=', $upToMessageId);
        }

        $candidateId = (int) ($msgQuery->max('id') ?? 0);
        $currentId = (int) ($conversation->staff_last_seen_message_id ?? 0);
        $nextId = max($currentId, $candidateId);

        $updates = [];
        if ($nextId > $currentId) {
            $updates['staff_last_seen_message_id'] = $nextId;
            $updates['staff_last_seen_at'] = now();
        } elseif ($touchTimestamp || ($clearUnread && (int) $conversation->unread_count > 0) || ($nextId > 0 && $conversation->staff_last_seen_at === null)) {
            $updates['staff_last_seen_at'] = now();
        }

        if ($clearUnread && (int) $conversation->unread_count > 0) {
            $updates['unread_count'] = 0;
        }

        if ($updates !== []) {
            $conversation->forceFill($updates)->save();
        }

        return $conversation;
    }

    /**
     * CHỨC NĂNG: Trả về mảng thuộc tính watermark để gộp khi nhân viên gửi tin hoặc duyệt nháp AI.
     * INPUT: InboxConversation $conversation, InboxMessage $staffMessage, ?CarbonInterface $seenAt.
     * OUTPUT: array{staff_last_seen_message_id: int, staff_last_seen_at: CarbonInterface}.
     *
     * @return array<string, mixed>
     */
    public function staffMessageAttributes(
        InboxConversation $conversation,
        InboxMessage $staffMessage,
        ?CarbonInterface $seenAt = null,
    ): array {
        $currentId = (int) ($conversation->staff_last_seen_message_id ?? 0);

        return [
            'staff_last_seen_message_id' => max($currentId, (int) $staffMessage->id),
            'staff_last_seen_at'         => $seenAt ?? now(),
        ];
    }

    /**
     * CHỨC NĂNG: Xác định mốc tin nhắn đã xem hiệu lực (ưu tiên `staff_last_seen_message_id`,
     * fallback sang tin nhắn cuối do nhân viên gửi nếu hội thoại cũ chưa có dấu kẹp).
     * INPUT: InboxConversation $conversation, ?Collection $loadedMessages.
     * OUTPUT: ?int.
     */
    public function resolveEffectiveCheckpointId(
        InboxConversation $conversation,
        ?Collection $loadedMessages = null,
    ): ?int {
        if ($conversation->staff_last_seen_message_id !== null) {
            return (int) $conversation->staff_last_seen_message_id;
        }

        if ($loadedMessages !== null) {
            $lastStaff = $loadedMessages
                ->filter(static fn (InboxMessage $m) => $m->direction === MessageDirection::Outbound->value
                    && $m->sender_type === MessageSenderType::Staff->value)
                ->max('id');

            return $lastStaff !== null ? (int) $lastStaff : null;
        }

        $lastStaff = InboxMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', MessageDirection::Outbound->value)
            ->where('sender_type', MessageSenderType::Staff->value)
            ->max('id');

        return $lastStaff !== null ? (int) $lastStaff : null;
    }

    /**
     * CHỨC NĂNG: Đếm số tin nhắn phát sinh sau mốc dấu kẹp của nhân viên cho 1 hội thoại.
     * INPUT: InboxConversation $conversation. OUTPUT: int.
     */
    public function countUnseenSinceCheckpoint(InboxConversation $conversation): int
    {
        if ($conversation->relationLoaded('messages')) {
            $checkpointId = $this->resolveEffectiveCheckpointId($conversation, $conversation->messages);
            if ($checkpointId === null) {
                return $conversation->messages->count();
            }

            return $conversation->messages
                ->filter(static fn (InboxMessage $m) => (int) $m->id > $checkpointId)
                ->count();
        }

        $checkpointId = $this->resolveEffectiveCheckpointId($conversation);
        $query = InboxMessage::query()->where('conversation_id', $conversation->id);
        if ($checkpointId !== null) {
            $query->where('id', '>', $checkpointId);
        }

        return (int) $query->count();
    }

    /**
     * CHỨC NĂNG: Gắn hàng loạt thuộc tính `unseen_since_checkpoint_count` cho danh sách hội thoại
     * bằng tối đa 2 câu SQL tổng hợp (tránh N+1 trên trang danh sách Live Chat).
     * INPUT: iterable<InboxConversation> $conversations. OUTPUT: void.
     *
     * @param  iterable<InboxConversation>  $conversations
     */
    public function attachUnseenCounts(iterable $conversations): void
    {
        $items = [];
        foreach ($conversations as $conv) {
            if ($conv instanceof InboxConversation) {
                $items[] = $conv;
            }
        }

        if ($items === []) {
            return;
        }

        $nullCheckpointIds = [];
        foreach ($items as $conv) {
            if ($conv->staff_last_seen_message_id === null) {
                $nullCheckpointIds[] = (int) $conv->id;
            }
        }

        $fallbackStaffMap = [];
        if ($nullCheckpointIds !== []) {
            $fallbackStaffMap = InboxMessage::query()
                ->selectRaw('conversation_id, MAX(id) as last_staff_id')
                ->whereIn('conversation_id', array_values(array_unique($nullCheckpointIds)))
                ->where('direction', MessageDirection::Outbound->value)
                ->where('sender_type', MessageSenderType::Staff->value)
                ->groupBy('conversation_id')
                ->pluck('last_staff_id', 'conversation_id')
                ->map(static fn ($id) => (int) $id)
                ->all();
        }

        $checkpoints = [];
        foreach ($items as $conv) {
            $id = (int) $conv->id;
            $checkpoints[$id] = $conv->staff_last_seen_message_id !== null
                ? (int) $conv->staff_last_seen_message_id
                : ($fallbackStaffMap[$id] ?? 0);
        }

        $cases = [];
        $bindings = [];
        foreach ($checkpoints as $convId => $checkpointId) {
            $cases[] = 'WHEN ? THEN ?';
            $bindings[] = $convId;
            $bindings[] = $checkpointId;
        }

        $caseSql = 'CASE conversation_id ' . implode(' ', $cases) . ' ELSE 0 END';

        $counts = InboxMessage::query()
            ->selectRaw('conversation_id, COUNT(*) as unseen_total')
            ->whereIn('conversation_id', array_keys($checkpoints))
            ->whereRaw("id > ({$caseSql})", $bindings)
            ->groupBy('conversation_id')
            ->pluck('unseen_total', 'conversation_id');

        foreach ($items as $conv) {
            $conv->setAttribute('unseen_since_checkpoint_count', (int) ($counts[$conv->id] ?? 0));
        }
    }
}
