<?php

namespace Modules\Core\Contracts;

use Modules\Core\DTOs\WorkflowDispatchInputDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Contract kích hoạt hoặc tiếp tục (`resume`) phiên chạy
 * `AiWorkflow` đặt ở Tầng 0 (`Core`) để tránh phụ thuộc vòng.
 * =====================================================================
 *
 * `Modules/AiWorkflow` triển khai và bind singleton vào Container.
 * Các module khác (`OmniInbox`, `Order`, `ContentPlanner`...) chỉ gọi
 * qua interface này mà không import trực tiếp class của `AiWorkflow`.
 * =====================================================================
 */
interface WorkflowDispatcherContract
{
    /**
     * Tìm phiên đang neo chờ theo `(correlationType, correlationId)` để chạy tiếp,
     * hoặc khởi tạo phiên mới từ bản `published` của quy trình.
     *
     * @return array<string, mixed>
     */
    public function dispatch(WorkflowDispatchInputDto $input): array;

    /**
     * Kiểm tra đối tượng `(correlationType, correlationId)` có đang có phiên workflow mở hay không.
     */
    public function hasActiveRun(string $correlationType, int $correlationId): bool;

    /**
     * Hủy toàn bộ phiên workflow đang mở của một đối tượng (ví dụ khi chuyển hẳn cho nhân viên).
     */
    public function cancelActiveRuns(string $correlationType, int $correlationId, ?string $reason = null): int;
}
