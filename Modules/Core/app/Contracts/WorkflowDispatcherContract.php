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
     * Kích hoạt toàn bộ các quy trình đã xuất bản (`published & active`) đăng ký cùng
     * `$triggerType` (vd `order.completed_unpaid`, `content.campaign_scheduled`).
     *
     * @param  array<string, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    public function dispatchByTrigger(
        string $triggerType,
        string $correlationType,
        ?int $correlationId = null,
        array $payload = [],
        ?string $messageText = null,
        ?int $userId = null,
        bool $skipIfActiveRun = true,
    ): array;

    /**
     * Kiểm tra đối tượng `(correlationType, correlationId)` có đang có phiên workflow mở hay không.
     */
    public function hasActiveRun(string $correlationType, int $correlationId): bool;

    /**
     * Hủy toàn bộ phiên workflow đang mở của một đối tượng (ví dụ khi chuyển hẳn cho nhân viên).
     */
    public function cancelActiveRuns(string $correlationType, int $correlationId, ?string $reason = null): int;

    /**
     * Tạm xóa đồng hồ nhắc khách (`timeout_at`) của các phiên đang mở khi nhân viên vào chat tay.
     */
    public function pauseTimeoutForCorrelation(string $correlationType, int $correlationId): int;

    /**
     * Trả bản tóm tắt gọn của phiên workflow đang mở (hoặc vừa chuyển nhân viên) để hiển thị badge tiến độ.
     *
     * @return array<string, mixed>|null
     */
    public function findActiveRunSummary(string $correlationType, int $correlationId): ?array;

    /**
     * Trả danh sách các quy trình đã xuất bản & đang hoạt động để gắn vào cấu hình kênh/agent.
     *
     * @return list<array<string, mixed>>
     */
    public function listSelectableWorkflows(?string $moduleScope = null, ?string $triggerType = null): array;

    /**
     * Kiểm tra một `workflowId` có tồn tại, đã xuất bản và hợp lệ cho phạm vi kênh hay không.
     */
    public function isSelectableWorkflow(int $workflowId, ?string $moduleScope = null): bool;
}
