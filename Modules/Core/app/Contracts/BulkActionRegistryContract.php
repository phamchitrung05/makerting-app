<?php

namespace Modules\Core\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Contract Registry tập hợp các `BulkActionContract` theo `scope`.
 * =====================================================================
 */
interface BulkActionRegistryContract
{
    /** CHỨC NĂNG: Đăng ký (hoặc ghi đè theo `scope()` + `key()`) một bulk action của module. */
    public function register(BulkActionContract $action): void;

    /**
     * CHỨC NĂNG: Lấy toàn bộ bulk action đã đăng ký cho một `scope`.
     *
     * @return list<BulkActionContract>
     */
    public function forScope(string $scope): array;

    /** CHỨC NĂNG: Tra cứu một bulk action theo `scope` và `key` (`null` nếu chưa đăng ký). */
    public function find(string $scope, string $key): ?BulkActionContract;

    /**
     * CHỨC NĂNG: Xuất danh sách metadata bulk actions đã lọc theo quyền của người dùng hiện tại.
     *
     * @return list<array<string, mixed>>
     */
    public function describeForUser(string $scope, ?Authenticatable $user): array;
}
