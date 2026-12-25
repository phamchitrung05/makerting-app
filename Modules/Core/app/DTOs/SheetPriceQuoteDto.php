<?php

namespace Modules\Core\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến (`readonly class`) đóng gói kết quả tra cứu
 * đơn giá decal tính theo tờ (`DC-A3`) truyền từ `Product` sang `Imposition`.
 * =====================================================================
 *
 * Bảo đảm chuẩn DTO-In / DTO-Out của kiến trúc Modular Monolith 4 tầng:
 * không truyền trực tiếp Eloquent Model `Product` / `ProductVariant` qua
 * ranh giới Contract.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): khởi tạo snapshot kết quả tra bậc giá theo tổng số tờ.
 * - notFound(): tạo DTO chuẩn cho trường hợp không tìm thấy sản phẩm phù hợp.
 * - toArray(): chuyển DTO sang mảng chuẩn hóa phục vụ JSON response / AI Tool.
 * =====================================================================
 */
readonly class SheetPriceQuoteDto
{
    /**
     * CHỨC NĂNG: Khởi tạo DTO kết quả tra giá theo tờ.
     * INPUT : Thông tin sản phẩm/biến thể khớp, đơn giá, tổng tiền, bậc giá và cảnh báo.
     * OUTPUT: Instance bất biến `SheetPriceQuoteDto`. SIDE EFFECT: không.
     *
     * @param  ?array{min_qty: int, max_qty: ?int, price: float, is_overflow_fallback: bool}  $matchedTier
     * @param  list<array{min_qty: int, max_qty: ?int, price: float}>  $allTiers
     * @param  list<string>  $warnings
     */
    public function __construct(
        public bool $found,
        public ?int $productId,
        public ?int $productVariantId,
        public ?string $productName,
        public ?string $variantName,
        public ?string $sku,
        public string $materialKey,
        public string $unit,
        public int $totalSheets,
        public float $unitPrice,
        public float $subtotal,
        public ?array $matchedTier = null,
        public array $allTiers = [],
        public array $warnings = [],
    ) {}

    /**
     * CHỨC NĂNG: Tạo nhanh DTO khi không tìm thấy bảng giá `DC-A3` phù hợp hoặc số tờ <= 0.
     * INPUT : string $materialKey, int $totalSheets, list<string> $warnings.
     * OUTPUT: SheetPriceQuoteDto (`found = false`). SIDE EFFECT: không.
     *
     * @param  list<string>  $warnings
     */
    public static function notFound(string $materialKey, int $totalSheets, array $warnings = []): self
    {
        return new self(
            found: false,
            productId: null,
            productVariantId: null,
            productName: null,
            variantName: null,
            sku: null,
            materialKey: $materialKey,
            unit: 'tờ',
            totalSheets: max(0, $totalSheets),
            unitPrice: 0.0,
            subtotal: 0.0,
            matchedTier: null,
            allTiers: [],
            warnings: $warnings,
        );
    }

    /**
     * CHỨC NĂNG: Xuất toàn bộ thuộc tính DTO sang mảng khóa snake_case nhất quán.
     * INPUT : không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'found'              => $this->found,
            'product_id'         => $this->productId,
            'product_variant_id' => $this->productVariantId,
            'product_name'       => $this->productName,
            'variant_name'       => $this->variantName,
            'sku'                => $this->sku,
            'material_key'       => $this->materialKey,
            'unit'               => $this->unit,
            'total_sheets'       => $this->totalSheets,
            'unit_price'         => $this->unitPrice,
            'subtotal'           => $this->subtotal,
            'matched_tier'       => $this->matchedTier,
            'all_tiers'          => $this->allTiers,
            'warnings'           => $this->warnings,
        ];
    }
}
