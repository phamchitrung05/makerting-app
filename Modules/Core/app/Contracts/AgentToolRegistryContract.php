<?php

namespace Modules\Core\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng Registry tổng hợp Tool từ tất cả các module.
 * =====================================================================
 *
 * Đặt tại `Modules/Core` (Tầng 0), cài đặt thực tế bởi
 * `Modules\AiAgentStudio\Registries\AgentToolRegistry` (Tầng 3).
 * Khi `Media` hay `VisualStyle` boot, chỉ cần kiểm tra
 * `$this->app->bound(AgentToolRegistryContract::class)` và gọi `register()`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register()       : đăng ký 1 StudioToolContract vào kho chung.
 * - has()            : kiểm tra key Tool đã tồn tại chưa.
 * - get()            : lấy 1 Tool theo key.
 * - all()            : lấy toàn bộ Tool theo map `key => StudioToolContract`.
 * - byModule()       : gom nhóm Tool theo module (phục vụ UI Studio).
 * - resolveMany()    : lọc danh sách Tool hợp lệ từ mảng key.
 * - toMetadataList() : xuất metadata sạch cho API `/tools`.
 * =====================================================================
 */
interface AgentToolRegistryContract
{
    /** INPUT: StudioToolContract $tool. OUTPUT: void. */
    public function register(StudioToolContract $tool): void;

    /** INPUT: string $key. OUTPUT: bool. */
    public function has(string $key): bool;

    /** INPUT: string $key. OUTPUT: ?StudioToolContract. */
    public function get(string $key): ?StudioToolContract;

    /**
     * INPUT: không. OUTPUT: array<string, StudioToolContract>.
     */
    public function all(): array;

    /**
     * INPUT: không. OUTPUT: array<string, list<StudioToolContract>>.
     */
    public function byModule(): array;

    /**
     * INPUT: string[] $keys. OUTPUT: list<StudioToolContract>.
     */
    public function resolveMany(array $keys): array;

    /**
     * INPUT: không. OUTPUT: list<array<string, mixed>> metadata hiển thị UI/API.
     */
    public function toMetadataList(): array;
}
