<?php

namespace Modules\TaskCenter\Adapters;

use DateTimeInterface;
use Illuminate\Support\Str;
use Modules\TaskCenter\Contracts\TaskRunAdapterContract;
use Modules\TaskCenter\Models\SystemTaskRun;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Lớp nền cung cấp giá trị mặc định chuẩn cho mọi
 * TaskRunAdapter của các module nghiệp vụ.
 * =====================================================================
 *
 * Module con chỉ cần kế thừa lớp này, khai báo bắt buộc `module()`,
 * `taskType()`, `label()`, và tùy chọn ghi đè `icon()`, `category()`,
 * `formatTitle()`, `detailRoute()`, `steps()` theo nghiệp vụ riêng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - icon()                 : mặc định 'tabler-player-play'.
 * - category()             : mặc định CATEGORY_NORMAL ('normal').
 * - cancellable()          : mặc định true.
 * - visibleInPanel()       : mặc định true.
 * - detailRoute()          : mặc định null.
 * - hasImageColumn()       : mặc định false (dialog 2 cột chuẩn).
 * - formatTitle()          : ghép "{label} — {subject|name|title}" cắt gọn.
 * - steps()                : ưu tiên meta_json['steps'], fallback 4 bước chuẩn.
 * - imagePreview()         : mặc định null (không hiển thị cột ảnh).
 * - formatStepTime()       : helper định dạng giờ Việt Nam cho từng bước.
 * - resolveExecuteStatus() : helper suy trạng thái bước thực thi từ SystemTaskRun.
 * - resolveFinalizeStep()  : helper suy trạng thái & mô tả bước kết thúc.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : ngữ cảnh tạo tiến trình hoặc bản ghi SystemTaskRun.
 * - OUTPUT: cấu hình adapter đầy đủ theo TaskRunAdapterContract.
 * =====================================================================
 */
abstract class BaseTaskRunAdapter implements TaskRunAdapterContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Icon Tabler mặc định khi module không ghi đè.
     * =====================================================================
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function icon(): string
    {
        return 'tabler-player-play';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nhóm phân loại mặc định ('normal').
     * =====================================================================
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function category(): string
    {
        return self::CATEGORY_NORMAL;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Mặc định cho phép hủy khi tiến trình đang queued/running.
     * =====================================================================
     * INPUT: không. OUTPUT: bool. SIDE EFFECT: không.
     */
    public function cancellable(): bool
    {
        return true;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Mặc định hiển thị trên panel tiến trình nổi trong ngày.
     * =====================================================================
     * INPUT: không. OUTPUT: bool. SIDE EFFECT: không.
     */
    public function visibleInPanel(): bool
    {
        return true;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Route màn hình gốc mặc định (null nếu module không có trang riêng).
     * =====================================================================
     * INPUT: ?SystemTaskRun $task. OUTPUT: string|array|null. SIDE EFFECT: không.
     */
    public function detailRoute(?SystemTaskRun $task = null): string|array|null
    {
        return null;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Mặc định không bật cột ảnh bên trái trên dialog chi tiết.
     * =====================================================================
     * INPUT: không. OUTPUT: bool. SIDE EFFECT: không.
     */
    public function hasImageColumn(): bool
    {
        return false;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Mặc định không có dữ liệu ảnh xem trước (override khi cần).
     * =====================================================================
     * INPUT: SystemTaskRun $task. OUTPUT: array<string, mixed>|null. SIDE EFFECT: không.
     */
    public function imagePreview(SystemTaskRun $task): ?array
    {
        return null;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo tiêu đề chuẩn từ label() và hậu tố truyền trong $context.
     * =====================================================================
     * INPUT: array $context (đọc 'subject', 'name', hoặc 'title' nếu có).
     * OUTPUT: string đã giới hạn tối đa 200 ký tự.
     * SIDE EFFECT: không.
     */
    public function formatTitle(array $context = []): string
    {
        $suffix = trim((string) ($context['subject'] ?? $context['name'] ?? $context['title'] ?? ''));

        if ($suffix === '') {
            return $this->label();
        }

        return Str::limit($this->label() . ' — ' . $suffix, 200, '');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Sinh cây bước xử lý mặc định cho Timeline Tree từ SystemTaskRun.
     * =====================================================================
     * INPUT: SystemTaskRun $task.
     * OUTPUT: array danh sách bước [{id, title, subtitle, status, time, icon, children}].
     * SIDE EFFECT: không.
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

        return [
            [
                'id' => 'queued',
                'title' => 'Khởi tạo & đưa vào hàng chờ',
                'subtitle' => sprintf('Module %s tiếp nhận tác vụ.', $this->label()),
                'status' => 'done',
                'time' => $this->formatStepTime($task->created_at),
                'icon' => 'tabler-inbox',
                'children' => [
                    [
                        'id' => 'queued-module',
                        'title' => 'Module',
                        'value' => $task->module,
                        'status' => 'done',
                        'time' => $this->formatStepTime($task->created_at),
                    ],
                    [
                        'id' => 'queued-type',
                        'title' => 'Loại tác vụ',
                        'value' => $this->label(),
                        'status' => 'done',
                        'time' => '',
                    ],
                ],
            ],
            [
                'id' => 'dispatch',
                'title' => 'Điều phối worker xử lý',
                'subtitle' => $isQueued ? 'Đang chờ worker rảnh nhận việc.' : 'Worker đã tiếp nhận tác vụ.',
                'status' => $isQueued ? 'processing' : 'done',
                'time' => $this->formatStepTime($task->started_at ?? $task->created_at),
                'icon' => 'tabler-route',
                'children' => [
                    [
                        'id' => 'dispatch-category',
                        'title' => 'Nhóm tiến trình',
                        'value' => $this->category() === self::CATEGORY_AI ? 'Tiến trình AI' : 'Tiến trình thường',
                        'status' => $isQueued ? 'processing' : 'done',
                        'time' => '',
                    ],
                ],
            ],
            [
                'id' => 'execute',
                'title' => 'Thực thi tác vụ nền',
                'subtitle' => (string) ($meta['last_message'] ?? ($isQueued ? 'Chờ bắt đầu thực thi.' : "Tiến độ đạt {$task->progress}%.")),
                'status' => $this->resolveExecuteStatus($task),
                'time' => $isRunning ? '' : $this->formatStepTime($task->started_at),
                'icon' => $this->icon(),
                'children' => [
                    [
                        'id' => 'execute-progress',
                        'title' => 'Tiến độ',
                        'value' => "{$task->progress}%",
                        'status' => $this->resolveExecuteStatus($task),
                        'time' => $this->formatStepTime($task->started_at),
                    ],
                ],
            ],
            [
                'id' => 'finalize',
                'title' => 'Hoàn tất & lưu kết quả',
                'subtitle' => $finishSubtitle,
                'status' => $finishStatus,
                'time' => $this->formatStepTime($task->completed_at),
                'icon' => 'tabler-package',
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

    /**
     * =====================================================================
     * CHỨC NĂNG: Định dạng mốc thời gian theo múi giờ cấu hình của TaskCenter.
     * =====================================================================
     * INPUT: ?DateTimeInterface $dt. OUTPUT: string ('H:i:s d/m' hoặc '—').
     * SIDE EFFECT: không.
     */
    protected function formatStepTime(?DateTimeInterface $dt): string
    {
        if ($dt === null) {
            return '—';
        }

        $tz = (string) config('taskcenter.timezone', 'Asia/Ho_Chi_Minh');

        return \Illuminate\Support\Carbon::instance($dt)->timezone($tz)->format('H:i:s d/m');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Suy trạng thái chuẩn cho bước thực thi chính từ trạng thái task.
     * =====================================================================
     * INPUT: SystemTaskRun $task. OUTPUT: string ('pending'|'processing'|'done'|'error'|'cancelled').
     * SIDE EFFECT: không.
     */
    protected function resolveExecuteStatus(SystemTaskRun $task): string
    {
        return match ($task->status) {
            SystemTaskRun::STATUS_QUEUED => 'pending',
            SystemTaskRun::STATUS_RUNNING => 'processing',
            SystemTaskRun::STATUS_FAILED => 'error',
            SystemTaskRun::STATUS_CANCELLED => 'cancelled',
            default => 'done',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Suy cặp [status, subtitle] cho bước kết thúc cuối cùng.
     * =====================================================================
     * INPUT: SystemTaskRun $task. OUTPUT: array{0: string, 1: string}.
     * SIDE EFFECT: không.
     */
    protected function resolveFinalizeStep(SystemTaskRun $task): array
    {
        return match ($task->status) {
            SystemTaskRun::STATUS_COMPLETED => ['done', 'Tác vụ đã hoàn tất 100%.'],
            SystemTaskRun::STATUS_PARTIAL => ['warning', $task->error_message ?: 'Hoàn tất một phần dữ liệu.'],
            SystemTaskRun::STATUS_FAILED => ['error', $task->error_message ?: 'Tác vụ thất bại khi xử lý.'],
            SystemTaskRun::STATUS_CANCELLED => ['cancelled', 'Tác vụ đã bị hủy bởi người dùng.'],
            default => ['pending', 'Chờ các bước xử lý trước hoàn tất.'],
        };
    }
}
