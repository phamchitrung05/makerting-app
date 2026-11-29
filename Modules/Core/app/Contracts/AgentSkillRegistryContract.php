<?php

namespace Modules\Core\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng Registry tổng hợp Skills từ tất cả các module.
 * =====================================================================
 *
 * Đặt tại `Modules/Core` (Tầng 0), cài đặt thực tế bởi
 * `Modules\AiAgentStudio\Registries\AgentSkillRegistry` (Tầng 3).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register()       : đăng ký 1 StudioSkillContract vào kho chung.
 * - has()            : kiểm tra mã Skill đã tồn tại chưa.
 * - get()            : lấy 1 Skill theo code.
 * - all()            : lấy toàn bộ Skill theo map `code => StudioSkillContract`.
 * - byModule()       : gom nhóm Skill theo module.
 * - resolveMany()    : lọc danh sách Skill hợp lệ từ mảng code.
 * - toMetadataList() : xuất danh sách metadata sạch cho API `/skills`.
 * =====================================================================
 */
interface AgentSkillRegistryContract
{
    /** INPUT: StudioSkillContract $skill. OUTPUT: void. */
    public function register(StudioSkillContract $skill): void;

    /** INPUT: string $code. OUTPUT: bool. */
    public function has(string $code): bool;

    /** INPUT: string $code. OUTPUT: ?StudioSkillContract. */
    public function get(string $code): ?StudioSkillContract;

    /**
     * INPUT: không. OUTPUT: array<string, StudioSkillContract>.
     */
    public function all(): array;

    /**
     * INPUT: không. OUTPUT: array<string, list<StudioSkillContract>>.
     */
    public function byModule(): array;

    /**
     * INPUT: string[] $codes. OUTPUT: list<StudioSkillContract>.
     */
    public function resolveMany(array $codes): array;

    /**
     * INPUT: không. OUTPUT: list<array<string, mixed>>.
     */
    public function toMetadataList(): array;
}
