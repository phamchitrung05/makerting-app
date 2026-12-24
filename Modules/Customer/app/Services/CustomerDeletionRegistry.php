<?php

namespace Modules\Customer\Services;

use Closure;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Registry thu gom handler dọn dữ liệu liên kết khi xóa Customer.
 * =====================================================================
 *
 * Giữ kiến trúc phụ thuộc 1 chiều: các module tầng trên (`Payment`, `Shipping`,
 * `CustomerStock`) tự đăng ký callback trong `boot()` để xóa mềm dữ liệu liên
 * quan đến khách hàng/đơn hàng khi `CustomerService::delete()` được gọi.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - registerPurgeHandler(string $key, Closure $handler): đăng ký callback `(int $customerId, array $orderIds): int`.
 * - purgeRelated(int $customerId, array $orderIds): thực thi toàn bộ handler trong transaction hiện tại.
 * =====================================================================
 */
class CustomerDeletionRegistry
{
    /**
     * @var array<string, Closure(int, array<int, int>): int>
     */
    private array $purgeHandlers = [];

    /**
     * Đăng ký một handler xóa dữ liệu phụ thuộc theo `customer_id` / `order_ids`.
     *
     * @param  Closure(int, array<int, int>): int  $handler
     */
    public function registerPurgeHandler(string $key, Closure $handler): void
    {
        $this->purgeHandlers[$key] = $handler;
    }

    /**
     * Thực thi tất cả handler đã đăng ký và trả về số bản ghi đã dọn theo từng module.
     *
     * @param  array<int, int>  $orderIds
     * @return array<string, int>
     */
    public function purgeRelated(int $customerId, array $orderIds): array
    {
        $cleanOrderIds = array_values(array_unique(array_filter(
            array_map('intval', $orderIds),
            static fn (int $id): bool => $id > 0,
        )));

        $summary = [];
        foreach ($this->purgeHandlers as $key => $handler) {
            $summary[$key] = (int) $handler($customerId, $cleanOrderIds);
        }

        return $summary;
    }
}
