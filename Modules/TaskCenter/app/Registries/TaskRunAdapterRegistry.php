<?php

namespace Modules\TaskCenter\Registries;

use InvalidArgumentException;
use Modules\TaskCenter\Contracts\RetryableTaskAdapterContract;
use Modules\TaskCenter\Contracts\TaskRunAdapterContract;
use Modules\TaskCenter\Models\SystemTaskRun;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Registry trung tâm quản lý các TaskRunAdapter đã đăng ký.
 * =====================================================================
 *
 * Các module nghiệp vụ đăng ký Adapter qua thư mục Register/ trong
 * ServiceProvider::boot() để TaskCenter tra cứu nhãn, icon, phân nhóm,
 * quyền hủy, công thức đặt tên, đường dẫn chi tiết và cây bước Timeline.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register()    : đăng ký một adapter (khóa 'module:taskType' duy nhất).
 * - has()         : kiểm tra khóa 'module:taskType' đã đăng ký chưa.
 * - resolve()     : lấy adapter theo module + taskType (nullable).
 * - meta()        : trả metadata hiển thị & hành vi chuẩn cho UI.
 * - formatTitle() : tạo tiêu đề chuẩn qua adapter (nullable nếu chưa đăng ký).
 * - steps()       : lấy cây bước Timeline Tree qua adapter (nullable).
 * - imagePreview(): lấy thông tin ảnh cho cột bên trái qua adapter (nullable).
 * - all()         : toàn bộ metadata của các adapter đã đăng ký.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : TaskRunAdapterContract lúc khởi động; module + taskType lúc tra cứu.
 * - OUTPUT: metadata chuẩn hóa và adapter tương ứng.
 * =====================================================================
 */
class TaskRunAdapterRegistry
{
    /** @var array<string, TaskRunAdapterContract> map 'module:taskType' => adapter */
    private array $adapters = [];

    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký một adapter vào sổ trung tâm.
     * =====================================================================
     * INPUT: TaskRunAdapterContract $adapter.
     * OUTPUT: void.
     * SIDE EFFECT: ghi vào $this->adapters.
     * EXCEPTION: InvalidArgumentException khi trùng khóa 'module:taskType'.
     */
    public function register(TaskRunAdapterContract $adapter): void
    {
        $key = $this->makeKey($adapter->module(), $adapter->taskType());

        if (isset($this->adapters[$key])) {
            throw new InvalidArgumentException(
                "Adapter task [{$key}] đã được đăng ký."
            );
        }

        $this->adapters[$key] = $adapter;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra module + taskType đã có adapter đăng ký hay chưa.
     * =====================================================================
     * INPUT: string $module, string $taskType. OUTPUT: bool. SIDE EFFECT: không.
     */
    public function has(string $module, string $taskType): bool
    {
        return isset($this->adapters[$this->makeKey($module, $taskType)]);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy adapter theo module + taskType (null nếu chưa đăng ký).
     * =====================================================================
     * INPUT: string $module, string $taskType.
     * OUTPUT: TaskRunAdapterContract|null.
     * SIDE EFFECT: không.
     */
    public function resolve(string $module, string $taskType): ?TaskRunAdapterContract
    {
        return $this->adapters[$this->makeKey($module, $taskType)] ?? null;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả metadata hiển thị & quy tắc hành vi của một tác vụ
     * (có fallback an toàn nếu loại tác vụ chưa đăng ký adapter).
     * =====================================================================
     * INPUT: string $module, string $taskType, ?SystemTaskRun $task.
     * OUTPUT: array{module,taskType,label,icon,category,cancellable,visibleInPanel,detailRoute}.
     * SIDE EFFECT: không.
     */
    public function meta(string $module, string $taskType, ?SystemTaskRun $task = null): array
    {
        $a = $this->resolve($module, $taskType);

        return [
            'module' => $module,
            'taskType' => $taskType,
            'label' => $a?->label() ?? $taskType,
            'icon' => $a?->icon() ?? 'tabler-player-play',
            'category' => $a?->category(),
            'cancellable' => $a?->cancellable() ?? true,
            'retryable' => $a instanceof RetryableTaskAdapterContract,
            'visibleInPanel' => $a?->visibleInPanel() ?? true,
            'hasImageColumn' => $a?->hasImageColumn() ?? false,
            'detailRoute' => $a?->detailRoute($task),
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo tiêu đề chuẩn thông qua adapter đã đăng ký.
     * =====================================================================
     * INPUT: string $module, string $taskType, array $context.
     * OUTPUT: string|null (null nếu chưa có adapter đăng ký).
     * SIDE EFFECT: không.
     */
    public function formatTitle(string $module, string $taskType, array $context = []): ?string
    {
        return $this->resolve($module, $taskType)?->formatTitle($context);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy danh sách bước xử lý Timeline Tree từ adapter.
     * =====================================================================
     * INPUT: SystemTaskRun $task.
     * OUTPUT: array|null (null nếu chưa đăng ký adapter).
     * SIDE EFFECT: không.
     */
    public function steps(SystemTaskRun $task): ?array
    {
        return $this->resolve($task->module, $task->task_type)?->steps($task);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy dữ liệu ảnh hiển thị cột bên trái từ adapter.
     * =====================================================================
     * INPUT: SystemTaskRun $task.
     * OUTPUT: array<string, mixed>|null (null nếu không có cột ảnh).
     * SIDE EFFECT: không.
     */
    public function imagePreview(SystemTaskRun $task): ?array
    {
        return $this->resolve($task->module, $task->task_type)?->imagePreview($task);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả toàn bộ danh mục adapter đã đăng ký cho API /adapters.
     * =====================================================================
     * INPUT: không. OUTPUT: array<string, array<string, mixed>>. SIDE EFFECT: không.
     */
    public function all(): array
    {
        return collect($this->adapters)
            ->map(fn (TaskRunAdapterContract $a) => $this->meta($a->module(), $a->taskType()))
            ->all();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa khóa tra cứu 'module:taskType'.
     * =====================================================================
     * INPUT: string $module, string $taskType. OUTPUT: string. SIDE EFFECT: không.
     */
    private function makeKey(string $module, string $taskType): string
    {
        return trim($module) . ':' . trim($taskType);
    }
}
