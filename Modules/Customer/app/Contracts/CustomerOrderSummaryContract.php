<?php

namespace Modules\Customer\Contracts;

use Illuminate\Database\Eloquent\Builder;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Contract trừu tượng cung cấp thống kê & lịch sử đơn hàng cho Customer.
 * =====================================================================
 *
 * Đặt tại tầng dưới (`Modules/Customer` — Tầng 1) để phá bỏ phụ thuộc vòng
 * `Customer -> Order`. Module `Order` (Tầng 2) chịu trách nhiệm implement
 * và bind vào container trong `OrderServiceProvider`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - applyListMetrics(Builder $query): gắn subquery `orders_count` & `total_spent`.
 * - summaryForCustomer(int $customerId): lấy `{ orders_count, total_spent }` cho 1 khách.
 * - recentOrdersForCustomer(int $customerId, int $limit): danh sách đơn gần nhất (API chi tiết).
 * - recentOrdersByCustomers(array $customerIds, int $limit): danh sách đơn theo lô (AI query_data).
 * - hasAnyOrders(int $customerId): kiểm tra khách đã từng có đơn hàng.
 * - hasActiveOrders(int $customerId): kiểm tra khách còn đơn đang hoạt động (chưa hủy hoặc chưa hoàn thành/đã giao).
 * - orderIdsForCustomer(int $customerId): lấy toàn bộ ID đơn hàng (kể cả đã xóa mềm) để dọn dữ liệu phụ thuộc.
 * - purgeOrdersForCustomer(int $customerId, ?int $userId = null): nhả giữ chỗ tồn kho và xóa mềm toàn bộ đơn hàng của khách.
 *
 * INPUT/OUTPUT CỦA INTERFACE (tổng thể):
 * - INPUT : Query Builder `Customer` hoặc ID khách hàng nguyên thủy.
 * - OUTPUT: Mảng thuần / boolean không rò rỉ Eloquent Model từ tầng trên.
 * =====================================================================
 */
interface CustomerOrderSummaryContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Gắn chỉ số `orders_count` và `total_spent` (loại đơn hủy) lên query `Customer`.
     * =====================================================================
     *
     * INPUT: Builder $query.
     * OUTPUT: void.
     * SIDE EFFECT: Bổ sung subquery count/sum lên Builder để hỗ trợ hiển thị & sort.
     * =====================================================================
     */
    public function applyListMetrics(Builder $query): void;

    /**
     * =====================================================================
     * CHỨC NĂNG: Tính tổng số đơn và tổng chi tiêu (không tính đơn hủy) cho 1 khách hàng.
     * =====================================================================
     *
     * INPUT: int $customerId.
     * OUTPUT: array{orders_count: int, total_spent: float}.
     * =====================================================================
     */
    public function summaryForCustomer(int $customerId): array;

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy danh sách đơn hàng gần đây định dạng sẵn cho trang chi tiết khách hàng.
     * =====================================================================
     *
     * INPUT: int $customerId, int $limit.
     * OUTPUT: list<array<string, mixed>>.
     * =====================================================================
     */
    public function recentOrdersForCustomer(int $customerId, int $limit = 50): array;

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy danh sách đơn hàng gần đây theo lô nhiều khách hàng (phục vụ AI query_data).
     * =====================================================================
     *
     * INPUT: list<int> $customerIds, int $limit.
     * OUTPUT: array<int, list<array<string, mixed>>>.
     * =====================================================================
     */
    public function recentOrdersByCustomers(array $customerIds, int $limit = 20): array;

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra khách hàng có bất kỳ đơn hàng liên kết nào (kể cả đã xóa mềm).
     * =====================================================================
     *
     * INPUT: int $customerId.
     * OUTPUT: bool.
     * =====================================================================
     */
    public function hasAnyOrders(int $customerId): bool;

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra khách hàng còn đơn đang hoạt động (không phải đã hủy hoặc hoàn thành + đã giao).
     * =====================================================================
     *
     * INPUT: int $customerId.
     * OUTPUT: bool.
     * =====================================================================
     */
    public function hasActiveOrders(int $customerId): bool;

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy toàn bộ ID đơn hàng của khách (kể cả đã xóa mềm) để dọn dữ liệu liên kết.
     * =====================================================================
     *
     * INPUT: int $customerId.
     * OUTPUT: list<int>.
     * =====================================================================
     *
     * @return array<int, int>
     */
    public function orderIdsForCustomer(int $customerId): array;

    /**
     * =====================================================================
     * CHỨC NĂNG: Nhả tồn kho giữ chỗ (nếu còn) và xóa mềm toàn bộ đơn hàng của khách.
     * =====================================================================
     *
     * INPUT: int $customerId, ?int $userId.
     * OUTPUT: int (số đơn đã xóa mềm).
     * =====================================================================
     */
    public function purgeOrdersForCustomer(int $customerId, ?int $userId = null): int;
}
