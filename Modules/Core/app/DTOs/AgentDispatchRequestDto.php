<?php

namespace Modules\Core\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến đóng gói yêu cầu truyền chỉ thị từ
 * Center Agent tới một Agent tác nghiệp thuộc module tầng trên
 * (`AgentDispatchRequestDto`).
 * =====================================================================
 *
 * Bảo đảm chuẩn DTO-In / DTO-Out của kiến trúc Modular Monolith: không
 * truyền Eloquent Model chéo ranh giới giữa `AiAgentStudio` (Tầng 3) và
 * các module nghiệp vụ (Tầng 4 như `OmniInbox`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): khởi tạo DTO bất biến gồm mã agent, scope, chỉ thị, mode, xác nhận và tham số phụ.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Dữ liệu đã kiểm tra policy từ `AgentDelegationExecutor`.
 * - OUTPUT: Readonly DTO truyền vào `AgentDispatchHandlerContract::dispatch()`.
 * =====================================================================
 */
final readonly class AgentDispatchRequestDto
{
    /**
     * CHỨC NĂNG: Khởi tạo DTO yêu cầu điều phối agent.
     *
     * @param  array<string, mixed>  $params
     */
    public function __construct(
        public string $agentCode,
        public string $moduleScope,
        public string $directive,
        public string $mode = 'draft',
        public bool $confirmed = false,
        public ?int $targetId = null,
        public array $params = [],
    ) {}
}
