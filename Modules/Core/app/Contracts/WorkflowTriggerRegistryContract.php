<?php

namespace Modules\Core\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Contract Registry cho phép các module nghiệp vụ tự đăng ký
 * loại Trigger (`inbox_message`, `order.completed_unpaid`, ...) vào `AiWorkflow`.
 * =====================================================================
 */
interface WorkflowTriggerRegistryContract
{
    /**
     * Đăng ký một định nghĩa Trigger mới cho thanh công cụ Canvas.
     *
     * @param  array<string, mixed>  $definition
     */
    public function register(string $triggerType, array $definition): void;

    /**
     * Lấy định nghĩa Trigger theo mã.
     *
     * @return array<string, mixed>|null
     */
    public function get(string $triggerType): ?array;

    /**
     * Trả toàn bộ Trigger đã đăng ký.
     *
     * @return array<string, array<string, mixed>>
     */
    public function all(): array;
}
