<?php

namespace Modules\VisualStyle\Adapters;

use Illuminate\Support\Str;
use Modules\TaskCenter\Adapters\BaseTaskRunAdapter;
use Modules\TaskCenter\Models\SystemTaskRun;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Adapter định nghĩa tiến trình đồng bộ Pin từ Board
 * Pinterest cá nhân vào Kho Chất liệu (`visualstyle:visual_style.pinterest_sync`).
 * =====================================================================
 *
 * Thuộc nhóm `CATEGORY_NORMAL` vì chỉ tải Pin mới + chạy Python đo bảng
 * màu CIE Lab & `pHash` (chi phí 0 token LLM).
 */
class VisualStylePinterestSyncTaskCenterAdapter extends BaseTaskRunAdapter
{
    public const MODULE    = 'visualstyle';
    public const TASK_TYPE = 'visual_style.pinterest_sync';

    /** CHỨC NĂNG: Trả mã module sở hữu. */
    public function module(): string
    {
        return self::MODULE;
    }

    /** CHỨC NĂNG: Trả mã loại tác vụ trong TaskCenter. */
    public function taskType(): string
    {
        return self::TASK_TYPE;
    }

    /** CHỨC NĂNG: Trả nhãn tiếng Việt để hiển thị. */
    public function label(): string
    {
        return 'Đồng bộ Pin Pinterest';
    }

    /** CHỨC NĂNG: Trả icon hiển thị. */
    public function icon(): string
    {
        return 'tabler-brand-pinterest';
    }

    /** CHỨC NĂNG: Trả nhóm tác vụ trong TaskCenter. */
    public function category(): string
    {
        return self::CATEGORY_NORMAL;
    }

    /** CHỨC NĂNG: Trả đường dẫn mở màn hình liên quan tới tác vụ. */
    public function detailRoute(?SystemTaskRun $task = null): string|array|null
    {
        return 'admin-visual-style-ingredients';
    }

    /** CHỨC NĂNG: Dựng tiêu đề tác vụ từ ngữ cảnh. */
    public function formatTitle(array $context = []): string
    {
        $boardName = trim((string) ($context['board_name'] ?? $context['name'] ?? $context['title'] ?? ''));
        if ($boardName === '') {
            return $this->label();
        }

        return 'Đồng bộ Pin Pinterest — ' . Str::limit($boardName, 110, '');
    }

    /** CHỨC NĂNG: Suy ra các bước hiển thị từ tiến độ tác vụ. */
    public function steps(SystemTaskRun $task): array
    {
        $meta = is_array($task->meta_json) ? $task->meta_json : [];
        $progress = (int) $task->progress;
        $isQueued = $task->status === SystemTaskRun::STATUS_QUEUED;
        $isRunning = $task->status === SystemTaskRun::STATUS_RUNNING;
        $isFailed = $task->status === SystemTaskRun::STATUS_FAILED;
        [$finishStatus, $finishSubtitle] = $this->resolveFinalizeStep($task);

        $boardName = (string) ($meta['board_name'] ?? 'Board cá nhân');
        $mappedCat = (string) ($meta['mapped_category'] ?? 'decoration_motif');
        $importedCount = (int) ($meta['imported_count'] ?? 0);
        $skippedCount = (int) ($meta['skipped_duplicate_count'] ?? 0);

        return [
            [
                'id'       => 'connect',
                'title'    => 'Kết nối Pinterest API v5',
                'subtitle' => "Đọc danh sách Pin từ Board \"{$boardName}\".",
                'status'   => $isQueued ? 'pending' : 'done',
                'time'     => $this->formatStepTime($task->created_at),
                'icon'     => 'tabler-brand-pinterest',
                'children' => [],
            ],
            [
                'id'       => 'download',
                'title'    => 'Lọc Pin mới & tải về Media Library',
                'subtitle' => (string) ($meta['last_message'] ?? 'Tự động bỏ qua các Pin đã có external_source_id.'),
                'status'   => $isQueued ? 'pending' : ($isRunning && $progress < 80 ? 'processing' : ($isFailed ? 'error' : 'done')),
                'time'     => $this->formatStepTime($task->started_at),
                'icon'     => 'tabler-cloud-download',
                'children' => [
                    [
                        'id'     => 'sync-progress',
                        'title'  => 'Tiến độ đồng bộ',
                        'value'  => "{$progress}%",
                        'status' => $this->resolveExecuteStatus($task),
                        'time'   => '',
                    ],
                ],
            ],
            [
                'id'       => 'python_metrics',
                'title'    => 'Đo bảng màu CIE Lab & pHash (0đ AI)',
                'subtitle' => "Phân loại vào ngăn '{$mappedCat}' không tốn token LLM.",
                'status'   => (! $isQueued && ! $isRunning && $task->status === SystemTaskRun::STATUS_COMPLETED)
                    ? 'done'
                    : ($isRunning && $progress >= 60 ? 'processing' : 'pending'),
                'time'     => $this->formatStepTime($task->completed_at),
                'icon'     => 'tabler-palette',
                'children' => [],
            ],
            [
                'id'       => 'finalize',
                'title'    => 'Hoàn tất cập nhật Kho Chất liệu',
                'subtitle' => $task->status === SystemTaskRun::STATUS_COMPLETED
                    ? "Đã lưu mới {$importedCount} Pin · Bỏ qua {$skippedCount} Pin đã có."
                    : $finishSubtitle,
                'status'   => $finishStatus,
                'time'     => $this->formatStepTime($task->completed_at),
                'icon'     => 'tabler-circle-check',
                'children' => [],
            ],
        ];
    }
}
