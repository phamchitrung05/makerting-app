<?php

namespace Modules\OmniInbox\Services;

use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\OmniInbox\Models\InboxConversation;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service quản lý "Bộ sườn Công việc 3 chặng" & công việc
 * phát sinh cho từng cuộc hội thoại (`work_checklist_json`).
 * =====================================================================
 *
 * 3 chặng chuẩn cố định theo quy trình tư vấn bán hàng:
 * 1. `collect_customer_info` — Lấy thông tin khách hàng
 * 2. `consult_and_close`     — Tư vấn chốt đơn
 * 3. `after_sales_care`      — Tư vấn về sau
 *
 * Nguyên tắc đồng bộ:
 * - Nhân viên tick/bỏ tick tay -> gắn `manual_override = true`, `source = 'staff'`.
 * - AI đánh giá `stage_updates` -> CHỈ cập nhật những chặng có `manual_override = false`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - stageKeys() / stageDefinitions(): danh mục chuẩn 3 chặng bộ sườn.
 * - normalize(InboxConversation $conversation): chuẩn hóa JSON ra view-model đầy đủ.
 * - toggleStage(): nhân viên đánh dấu hoàn thành/chưa hoàn thành 1 chặng (khóa ghi đè AI).
 * - applyAiStageUpdates(): trộn kết quả đánh giá 3 chặng từ AI (tôn trọng `manual_override`).
 * - addExtraTask() / toggleExtraTask() / deleteExtraTask(): CRUD công việc phát sinh.
 * - formatForPrompt(): dựng đoạn mô tả trạng thái 3 chặng đưa vào prompt AI Agent.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboxConversation`, thao tác nhân viên hoặc mảng `stage_updates` từ AI.
 * - OUTPUT: Cấu trúc `work_checklist` chuẩn hóa và bản ghi hội thoại đã lưu DB.
 * =====================================================================
 */
class ConversationWorkChecklistService
{
    public const STAGE_COLLECT_INFO = 'collect_customer_info';
    public const STAGE_CONSULT_CLOSE = 'consult_and_close';
    public const STAGE_AFTER_SALES = 'after_sales_care';

    /**
     * CHỨC NĂNG: Trả về định nghĩa chuẩn của Bộ sườn Công việc 3 chặng.
     * INPUT: không. OUTPUT: list<array<string, mixed>>.
     *
     * @return list<array{key: string, order: int, title: string, short_label: string, description: string}>
     */
    public static function stageDefinitions(): array
    {
        return [
            [
                'key'         => self::STAGE_COLLECT_INFO,
                'order'       => 1,
                'title'       => 'Lấy thông tin khách hàng',
                'short_label' => '1. Lấy thông tin',
                'description' => 'Thu thập SĐT/địa chỉ liên hệ vào CRM và nắm rõ nhu cầu cơ bản (sản phẩm, kích thước, số lượng).',
            ],
            [
                'key'         => self::STAGE_CONSULT_CLOSE,
                'order'       => 2,
                'title'       => 'Tư vấn chốt đơn',
                'short_label' => '2. Chốt đơn',
                'description' => 'Báo giá, gửi mẫu thiết kế tham khảo, giải đáp thắc mắc và xác nhận khách chốt đơn.',
            ],
            [
                'key'         => self::STAGE_AFTER_SALES,
                'order'       => 3,
                'title'       => 'Tư vấn về sau',
                'short_label' => '3. Về sau',
                'description' => 'Cập nhật tiến độ in ấn/giao hàng, hỏi thăm hài lòng và chăm sóc đặt lại đơn tiếp theo.',
            ],
        ];
    }

    /**
     * CHỨC NĂNG: Trả về danh sách mã khóa (`stage_key`) hợp lệ của bộ sườn 3 chặng.
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public static function stageKeys(): array
    {
        return array_column(self::stageDefinitions(), 'key');
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa `work_checklist_json` của hội thoại thành cấu trúc đầy đủ cho API & UI.
     * INPUT: InboxConversation $conversation. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function normalize(InboxConversation $conversation): array
    {
        $raw = is_array($conversation->work_checklist_json) ? $conversation->work_checklist_json : [];
        $savedStages = is_array($raw['stages'] ?? null) ? $raw['stages'] : [];
        $savedExtraTasks = is_array($raw['extra_tasks'] ?? null) ? $raw['extra_tasks'] : [];

        $stages = [];
        $completedCount = 0;

        foreach (self::stageDefinitions() as $def) {
            $key = $def['key'];
            $entry = is_array($savedStages[$key] ?? null) ? $savedStages[$key] : [];
            $done = (bool) ($entry['done'] ?? false);
            if ($done) {
                $completedCount++;
            }

            $source = (string) ($entry['source'] ?? 'default');
            if (! in_array($source, ['default', 'ai', 'staff'], true)) {
                $source = 'default';
            }

            $stages[] = [
                'key'             => $key,
                'order'           => $def['order'],
                'title'           => $def['title'],
                'short_label'     => $def['short_label'],
                'description'     => $def['description'],
                'done'            => $done,
                'source'          => $source,
                'manual_override' => (bool) ($entry['manual_override'] ?? false),
                'note'            => isset($entry['note']) && is_string($entry['note']) && trim($entry['note']) !== ''
                    ? trim($entry['note'])
                    : null,
                'updated_at'      => isset($entry['updated_at']) && is_string($entry['updated_at'])
                    ? $entry['updated_at']
                    : null,
            ];
        }

        $extraTasks = [];
        foreach ($savedExtraTasks as $task) {
            if (! is_array($task)) {
                continue;
            }
            $title = trim((string) ($task['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $extraTasks[] = [
                'id'         => (string) ($task['id'] ?? Str::uuid()->toString()),
                'title'      => $title,
                'done'       => (bool) ($task['done'] ?? false),
                'created_at' => (string) ($task['created_at'] ?? now()->toIso8601String()),
                'updated_at' => isset($task['updated_at']) && is_string($task['updated_at']) ? $task['updated_at'] : null,
            ];
        }

        return [
            'stages'                 => $stages,
            'extra_tasks'            => $extraTasks,
            'completed_stages_count' => $completedCount,
            'total_stages_count'     => count($stages),
        ];
    }

    /**
     * CHỨC NĂNG: Nhân viên đánh dấu hoàn thành / bỏ hoàn thành một chặng bộ sườn (gắn `manual_override = true`).
     * INPUT: InboxConversation $conversation, string $stageKey, bool $done, ?string $note.
     * OUTPUT: InboxConversation. SIDE EFFECT: UPDATE `work_checklist_json`.
     */
    public function toggleStage(
        InboxConversation $conversation,
        string $stageKey,
        bool $done,
        ?string $note = null,
    ): InboxConversation {
        if (! in_array($stageKey, self::stageKeys(), true)) {
            throw new InvalidArgumentException("Stage key không hợp lệ: {$stageKey}");
        }

        $storage = $this->extractStorage($conversation);
        $existing = is_array($storage['stages'][$stageKey] ?? null) ? $storage['stages'][$stageKey] : [];

        $storage['stages'][$stageKey] = [
            'done'            => $done,
            'source'          => 'staff',
            'manual_override' => true,
            'note'            => $note !== null ? (trim($note) !== '' ? trim($note) : null) : ($existing['note'] ?? null),
            'updated_at'      => now()->toIso8601String(),
        ];

        $conversation->forceFill(['work_checklist_json' => $storage])->save();

        return $conversation;
    }

    /**
     * CHỨC NĂNG: Trộn kết quả đánh giá `stage_updates` từ AI vào bộ sườn,
     * tuyệt đối KHÔNG ghi đè các chặng đã có `manual_override = true` do nhân viên chọn tay.
     * INPUT: InboxConversation $conversation, array<string, mixed> $stageUpdates.
     * OUTPUT: array<string, mixed> mảng `work_checklist_json` sẵn sàng lưu vào DB.
     *
     * @param  array<string, mixed>  $stageUpdates
     * @return array<string, mixed>
     */
    public function mergeAiStageUpdates(InboxConversation $conversation, array $stageUpdates): array
    {
        $storage = $this->extractStorage($conversation);
        $nowIso = now()->toIso8601String();

        foreach (self::stageKeys() as $key) {
            if (! array_key_exists($key, $stageUpdates)) {
                continue;
            }

            $existing = is_array($storage['stages'][$key] ?? null) ? $storage['stages'][$key] : [];
            if (! empty($existing['manual_override'])) {
                continue;
            }

            $aiDone = (bool) $stageUpdates[$key];
            $prevDone = (bool) ($existing['done'] ?? false);
            $prevSource = (string) ($existing['source'] ?? 'default');

            if ($aiDone !== $prevDone || $prevSource === 'default') {
                $storage['stages'][$key] = [
                    'done'            => $aiDone,
                    'source'          => 'ai',
                    'manual_override' => false,
                    'note'            => $existing['note'] ?? null,
                    'updated_at'      => $nowIso,
                ];
            }
        }

        return $storage;
    }

    /**
     * CHỨC NĂNG: Thêm một công việc phát sinh vào hội thoại.
     * INPUT: InboxConversation $conversation, string $title. OUTPUT: InboxConversation.
     */
    public function addExtraTask(InboxConversation $conversation, string $title): InboxConversation
    {
        $cleanTitle = trim($title);
        if ($cleanTitle === '') {
            throw new InvalidArgumentException('Nội dung công việc không được để trống.');
        }

        $storage = $this->extractStorage($conversation);
        $nowIso = now()->toIso8601String();
        $storage['extra_tasks'][] = [
            'id'         => 'task_' . Str::lower(Str::random(10)),
            'title'      => Str::limit($cleanTitle, 240, ''),
            'done'       => false,
            'created_at' => $nowIso,
            'updated_at' => $nowIso,
        ];

        $conversation->forceFill(['work_checklist_json' => $storage])->save();

        return $conversation;
    }

    /**
     * CHỨC NĂNG: Đảo trạng thái hoàn thành một công việc phát sinh theo ID.
     * INPUT: InboxConversation $conversation, string $taskId. OUTPUT: InboxConversation.
     */
    public function toggleExtraTask(InboxConversation $conversation, string $taskId): InboxConversation
    {
        $storage = $this->extractStorage($conversation);
        $changed = false;

        foreach ($storage['extra_tasks'] as $idx => $task) {
            if ((string) ($task['id'] ?? '') === $taskId) {
                $storage['extra_tasks'][$idx]['done'] = ! (bool) ($task['done'] ?? false);
                $storage['extra_tasks'][$idx]['updated_at'] = now()->toIso8601String();
                $changed = true;
                break;
            }
        }

        if ($changed) {
            $conversation->forceFill(['work_checklist_json' => $storage])->save();
        }

        return $conversation;
    }

    /**
     * CHỨC NĂNG: Xóa một công việc phát sinh theo ID.
     * INPUT: InboxConversation $conversation, string $taskId. OUTPUT: InboxConversation.
     */
    public function deleteExtraTask(InboxConversation $conversation, string $taskId): InboxConversation
    {
        $storage = $this->extractStorage($conversation);
        $storage['extra_tasks'] = array_values(array_filter(
            $storage['extra_tasks'],
            static fn (array $task): bool => (string) ($task['id'] ?? '') !== $taskId,
        ));

        $conversation->forceFill(['work_checklist_json' => $storage])->save();

        return $conversation;
    }

    /**
     * CHỨC NĂNG: Dựng đoạn văn bản trạng thái Bộ sườn Công việc 3 chặng đưa vào prompt AI Agent.
     * INPUT: InboxConversation $conversation. OUTPUT: string.
     */
    public function formatForPrompt(InboxConversation $conversation): string
    {
        $normalized = $this->normalize($conversation);
        $lines = [
            "Tiến độ hiện tại: {$normalized['completed_stages_count']}/{$normalized['total_stages_count']} chặng hoàn thành.",
        ];

        foreach ($normalized['stages'] as $stage) {
            $status = $stage['done'] ? 'ĐÃ XONG' : 'CHƯA XONG';
            $lock = $stage['manual_override'] ? ' [Nhân viên đã chốt tay - giữ nguyên]' : '';
            $lines[] = "- Chặng {$stage['order']} (`{$stage['key']}` — {$stage['title']}): **{$status}**{$lock}. Tiêu chí: {$stage['description']}";
        }

        $pendingExtra = array_values(array_filter(
            $normalized['extra_tasks'],
            static fn (array $t): bool => empty($t['done']),
        ));
        if ($pendingExtra !== []) {
            $titles = array_map(static fn (array $t): string => $t['title'], array_slice($pendingExtra, 0, 5));
            $lines[] = '- Công việc phát sinh đang mở: ' . implode('; ', $titles);
        }

        return implode("\n", $lines);
    }

    /**
     * CHỨC NĂNG: Lấy mảng lưu trữ nội bộ `['stages' => [...], 'extra_tasks' => [...]]`.
     * INPUT: InboxConversation $conversation. OUTPUT: array{stages: array<string, mixed>, extra_tasks: list<array<string, mixed>>}.
     *
     * @return array{stages: array<string, mixed>, extra_tasks: list<array<string, mixed>>}
     */
    protected function extractStorage(InboxConversation $conversation): array
    {
        $raw = is_array($conversation->work_checklist_json) ? $conversation->work_checklist_json : [];

        return [
            'stages'      => is_array($raw['stages'] ?? null) ? $raw['stages'] : [],
            'extra_tasks' => is_array($raw['extra_tasks'] ?? null) ? array_values($raw['extra_tasks']) : [],
        ];
    }
}
