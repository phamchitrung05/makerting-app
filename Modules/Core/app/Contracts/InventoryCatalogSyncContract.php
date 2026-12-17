<?php

namespace Modules\Core\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Contract đồng bộ danh mục Sản phẩm/Biến thể sang module `Inventory`.
 * =====================================================================
 *
 * Giữ kiến trúc 1 chiều cho Modular Monolith: `Product` (Tầng 1) chỉ phụ thuộc
 * interface này để tự động khởi tạo tồn kho đầu kỳ bên `Inventory` (Tầng 2)
 * khi tạo mới sản phẩm hoặc thêm mới biến thể SKU.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - syncProduct(int $productId, array $newVariantIds = [], ?int $userId = null): đồng bộ tồn đầu kỳ SP/SKU mới.
 * - deleteVariants(array $variantIds): dọn bản ghi tồn kho của biến thể đã xóa.
 * - deleteByProduct(int $productId): dọn bản ghi tồn kho khi xóa sản phẩm.
 * =====================================================================
 */
interface InventoryCatalogSyncContract
{
    /**
     * Khởi tạo hoặc cập nhật thông tin định danh tồn kho cho sản phẩm và các biến thể vừa tạo.
     *
     * @param  array<int, int>  $newVariantIds
     */
    public function syncProduct(int $productId, array $newVariantIds = [], ?int $userId = null): void;

    /**
     * Xóa bản ghi tồn kho thuộc các biến thể đã bị gỡ khỏi sản phẩm.
     *
     * @param  array<int, int>  $variantIds
     */
    public function deleteVariants(array $variantIds): void;

    /** Xóa mềm bản ghi tồn kho khi sản phẩm cha bị xóa. */
    public function deleteByProduct(int $productId): void;
}
