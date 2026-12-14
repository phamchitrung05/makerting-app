<?php

namespace Modules\WritingStyle\Adapters;

use Illuminate\Support\Str;
use Modules\TaskCenter\Adapters\BaseTaskRunAdapter;
use Modules\TaskCenter\Models\SystemTaskRun;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Adapter định nghĩa tiến trình Phòng thử Văn phong
 * (`writingstyle:writing_profile.dna_lab`) đăng ký vào TaskCenter.
 * =====================================================================
 *
 * Tách riêng tiến trình viết thử theo DNA của WritingProfile để hiển thị
 * đúng nhãn "Phòng thử Văn phong", icon, tiêu đề "Thử văn phong: ..."
 * và 4 bước trên Timeline Tree.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : ngữ cảnh tạo tiến trình hoặc bản ghi SystemTaskRun.
 * - OUTPUT: metadata và cấu trúc Timeline Tree cho TaskCenter.
 * =====================================================================
 */
class WritingProfileLabTaskCenterAdapter extends BaseTaskRunAdapter
{
    public const MODULE = 'writingstyle';
    public const TASK_TYPE = 'writing_profile.dna_lab';

    /**
     * CHỨC NĂNG: Mã module sở hữu tiến trình.
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function module(): string
    {
        return self::MODULE;
    }

    /**
     * CHỨC NĂNG: Mã loại tác vụ Phòng thử Văn phong.
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function taskType(): string
    {
        return self::TASK_TYPE;
    }

    /**
     * CHỨC NĂNG: Nhãn tiếng Việt hiển thị.
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function label(): string
    {
        return 'Phòng thử Văn phong';
    }

    /**
     * CHỨC NĂNG: Icon Tabler đại diện cho Phòng thử Văn phong.
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function icon(): string
    {
        return 'tabler-feather';
    }

    /**
     * CHỨC NĂNG: Phân loại thuộc nhóm Tiến trình AI.
     * INPUT: không. OUTPUT: string ('ai'). SIDE EFFECT: không.
     */
    public function category(): string
    {
        return self::CATEGORY_AI;
    }

    /**
     * CHỨC NĂNG: Định dạng tiêu đề chuẩn 'Thử văn phong: {name}'.
     * INPUT: array<string, mixed> $context. OUTPUT: string. SIDE EFFECT: không.
     */
    public function formatTitle(array $context = []): string
    {
        $name = trim((string) ($context['name'] ?? $context['profile_name'] ?? $context['topic'] ?? $context['title'] ?? ''));

        if ($name === '') {
            return $this->label();
        }

        return 'Thử văn phong: ' . Str::limit($name, 90, '');
    }

    /**
     * CHỨC NĂNG: Trả route màn hình danh sách Writing Profiles.
     * INPUT: ?SystemTaskRun $task. OUTPUT: string. SIDE EFFECT: không.
     */
    public function detailRoute(?SystemTaskRun $task = null): string|array|null
    {
        return 'admin-writing-style-writing-profiles-list';
    }

    /**
     * CHỨC NĂNG: Xây dựng 4 bước quy trình viết thử bài từ DNA Văn phong.
     * INPUT: SystemTaskRun $task. OUTPUT: array<int, array<string, mixed>>. SIDE EFFECT: không.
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

        $topic = (string) ($meta['topic'] ?? '');
        $platform = (string) ($meta['platform'] ?? 'Mặc định');

        return [
            [
                'id' => 'brief',
                'title' => 'Nạp Brief & dữ kiện đầu vào',
                'subtitle' => $topic !== '' ? Str::limit($topic, 90) : 'Đã tiếp nhận chủ đề và bối cảnh viết thử.',
                'status' => 'done',
                'time' => $this->formatStepTime($task->created_at),
                'icon' => 'tabler-notes',
                'children' => [
                    [
                        'id' => 'brief-platform',
                        'title' => 'Kênh / Định dạng',
                        'value' => $platform,
                        'status' => 'done',
                        'time' => '',
                    ],
                ],
            ],
            [
                'id' => 'load-dna',
                'title' => 'Đọc DNA 7 trục & đoạn neo giọng',
                'subtitle' => $isQueued ? 'Đang chờ Agent gọi tool studio.query_data (writing_style).' : 'Đã nạp prompt biên dịch và lọc bỏ dữ kiện riêng bài mẫu.',
                'status' => $isQueued ? 'processing' : 'done',
                'time' => $this->formatStepTime($task->started_at ?? $task->created_at),
                'icon' => 'tabler-dna',
                'children' => [],
            ],
            [
                'id' => 'execute',
                'title' => 'Agent viết bài bám sát giọng văn',
                'subtitle' => (string) ($meta['last_message'] ?? ($isQueued ? 'Chờ Agent thực thi viết thử.' : "Tiến độ đạt {$task->progress}%.")),
                'status' => $this->resolveExecuteStatus($task),
                'time' => $isRunning ? '' : $this->formatStepTime($task->started_at),
                'icon' => 'tabler-feather',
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
                'title' => 'Hoàn tất & trả bản viết thử nghiệm',
                'subtitle' => $finishSubtitle,
                'status' => $finishStatus,
                'time' => $this->formatStepTime($task->completed_at),
                'icon' => 'tabler-file-check',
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
