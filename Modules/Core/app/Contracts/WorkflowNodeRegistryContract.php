<?php

namespace Modules\Core\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng Registry trung tâm quản lý toàn bộ loại Node
 * của `AiWorkflow`, đặt tại `Modules/Core` (Tầng 0).
 * =====================================================================
 *
 * Bất kỳ module nghiệp vụ nào muốn bổ sung Node chuyên biệt lên Canvas
 * chỉ cần resolve `WorkflowNodeRegistryContract` trong `Register/` lúc
 * `boot()` và gọi `register($executor)`.
 * =====================================================================
 */
interface WorkflowNodeRegistryContract
{
    /**
     * Đăng ký 1 bộ thực thi Node vào kho chung (chống ghi đè âm thầm khác class).
     */
    public function register(WorkflowNodeExecutorContract $executor): void;

    /**
     * Kiểm tra mã loại Node đã có bộ thực thi đăng ký chưa.
     */
    public function has(string $type): bool;

    /**
     * Kiểm tra mã loại Node có được nhận diện hợp lệ trên sơ đồ không
     * (gồm cả executor đã đăng ký và các loại lõi dựng sẵn).
     */
    public function isKnownType(string $type): bool;

    /**
     * Lấy bộ thực thi Node theo mã loại.
     */
    public function get(string $type): ?WorkflowNodeExecutorContract;

    /**
     * Trả toàn bộ bộ thực thi đã đăng ký (`type => executor`).
     *
     * @return array<string, WorkflowNodeExecutorContract>
     */
    public function all(): array;

    /**
     * Kiểm tra loại Node có đóng vai trò điểm kích hoạt đầu luồng (`Trigger`) không.
     */
    public function isTriggerType(string $type): bool;

    /**
     * Kiểm tra Node có tạm dừng luồng (`waiting_input` / `waiting_approval`) với `$data` hiện tại không.
     *
     * @param  array<string, mixed>  $data
     */
    public function pausesExecution(string $type, array $data = []): bool;

    /**
     * Trả danh sách `sourceHandle` hợp lệ cho loại Node và `$data` cụ thể.
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    public function allowedSourceHandles(string $type, array $data = []): array;

    /**
     * Ủy quyền kiểm tra dữ liệu cấu hình `data` cho đúng loại Node.
     *
     * @param  array<string, mixed>  $data
     * @return list<array{code: string, message: string}>
     */
    public function validateNodeData(string $type, array $data, bool $strict): array;

    /**
     * Xuất danh sách metadata đầy đủ của mọi loại Node cho API `/catalog` & Sidebar Canvas.
     *
     * @return list<array<string, mixed>>
     */
    public function toCatalogList(): array;
}
