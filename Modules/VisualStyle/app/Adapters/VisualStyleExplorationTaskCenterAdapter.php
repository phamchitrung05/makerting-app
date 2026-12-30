<?php

namespace Modules\VisualStyle\Adapters;

use Illuminate\Support\Str;
use Modules\TaskCenter\Adapters\BaseTaskRunAdapter;
use Modules\TaskCenter\Models\SystemTaskRun;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Adapter định nghĩa tiến trình tạo ảnh cho bộ nhiều
 * phương án phối DNA (`visualstyle:visual_style.exploration`) trong
 * TaskCenter.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - module()      : 'visualstyle'.
 * - taskType()    : 'visual_style.exploration'.
 * - label()       : 'Tạo ảnh nhiều phương án'.
 * - icon()        : 'tabler-versions'.
 * - category()    : CATEGORY_AI ('ai').
 * - cancellable() : true (cho phép hủy giữa chừng).
 * - detailRoute() : 'admin-visual-style-playground'.
 * - formatTitle() : chuẩn hóa tiêu đề hiển thị kèm ngữ cảnh bộ phương án.
 * - steps()       : 3 bước (chuẩn bị công thức, tạo ảnh x/n, hoàn tất).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : ngữ cảnh tạo tiến trình hoặc bản ghi SystemTaskRun.
 * - OUTPUT: metadata hiển thị và Timeline Tree 3 bước cho TaskCenter.
 * =====================================================================
 */
class VisualStyleExplorationTaskCenterAdapter extends BaseTaskRunAdapter
{
    public const MODULE = 'visualstyle';
    public const TASK_TYPE = 'visual_style.exploration';

    /**
     * CHỨC NĂNG: Mã module sở hữu tiến trình.
     * INPUT : không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function module(): string
    {
        return self::MODULE;
    }

    /**
     * CHỨC NĂNG: Mã loại tác vụ tạo ảnh nhiều phương án.
     * INPUT : không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function taskType(): string
    {
        return self::TASK_TYPE;
    }

    /**
     * CHỨC NĂNG: Nhãn tiếng Việt hiển thị trên bảng tiến trình.
     * INPUT : không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function label(): string
    {
        return 'Tạo ảnh nhiều phương án';
    }

    /**
     * CHỨC NĂNG: Icon Tabler đại diện cho bộ nhiều phương án.
     * INPUT : không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function icon(): string
    {
        return 'tabler-versions';
    }

    /**
     * CHỨC NĂNG: Phân loại thuộc nhóm Tiến trình AI.
     * INPUT : không. OUTPUT: string ('ai'). SIDE EFFECT: không.
     */
    public function category(): string
    {
        return self::CATEGORY_AI;
    }

    /**
     * CHỨC NĂNG: Cho phép người dùng hủy tiến trình khi đang chờ hoặc đang chạy.
     * INPUT : không. OUTPUT: bool (true). SIDE EFFECT: không.
     */
    public function cancellable(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Route màn hình Playground để mở lại bộ phương án.
     * INPUT : ?SystemTaskRun $task. OUTPUT: string|array|null. SIDE EFFECT: không.
     */
    public function detailRoute(?SystemTaskRun $task = null): string|array|null
    {
        return 'admin-visual-style-playground';
    }

    /**
     * CHỨC NĂNG: Định dạng tiêu đề chuẩn kèm mã case hoặc tên ngữ cảnh.
     * INPUT : array<string, mixed> $context. OUTPUT: string. SIDE EFFECT: không.
     */
    public function formatTitle(array $context = []): string
    {
        $suffix = trim((string) ($context['subject'] ?? $context['name'] ?? $context['title'] ?? $context['case_id'] ?? ''));

        if ($suffix === '') {
            return $this->label();
        }

        return Str::limit($this->label() . ' — ' . $suffix, 200, '');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xây dựng Timeline Tree 3 bước cho tiến trình tạo ảnh nhiều
     * phương án (chuẩn bị công thức, tạo ảnh x/n, hoàn tất).
     * =====================================================================
     * INPUT : SystemTaskRun $task.
     * OUTPUT: array<int, array<string, mixed>>.
     * SIDE EFFECT: không.
     * =====================================================================
     */
    public function steps(SystemTaskRun $task): array
    {
        $meta = is_array($task->meta_json) ? $task->meta_json : [];
        if (! empty($meta['steps']) && is_array($meta['steps'])) {
            return array_values($meta['steps']);
        }

        $isRunning = $task->status === SystemTaskRun::STATUS_RUNNING;
        $progress = (int) $task->progress;
        $total = max(0, (int) ($meta['total'] ?? 0));
        $done = max(0, (int) ($meta['completed'] ?? $meta['done'] ?? 0));
        [$finishStatus, $finishSubtitle] = $this->resolveFinalizeStep($task);

        $generateTitle = $total > 0
            ? "Tạo ảnh ({$done}/{$total})"
            : 'Tạo ảnh các phương án';

        $generateSubtitle = (string) (
            $meta['last_message']
            ?? ($total > 0 ? "Đã xử lý {$done}/{$total} ảnh" : "Tiến độ đạt {$progress}%.")
        );

        return [
            [
                'id'       => 'prepare',
                'title'    => 'Chuẩn bị công thức',
                'subtitle' => $total > 0
                    ? "Đã khóa công thức và prompt cho {$total} phương án."
                    : 'Đã kiểm tra công thức và prompt biên dịch.',
                'status'   => 'done',
                'time'     => $this->formatStepTime($task->created_at),
                'icon'     => 'tabler-list-check',
                'children' => [],
            ],
            [
                'id'       => 'generate',
                'title'    => $generateTitle,
                'subtitle' => $generateSubtitle,
                'status'   => $this->resolveExecuteStatus($task),
                'time'     => $isRunning ? '' : $this->formatStepTime($task->started_at),
                'icon'     => $this->icon(),
                'children' => [
                    [
                        'id'     => 'generate-progress',
                        'title'  => 'Tiến độ tạo ảnh',
                        'value'  => $total > 0 ? "{$done}/{$total} ({$progress}%)" : "{$progress}%",
                        'status' => $this->resolveExecuteStatus($task),
                        'time'   => '',
                    ],
                ],
            ],
            [
                'id'       => 'finalize',
                'title'    => 'Hoàn tất',
                'subtitle' => $finishSubtitle,
                'status'   => $finishStatus,
                'time'     => $this->formatStepTime($task->completed_at),
                'icon'     => 'tabler-circle-check',
                'children' => [],
            ],
        ];
    }
}
