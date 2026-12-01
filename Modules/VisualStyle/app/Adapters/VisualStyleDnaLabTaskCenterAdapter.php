<?php

namespace Modules\VisualStyle\Adapters;

use Illuminate\Support\Str;
use Modules\TaskCenter\Adapters\BaseTaskRunAdapter;
use Modules\TaskCenter\Models\SystemTaskRun;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Adapter định nghĩa tiến trình Phòng thử DNA ảnh
 * (`visualstyle:visual_style.dna_lab`) đăng ký vào TaskCenter.
 * =====================================================================
 *
 * Tách riêng tiến trình thử nghiệm sinh ảnh theo DNA của VisualStyle để
 * hiển thị đúng nhãn "Phòng thử DNA ảnh", icon, mẫu tiêu đề "Thử DNA: ..."
 * và 4 bước sinh ảnh thực tế trên Timeline Tree.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - module()      : 'visualstyle'.
 * - taskType()    : 'visual_style.dna_lab'.
 * - label()       : 'Phòng thử DNA ảnh'.
 * - icon()        : 'tabler-wand'.
 * - category()    : CATEGORY_AI ('ai').
 * - formatTitle() : 'Thử DNA: {name}'.
 * - detailRoute() : route danh sách Visual Styles.
 * - steps()       : 4 bước biên dịch prompt & sinh ảnh từ hồ sơ DNA.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : ngữ cảnh tạo tiến trình hoặc bản ghi SystemTaskRun.
 * - OUTPUT: metadata và cấu trúc Timeline Tree cho TaskCenter.
 * =====================================================================
 */
class VisualStyleDnaLabTaskCenterAdapter extends BaseTaskRunAdapter
{
    public const MODULE = 'visualstyle';
    public const TASK_TYPE = 'visual_style.dna_lab';

    /**
     * =====================================================================
     * CHỨC NĂNG: Mã module sở hữu tiến trình.
     * =====================================================================
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function module(): string
    {
        return self::MODULE;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Mã loại tác vụ Phòng thử DNA.
     * =====================================================================
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function taskType(): string
    {
        return self::TASK_TYPE;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nhãn hiển thị tiếng Việt.
     * =====================================================================
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function label(): string
    {
        return 'Phòng thử DNA ảnh';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Icon Tabler đại diện cho Phòng thử DNA.
     * =====================================================================
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function icon(): string
    {
        return 'tabler-wand';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Phân loại thuộc nhóm Tiến trình AI.
     * =====================================================================
     * INPUT: không. OUTPUT: string ('ai'). SIDE EFFECT: không.
     */
    public function category(): string
    {
        return self::CATEGORY_AI;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Định dạng tiêu đề chuẩn 'Thử DNA: {name}'.
     * =====================================================================
     * INPUT: array $context (đọc 'name' | 'visual_style_name' | 'subject' | 'title').
     * OUTPUT: string. SIDE EFFECT: không.
     */
    public function formatTitle(array $context = []): string
    {
        $name = trim((string) ($context['name'] ?? $context['visual_style_name'] ?? $context['subject'] ?? $context['title'] ?? ''));

        if ($name === '') {
            return $this->label();
        }

        return 'Thử DNA: ' . Str::limit($name, 80, '');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả route màn hình danh sách Visual Styles.
     * =====================================================================
     * INPUT: ?SystemTaskRun $task. OUTPUT: string. SIDE EFFECT: không.
     */
    public function detailRoute(?SystemTaskRun $task = null): string|array|null
    {
        return 'admin-visual-style-visual-styles-list';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xây dựng 4 bước quy trình sinh ảnh thử nghiệm từ hồ sơ DNA.
     * =====================================================================
     * INPUT: SystemTaskRun $task. OUTPUT: array. SIDE EFFECT: không.
     */
    public function steps(SystemTaskRun $task): array
    {
        $meta = is_array($task->meta_json) ? $task->meta_json : [];
        if (! empty($meta['steps']) && is_array($meta['steps'])) {
            return array_values($meta['steps']);
        }

        $isQueued = $task->status === SystemTaskRun::STATUS_QUEUED;
        $isRunning = $task->status === SystemTaskRun::STATUS_RUNNING;
        [$finishStatus, $finishSubtitle] = $this->resolveFinalizeStep($task);

        $aspectRatio = (string) ($meta['aspect_ratio'] ?? '—');
        $subject = (string) ($meta['subject'] ?? '');
        $imageModel = (string) ($meta['preferred_image_model_label'] ?? $meta['preferred_image_model'] ?? 'Mặc định');

        return [
            [
                'id' => 'brief',
                'title' => 'Nạp hồ sơ DNA & chủ thể thử nghiệm',
                'subtitle' => $subject !== '' ? Str::limit($subject, 90) : 'Đã đọc thông số phong cách và tỷ lệ khung hình.',
                'status' => 'done',
                'time' => $this->formatStepTime($task->created_at),
                'icon' => 'tabler-dna-2',
                'children' => [
                    [
                        'id' => 'brief-ratio',
                        'title' => 'Tỷ lệ ảnh',
                        'value' => $aspectRatio,
                        'status' => 'done',
                        'time' => '',
                    ],
                    [
                        'id' => 'brief-model',
                        'title' => 'Mô hình ảnh',
                        'value' => $imageModel,
                        'status' => 'done',
                        'time' => '',
                    ],
                ],
            ],
            [
                'id' => 'compile',
                'title' => 'Art Director Agent biên dịch Prompt',
                'subtitle' => $isQueued ? 'Đang chờ Agent kết hợp DNA với chủ thể.' : 'Ghép ngữ cảnh 5 phân vùng DNA thành prompt nhiếp ảnh.',
                'status' => $isQueued ? 'processing' : 'done',
                'time' => $this->formatStepTime($task->started_at ?? $task->created_at),
                'icon' => 'tabler-sparkles',
                'children' => [],
            ],
            [
                'id' => 'execute',
                'title' => 'Gọi mô hình sinh ảnh & lưu thư mục dna-lab',
                'subtitle' => (string) ($meta['last_message'] ?? ($isQueued ? 'Chờ gọi tool media.generate_image.' : "Tiến độ đạt {$task->progress}%.")),
                'status' => $this->resolveExecuteStatus($task),
                'time' => $isRunning ? '' : $this->formatStepTime($task->started_at),
                'icon' => 'tabler-wand',
                'children' => [
                    [
                        'id' => 'lab-progress',
                        'title' => 'Tiến độ',
                        'value' => "{$task->progress}%",
                        'status' => $this->resolveExecuteStatus($task),
                        'time' => '',
                    ],
                ],
            ],
            [
                'id' => 'finalize',
                'title' => 'Hoàn tất & trả kết quả Phòng thử DNA',
                'subtitle' => $finishSubtitle,
                'status' => $finishStatus,
                'time' => $this->formatStepTime($task->completed_at),
                'icon' => 'tabler-photo-check',
                'children' => [
                    [
                        'id' => 'lab-result',
                        'title' => 'Kết quả',
                        'value' => $finishSubtitle,
                        'status' => $finishStatus,
                        'time' => $this->formatStepTime($task->completed_at),
                    ],
                ],
            ],
        ];
    }
}
