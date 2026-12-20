<?php

namespace Modules\AiAgentStudio\Registries;

use Modules\Core\Contracts\AgentDispatchHandlerContract;
use Modules\Core\Contracts\AgentDispatchRegistryContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kho đăng ký singleton cho các `AgentDispatchHandlerContract`
 * (`AgentDispatchRegistry`), thuộc Tầng 3 (`AiAgentStudio`).
 * =====================================================================
 *
 * Các module Tầng 4 (như `OmniInbox`) tự đăng ký handler điều phối của mình
 * trong `RegisterAiStudio::register()` lúc `boot()`. `AiAgentStudio` chỉ
 * giao tiếp qua contract Tầng 0, đảm bảo phụ thuộc 1 chiều tuyệt đối.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(AgentDispatchHandlerContract): đăng ký handler theo `moduleScope()`.
 * - hasScope(string) / forScope(string): kiểm tra và truy xuất handler theo scope.
 * - all() / scopes(): trả toàn bộ map handler và danh sách scope đã đăng ký.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Các instance `AgentDispatchHandlerContract` từ module Tầng 4.
 * - OUTPUT: Kho tra cứu phục vụ `AgentDelegationExecutor`.
 * =====================================================================
 */
class AgentDispatchRegistry implements AgentDispatchRegistryContract
{
    /** @var array<string, AgentDispatchHandlerContract> */
    protected array $handlers = [];

    /**
     * CHỨC NĂNG: Đăng ký (hoặc ghi đè nếu trùng scope) 1 handler điều phối.
     * INPUT: AgentDispatchHandlerContract $handler. OUTPUT: void.
     */
    public function register(AgentDispatchHandlerContract $handler): void
    {
        $scope = strtolower(trim($handler->moduleScope()));
        if ($scope === '') {
            return;
        }

        $this->handlers[$scope] = $handler;
    }

    /**
     * CHỨC NĂNG: Kiểm tra phạm vi module đã đăng ký handler chưa.
     * INPUT: string $moduleScope. OUTPUT: bool.
     */
    public function hasScope(string $moduleScope): bool
    {
        return isset($this->handlers[strtolower(trim($moduleScope))]);
    }

    /**
     * CHỨC NĂNG: Lấy handler điều phối theo `moduleScope`.
     * INPUT: string $moduleScope. OUTPUT: ?AgentDispatchHandlerContract.
     */
    public function forScope(string $moduleScope): ?AgentDispatchHandlerContract
    {
        return $this->handlers[strtolower(trim($moduleScope))] ?? null;
    }

    /**
     * CHỨC NĂNG: Trả toàn bộ danh sách handler đã sắp xếp theo scope.
     * INPUT: không. OUTPUT: array<string, AgentDispatchHandlerContract>.
     *
     * @return array<string, AgentDispatchHandlerContract>
     */
    public function all(): array
    {
        ksort($this->handlers);

        return $this->handlers;
    }

    /**
     * CHỨC NĂNG: Trả danh sách `moduleScope` đã đăng ký handler.
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function scopes(): array
    {
        return array_keys($this->all());
    }
}
