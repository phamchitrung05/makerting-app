<?php

namespace Modules\Core\Contracts;

use Modules\Core\DTOs\SheetPriceQuoteDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Contract (Tầng 0 - Core) tra cứu đơn giá in decal tính
 * theo tờ (`DC-A3`) theo chất liệu và tổng số tờ.
 * =====================================================================
 *
 * Giúp `Modules/Imposition` báo giá chuẩn xác theo bậc giá trong DB của
 * `Modules/Product` qua DTO bất biến `SheetPriceQuoteDto` mà không import
 * chéo Eloquent Model giữa các module Tầng 3.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - resolveSheetPrice(): tra cứu biến thể & bậc giá theo chất liệu và tổng tờ.
 * - listAvailableMaterials(): liệt kê danh sách chất liệu decal theo tờ đang bán.
 * =====================================================================
 */
interface SheetPricingDirectoryContract
{
    /**
     * CHỨC NĂNG: Tra cứu biến thể decal tính theo tờ (`DC-A3`) khớp chất liệu và
     *            tính đơn giá theo bậc số lượng `$totalSheets`.
     * INPUT : string $material (vd 'NHUA', 'GIAY', 'TRONG'), int $totalSheets, ?string $sheetCode.
     * OUTPUT: SheetPriceQuoteDto (kèm `unitPrice`, `subtotal`, `matchedTier`, `warnings`).
     * SIDE EFFECT: chỉ đọc DB (`read-only`).
     */
    public function resolveSheetPrice(string $material, int $totalSheets, ?string $sheetCode = null): SheetPriceQuoteDto;

    /**
     * CHỨC NĂNG: Liệt kê các chất liệu decal tính theo tờ đang mở bán phục vụ dropdown/AI.
     * INPUT : không.
     * OUTPUT: list<array{product_id: int, product_variant_id: ?int, sku: ?string, name: string, base_price: float, unit: string}>.
     * SIDE EFFECT: chỉ đọc DB (`read-only`).
     *
     * @return list<array{
     *   product_id: int,
     *   product_variant_id: ?int,
     *   sku: ?string,
     *   name: string,
     *   base_price: float,
     *   unit: string
     * }>
     */
    public function listAvailableMaterials(): array;
}
