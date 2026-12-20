<?php

namespace Modules\Core\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng Registry tập hợp các `AgentDispatchHandlerContract`
 * (Tầng 0) phục vụ cổng điều phối thống nhất `studio.delegate_agent`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(AgentDispatchHandlerContract): đăng ký hoặc ghi đè handler theo `moduleScope()`.
 * - hasScope(string): kiểm tra scope đã có handler chưa.
 * - forScope(string): lấy handler theo `moduleScope()`.
 * - all() / scopes(): liệt kê toàn bộ handler hoặc danh sách scope đã đăng ký.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Các instance `AgentDispatchHandlerContract` từ `RegisterAiStudio` các module Tầng 4.
 * - OUTPUT: Kho tra cứu singleton phục vụ `AgentDelegationExecutor`.
 * =====================================================================
 */
interface AgentDispatchRegistryContract
{
    /** CHỨC NĂNG: Đăng ký (hoặc cập nhật nếu trùng `moduleScope()`) 1 handler điều phối. */
    public function register(AgentDispatchHandlerContract $handler): void;

    /** CHỨC NĂNG: Kiểm tra phạm vi module đã có handler đăng ký chưa. */
    public function hasScope(string $moduleScope): bool;

    /** CHỨC NĂNG: Lấy handler điều phối theo `moduleScope()` (null nếu chưa đăng ký). */
    public function forScope(string $moduleScope): ?AgentDispatchHandlerContract;

    /**
     * CHỨC NĂNG: Trả toàn bộ map `moduleScope => AgentDispatchHandlerContract`.
     *
     * @return array<string, AgentDispatchHandlerContract>
     */
    public function all(): array;

    /**
     * CHỨC NĂNG: Trả danh sách các `moduleScope` đã đăng ký handler.
     *
     * @return list<string>
     */
    public function scopes(): array;
}
