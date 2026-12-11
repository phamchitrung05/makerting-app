<?php

namespace Modules\Product\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Factory sinh dữ liệu giả phục vụ test module Product.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - definition(): tạo 1 sản phẩm mẫu đầy đủ tên, SKU, mô tả, thông số, giá bán.
 * =====================================================================
 *
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    protected $model = Product::class;

    /**
     * CHỨC NĂNG: Định nghĩa thuộc tính mặc định khi tạo `Product` bằng Factory.
     * INPUT: không. OUTPUT: array<string, mixed>.
     */
    public function definition(): array
    {
        return [
            'name'               => 'Hộp giấy ' . $this->faker->words(3, true),
            'sku'                => 'PRD-' . Str::upper(Str::random(6)),
            'short_description'  => $this->faker->sentence(12),
            'description'        => $this->faker->paragraphs(2, true),
            'consultation_notes' => 'Báo giá chi tiết phụ thuộc kích thước, chất liệu giấy và số lượng đặt.',
            'specifications_json' => [
                ['label' => 'Chất liệu', 'value' => 'Giấy Ivory 350gsm'],
                ['label' => 'Kỹ thuật in', 'value' => 'In Offset 4 màu, cán màng mờ'],
            ],
            'price'            => $this->faker->numberBetween(2000, 50000),
            'compare_at_price' => null,
            'unit'             => 'hộp',
            'min_order_qty'    => 100,
            'stock_qty'        => null,
            'status'           => ProductStatus::Active->value,
            'is_featured'      => false,
            'sort_order'       => 0,
        ];
    }
}
