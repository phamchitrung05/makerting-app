<?php

namespace Modules\TaskCenter\Services;

use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\DTOs\CreateTaskRunDto;
use Modules\TaskCenter\DTOs\TaskProgressUpdateDto;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\TaskCenter\Registries\TaskRunAdapterRegistry;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Triển khai theo dõi tiến trình — tạo task, cập nhật
 * progress, đánh dấu trạng thái, hủy; dedupe theo dedupe_key.
 * =====================================================================
 *
 * Mọi module inject TaskTrackerContract -> service này. Khi tạo task mới,
 * service tự động tra cứu TaskRunAdapterRegistry để chuẩn hóa tiêu đề
 * (nếu DTO để trống) và tự gắn `task_category` từ Adapter vào `meta_json`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct() : nhận TaskRunAdapterRegistry (tùy chọn).
 * - create()      : firstOrCreate theo dedupe_key + đồng bộ metadata từ Adapter.
 * - progress()    : cập nhật progress + message + meta.
 * - start()       : running + started_at.
 * - complete()    : completed + progress=100 + completed_at.
 * - partial()     : partial + completed_at.
 * - fail()        : failed + error + completed_at.
 * - cancel()      : cancelled + completed_at.
 * - requeue()     : đưa task về queued (xóa error cũ, tăng manual_retry_count).
 * - get()         : lấy theo id.
 * - applyMeta()   : gộp meta_json với message mới nhất.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : CreateTaskRunDto, TaskProgressUpdateDto, UUID tiến trình.
 * - OUTPUT: bản ghi SystemTaskRun đã lưu DB.
 * =====================================================================
 */
class TaskTrackerService implements TaskTrackerContract
{
    private readonly TaskRunAdapterRegistry $adapters;

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo TaskTrackerService với sổ đăng ký Adapter.
     * =====================================================================
     * INPUT: ?TaskRunAdapterRegistry $adapters. OUTPUT: void. SIDE EFFECT: không.
     */
    public function __construct(?TaskRunAdapterRegistry $adapters = null)
    {
        $this->adapters = $adapters ?? app(TaskRunAdapterRegistry::class);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo task; nếu dedupe_key đã có -> trả bản ghi cũ.
     * Tự động dùng formatTitle() và category() của Adapter nếu đã đăng ký.
     * =====================================================================
     * INPUT: CreateTaskRunDto $dto.
     * OUTPUT: SystemTaskRun (mới hoặc cũ).
     * SIDE EFFECT: INSERT bảng system_task_runs khi dedupe_key chưa có.
     */
    public function create(CreateTaskRunDto $dto): SystemTaskRun
    {
        $adapter = $this->adapters->resolve($dto->module, $dto->taskType);
        $meta = $dto->meta ?? [];

        if ($adapter !== null && ! isset($meta['task_category'])) {
            $meta['task_category'] = $adapter->category();
        }

        $title = trim($dto->title);
        if ($title === '') {
            $title = $adapter?->formatTitle($meta) ?? $dto->taskType;
        }

        return SystemTaskRun::firstOrCreate(
            ['dedupe_key' => $dto->dedupeKey],
            [
                'module' => $dto->module,
                'task_type' => $dto->taskType,
                'title' => $title,
                'status' => SystemTaskRun::STATUS_QUEUED,
                'progress' => 0,
                'channel_group_id' => $dto->channelGroupId,
                'taskable_type' => $dto->taskableType,
                'taskable_id' => $dto->taskableId,
                'initiated_by' => $dto->initiatedBy,
                'meta_json' => $meta !== [] ? $meta : null,
            ],
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cập nhật progress (0-100) + message vào meta_json.
     * =====================================================================
     * INPUT: string $id, TaskProgressUpdateDto $dto.
     * OUTPUT: SystemTaskRun.
     * SIDE EFFECT: UPDATE cột progress và meta_json.
     */
    public function progress(string $id, TaskProgressUpdateDto $dto): SystemTaskRun
    {
        $task = $this->get($id);
        $meta = $this->applyMeta($task->meta_json, $dto->message, $dto->meta);
        $task->update([
            'progress' => max(0, min(100, $dto->progress)),
            'meta_json' => $meta,
        ]);

        return $task;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đánh dấu running (started_at=now, giữ progress hiện tại).
     * =====================================================================
     * INPUT: string $id. OUTPUT: SystemTaskRun. SIDE EFFECT: UPDATE status, started_at.
     */
    public function start(string $id): SystemTaskRun
    {
        $task = $this->get($id);
        $task->update([
            'status' => SystemTaskRun::STATUS_RUNNING,
            'started_at' => $task->started_at ?? now(),
        ]);

        return $task;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đánh dấu completed (progress=100, completed_at=now).
     * =====================================================================
     * INPUT: string $id, ?array $meta. OUTPUT: SystemTaskRun. SIDE EFFECT: UPDATE bản ghi.
     */
    public function complete(string $id, ?array $meta = null): SystemTaskRun
    {
        $task = $this->get($id);
        $task->update([
            'status' => SystemTaskRun::STATUS_COMPLETED,
            'progress' => 100,
            'completed_at' => now(),
            'meta_json' => $this->applyMeta($task->meta_json, null, $meta),
        ]);

        return $task;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đánh dấu partial (kết thúc một phần).
     * =====================================================================
     * INPUT: string $id, ?array $meta. OUTPUT: SystemTaskRun. SIDE EFFECT: UPDATE bản ghi.
     */
    public function partial(string $id, ?array $meta = null): SystemTaskRun
    {
        $task = $this->get($id);
        $task->update([
            'status' => SystemTaskRun::STATUS_PARTIAL,
            'completed_at' => now(),
            'meta_json' => $this->applyMeta($task->meta_json, null, $meta),
        ]);

        return $task;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đánh dấu failed + error_code/error_message.
     * =====================================================================
     * INPUT: string $id, string $errorCode, string $errorMessage.
     * OUTPUT: SystemTaskRun. SIDE EFFECT: UPDATE status='failed', completed_at.
     */
    public function fail(string $id, string $errorCode, string $errorMessage): SystemTaskRun
    {
        $safeErrorCode = mb_substr(trim($errorCode), 0, 100);
        $safeErrorMessage = $this->sanitizeErrorMessage($errorMessage);

        $task = $this->get($id);
        $task->update([
            'status' => SystemTaskRun::STATUS_FAILED,
            'error_code' => $safeErrorCode,
            'error_message' => $safeErrorMessage,
            'completed_at' => now(),
        ]);

        return $task;
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa và giới hạn độ dài `error_message` (loại bỏ dump SQL/base64 khổng lồ)
     *            tránh lỗi `Data too long` khi ghi nhận trạng thái thất bại vào `system_task_runs`.
     */
    protected function sanitizeErrorMessage(string $message, int $maxLength = 2000): string
    {
        $cleaned = trim($message);
        if ($cleaned === '') {
            return 'Tác vụ thất bại nhưng không có chi tiết lỗi.';
        }

        // Bỏ phần SQL payload dài (thường chứa base64 ảnh) trong thông báo PDO/QueryException
        $sqlPos = strpos($cleaned, ' (Connection:');
        if ($sqlPos !== false && $sqlPos > 20) {
            $cleaned = substr($cleaned, 0, $sqlPos);
        }

        if (mb_strlen($cleaned) > $maxLength) {
            return mb_substr($cleaned, 0, $maxLength - 3) . '...';
        }

        return $cleaned;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Hủy task đang queued/running.
     * =====================================================================
     * INPUT: string $id. OUTPUT: SystemTaskRun. SIDE EFFECT: UPDATE status='cancelled'.
     */
    public function cancel(string $id): SystemTaskRun
    {
        $task = $this->get($id);
        $task->update([
            'status' => SystemTaskRun::STATUS_CANCELLED,
            'completed_at' => now(),
        ]);

        return $task;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đưa task thất bại quay lại `queued` để chạy lại thủ công.
     * =====================================================================
     * INPUT: string $id, ?string $message, ?array $meta.
     * OUTPUT: SystemTaskRun. SIDE EFFECT: UPDATE status='queued', xóa error cũ.
     */
    public function requeue(string $id, ?string $message = null, ?array $meta = null): SystemTaskRun
    {
        $task = $this->get($id);
        $currentMeta = is_array($task->meta_json) ? $task->meta_json : [];
        $nextManualRetry = ((int) ($currentMeta['manual_retry_count'] ?? 0)) + 1;

        $mergedMeta = $this->applyMeta(
            $currentMeta,
            $message ?? "Đang xếp hàng chạy lại lần {$nextManualRetry}...",
            array_merge($meta ?? [], [
                'manual_retry_count' => $nextManualRetry,
                'last_manual_retry_at' => now()->toIso8601String(),
            ]),
        );

        $task->update([
            'status' => SystemTaskRun::STATUS_QUEUED,
            'progress' => 0,
            'error_code' => null,
            'error_message' => null,
            'completed_at' => null,
            'meta_json' => $mergedMeta,
        ]);

        return $task->refresh();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy task theo id (404 ModelNotFoundException nếu không có).
     * =====================================================================
     * INPUT: string $id. OUTPUT: SystemTaskRun. SIDE EFFECT: không.
     */
    public function get(string $id): SystemTaskRun
    {
        return SystemTaskRun::findOrFail($id);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Gộp meta_json — ghi last_message + merge meta bổ sung.
     * =====================================================================
     * INPUT: ?array $meta, ?string $message, ?array $extra.
     * OUTPUT: array meta đã gộp. SIDE EFFECT: không.
     */
    private function applyMeta(?array $meta, ?string $message, ?array $extra): array
    {
        $meta = $meta ?? [];
        if ($message !== null) {
            $meta['last_message'] = $message;
        }
        if (! empty($extra)) {
            $meta = array_merge($meta, $extra);
        }

        return $meta;
    }
}
