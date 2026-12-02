<?php

namespace Modules\WritingStyle\Adapters;

use Illuminate\Support\Str;
use Modules\TaskCenter\Adapters\BaseTaskRunAdapter;
use Modules\TaskCenter\Models\SystemTaskRun;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Adapter định nghĩa tiến trình giải mã DNA văn phong
 * (`writingstyle:writing_profile.analyze`) đăng ký vào TaskCenter.
 * =====================================================================
 *
 * Quy định nhãn, icon, phân nhóm AI, công thức đặt tiêu đề chuẩn
 * "Giải mã DNA văn phong — {tên}", route về danh sách Writing Profile
 * và 4 bước chuyên biệt trên Timeline Tree.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : ngữ cảnh tạo tiến trình hoặc bản ghi SystemTaskRun.
 * - OUTPUT: metadata và cấu trúc Timeline Tree cho TaskCenter.
 * =====================================================================
 */
class WritingProfileAnalyzeTaskCenterAdapter extends BaseTaskRunAdapter
{
    public const MODULE = 'writingstyle';
    public const TASK_TYPE = 'writing_profile.analyze';

    /**
     * CHỨC NĂNG: Mã module sở hữu tiến trình.
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function module(): string
    {
        return self::MODULE;
    }

    /**
     * CHỨC NĂNG: Mã loại tác vụ giải mã DNA văn phong.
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
        return 'Giải mã DNA văn phong';
    }

    /**
     * CHỨC NĂNG: Icon Tabler đại diện.
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function icon(): string
    {
        return 'tabler-dna';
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
     * CHỨC NĂNG: Định dạng tiêu đề chuẩn 'Giải mã DNA văn phong — {name}'.
     * INPUT: array<string, mixed> $context. OUTPUT: string. SIDE EFFECT: không.
     */
    public function formatTitle(array $context = []): string
    {
        $suffix = trim((string) ($context['name'] ?? $context['profile_name'] ?? $context['title'] ?? ''));

        if ($suffix === '') {
            return $this->label();
        }

        return 'Giải mã DNA văn phong — ' . Str::limit($suffix, 110, '');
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
     * CHỨC NĂNG: Xây dựng 4 bước quy trình giải mã 7 DNA văn phong.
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
        $progress = (int) $task->progress;
        [$finishStatus, $finishSubtitle] = $this->resolveFinalizeStep($task);

        $sampleCount = (int) ($meta['sample_count'] ?? 0);
        $totalWords = (int) ($meta['total_words'] ?? 0);
        $normalizeDone = $task->status === SystemTaskRun::STATUS_COMPLETED;
        $normalizeStatus = $normalizeDone
            ? 'done'
            : ($isRunning && $progress >= 70 ? 'processing' : 'pending');

        return [
            [
                'id' => 'ingest',
                'title' => 'Chuẩn hóa mẫu & đo chỉ số ngôn ngữ',
                'subtitle' => $sampleCount > 0
                    ? "Đã nạp {$sampleCount} mẫu ({$totalWords} từ) và tính chỉ số định lượng."
                    : 'Làm sạch bài mẫu và tính độ dài câu, đoạn, tần suất từ.',
                'status' => 'done',
                'time' => $this->formatStepTime($task->created_at),
                'icon' => 'tabler-file-analytics',
                'children' => [
                    [
                        'id' => 'ingest-samples',
                        'title' => 'Bài mẫu đã nạp',
                        'value' => $sampleCount > 0 ? "{$sampleCount} mẫu · {$totalWords} từ" : 'Đang kiểm đếm',
                        'status' => 'done',
                        'time' => $this->formatStepTime($task->created_at),
                    ],
                ],
            ],
            [
                'id' => 'execute',
                'title' => 'AI giải mã 7 trục DNA & bằng chứng',
                'subtitle' => (string) ($meta['last_message'] ?? ($isQueued ? 'Đang chờ Agent giải mã văn phong.' : 'Trích xuất Vai vế, Giọng điệu, Nhịp điệu, Từ vựng, Lập luận, Cấu trúc & Ranh giới.')),
                'status' => $isQueued ? 'pending' : ($isRunning && $progress < 70 ? 'processing' : ($task->status === SystemTaskRun::STATUS_FAILED ? 'error' : 'done')),
                'time' => $this->formatStepTime($task->started_at),
                'icon' => 'tabler-sparkles',
                'children' => [
                    [
                        'id' => 'analyze-progress',
                        'title' => 'Tiến độ giải mã',
                        'value' => "{$progress}%",
                        'status' => $this->resolveExecuteStatus($task),
                        'time' => '',
                    ],
                ],
            ],
            [
                'id' => 'normalize',
                'title' => 'Kiểm chứng trích dẫn & chuẩn hóa Blueprint',
                'subtitle' => 'Đối chiếu bằng chứng nguyên văn, tách dữ kiện riêng và biên dịch System Prompt.',
                'status' => $normalizeStatus,
                'time' => $normalizeDone ? $this->formatStepTime($task->completed_at) : '—',
                'icon' => 'tabler-shield-check',
                'children' => [
                    [
                        'id' => 'normalize-blueprint',
                        'title' => 'Cấu trúc DNA',
                        'value' => '7 trục chuẩn hóa theo dna_blueprint',
                        'status' => $normalizeStatus,
                        'time' => '',
                    ],
                ],
            ],
            [
                'id' => 'finalize',
                'title' => 'Hoàn tất & trả hồ sơ DNA',
                'subtitle' => $finishSubtitle,
                'status' => $finishStatus,
                'time' => $this->formatStepTime($task->completed_at),
                'icon' => 'tabler-check',
                'children' => [
                    [
                        'id' => 'finalize-summary',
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
