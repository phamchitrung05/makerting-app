<?php

namespace Modules\Core\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Contract Registry tập hợp các `TableSchemaContract` theo `scope`.
 * =====================================================================
 */
interface TableSchemaRegistryContract
{
    /** CHỨC NĂNG: Đăng ký (hoặc ghi đè theo `scope()`) cấu hình bảng của một module. */
    public function register(TableSchemaContract $schema): void;

    /** CHỨC NĂNG: Kiểm tra `scope` đã được đăng ký chưa. */
    public function has(string $scope): bool;

    /** CHỨC NĂNG: Lấy `TableSchemaContract` theo `scope` (`null` nếu chưa đăng ký). */
    public function get(string $scope): ?TableSchemaContract;

    /**
     * CHỨC NĂNG: Trả về toàn bộ map `scope => TableSchemaContract`.
     *
     * @return array<string, TableSchemaContract>
     */
    public function all(): array;

    /**
     * CHỨC NĂNG: Xuất payload `{scope, filters, columns}` phục vụ API Core Table Schema.
     *
     * @return array{scope: string, filters: list<array<string, mixed>>, columns: list<array<string, mixed>>}|null
     */
    public function describe(string $scope): ?array;
}
