<?php

namespace Modules\OmniInbox\Services;

use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Identity\Models\User;
use Modules\OmniInbox\Models\InboxConversation;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service quản lý danh sách Ghi chú nội bộ theo từng
 * cuộc hội thoại (`internal_notes_json`).
 * =====================================================================
 *
 * Lưu tách biệt hoàn toàn với tab Công việc và không gửi ra cho khách hàng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - normalize(InboxConversation $conversation): trả danh sách ghi chú đã chuẩn hóa (mới nhất trước).
 * - addNote(InboxConversation $conversation, string $content, ?User $user): thêm ghi chú mới.
 * - deleteNote(InboxConversation $conversation, string $noteId): xóa ghi chú theo ID.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboxConversation`, nội dung ghi chú và user tạo.
 * - OUTPUT: Danh sách ghi chú chuẩn hóa hoặc bản ghi hội thoại đã cập nhật DB.
 * =====================================================================
 */
class ConversationNoteService
{
    /**
     * CHỨC NĂNG: Chuẩn hóa mảng ghi chú nội bộ từ `internal_notes_json` (mới nhất lên đầu).
     * INPUT: InboxConversation $conversation. OUTPUT: list<array<string, mixed>>.
     *
     * @return list<array{id: string, content: string, user_id: ?int, user_name: string, created_at: string}>
     */
    public function normalize(InboxConversation $conversation): array
    {
        $raw = is_array($conversation->internal_notes_json) ? $conversation->internal_notes_json : [];
        $items = [];

        foreach ($raw as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $content = trim((string) ($entry['content'] ?? ''));
            if ($content === '') {
                continue;
            }

            $items[] = [
                'id'         => (string) ($entry['id'] ?? Str::uuid()->toString()),
                'content'    => $content,
                'user_id'    => isset($entry['user_id']) && is_numeric($entry['user_id']) ? (int) $entry['user_id'] : null,
                'user_name'  => trim((string) ($entry['user_name'] ?? 'Nhân viên')) ?: 'Nhân viên',
                'created_at' => (string) ($entry['created_at'] ?? now()->toIso8601String()),
            ];
        }

        usort($items, static fn (array $a, array $b): int => strcmp($b['created_at'], $a['created_at']));

        return $items;
    }

    /**
     * CHỨC NĂNG: Thêm một ghi chú nội bộ mới vào đầu danh sách của hội thoại.
     * INPUT: InboxConversation $conversation, string $content, ?User $user.
     * OUTPUT: InboxConversation. SIDE EFFECT: UPDATE `internal_notes_json`.
     */
    public function addNote(InboxConversation $conversation, string $content, ?User $user = null): InboxConversation
    {
        $cleanContent = trim($content);
        if ($cleanContent === '') {
            throw new InvalidArgumentException('Nội dung ghi chú không được để trống.');
        }

        $notes = $this->normalize($conversation);
        array_unshift($notes, [
            'id'         => 'note_' . Str::lower(Str::random(10)),
            'content'    => Str::limit($cleanContent, 2000, ''),
            'user_id'    => $user?->id,
            'user_name'  => trim((string) ($user?->name ?? 'Nhân viên')) ?: 'Nhân viên',
            'created_at' => now()->toIso8601String(),
        ]);

        // Giữ tối đa 100 ghi chú gần nhất trên mỗi hội thoại
        $notes = array_slice($notes, 0, 100);

        $conversation->forceFill(['internal_notes_json' => $notes])->save();

        return $conversation;
    }

    /**
     * CHỨC NĂNG: Xóa một ghi chú nội bộ theo ID.
     * INPUT: InboxConversation $conversation, string $noteId.
     * OUTPUT: InboxConversation. SIDE EFFECT: UPDATE `internal_notes_json`.
     */
    public function deleteNote(InboxConversation $conversation, string $noteId): InboxConversation
    {
        $notes = array_values(array_filter(
            $this->normalize($conversation),
            static fn (array $note): bool => (string) $note['id'] !== $noteId,
        ));

        $conversation->forceFill(['internal_notes_json' => $notes])->save();

        return $conversation;
    }
}
