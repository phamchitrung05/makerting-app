<?php

namespace Modules\Core\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Contract danh mục Loại hình Dịch vụ (`ProductServiceItem`).
 * =====================================================================
 *
 * Giữ kiến trúc 1 chiều cho Modular Monolith: `Order` chỉ phụ thuộc interface
 * tại `Core` (Tầng 0) để lấy danh sách dịch vụ theo danh mục sản phẩm và
 * chuẩn hóa snapshot dịch vụ mà không import trực tiếp model từ `Modules\Product`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - serviceOptions(bool $activeOnly = true): danh sách dịch vụ kèm `category_ids`.
 * - findByIds(array $ids): tra cứu thông tin dịch vụ theo danh sách ID.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Cờ lọc đang hoạt động hoặc danh sách ID dịch vụ.
 * - OUTPUT: Mảng chuẩn `['id', 'name', 'price', 'is_active', 'sort_order', 'category_ids', 'categories']`.
 * =====================================================================
 */
interface ProductServiceDirectoryContract
{
    /**
     * CHỨC NĂNG: Trả danh sách loại hình dịch vụ cho dropdown/tra cứu trên Order.
     *
     * @return list<array<string, mixed>>
     */
    public function serviceOptions(bool $activeOnly = true): array;

    /**
     * CHỨC NĂNG: Tra cứu thông tin dịch vụ theo danh sách ID (kèm cả bản ghi đã tắt nếu cần giữ snapshot đơn cũ).
     *
     * @param  array<int, int>  $ids
     * @return array<int, array<string, mixed>> Key theo `id`.
     */
    public function findByIds(array $ids): array;
}
