<?php

namespace Modules\Product\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Taxonomy\Traits\HasTaxonomy;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Eloquent Model cho bảng `product_services` (Loại hình dịch vụ).
 * =====================================================================
 *
 * Lưu danh mục các loại hình dịch vụ áp dụng cho sản phẩm (ví dụ: In ly 1 màu,
 * In lụa túi giấy...) gồm Tên dịch vụ (`name`), Tiền dịch vụ (`price` tính
 * theo số lượng sản phẩm) và Danh mục áp dụng thông qua trait `HasTaxonomy`
 * (`taxonomyScope = 'product'`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - casts(): ép kiểu số tiền, trạng thái kích hoạt và thứ tự sắp xếp.
 * - scopeSearch() / scopeActive() / scopeCategory(): các bộ lọc danh sách chuẩn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Thuộc tính bảng `product_services` và quan hệ morph `categories()`.
 * - OUTPUT: Model Eloquent hoàn chỉnh cho Controller/Service/Order Contract.
 * =====================================================================
 */
class ProductServiceItem extends Model
{
    use HasTaxonomy;
    use SoftDeletes;

    /** Scope phân loại mặc định trong `HasTaxonomy` (dùng chung danh mục sản phẩm). */
    protected string $taxonomyScope = 'product';

    protected $table = 'product_services';

    protected $fillable = [
        'name',
        'price',
        'is_active',
        'sort_order',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'price'      => 'float',
            'is_active'  => 'boolean',
            'sort_order' => 'integer',
            'created_by' => 'integer',
            'updated_by' => 'integer',
        ];
    }

    /** CHỨC NĂNG: Tìm nhanh dịch vụ theo tên. */
    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $clean = trim((string) $term);
        if ($clean === '') {
            return $query;
        }

        return $query->where('name', 'like', "%{$clean}%");
    }

    /** CHỨC NĂNG: Lọc theo trạng thái kích hoạt (`true`/`false`). */
    public function scopeActiveStatus(Builder $query, ?bool $isActive): Builder
    {
        if ($isActive === null) {
            return $query;
        }

        return $query->where('is_active', $isActive);
    }

    /** CHỨC NĂNG: Lọc các dịch vụ áp dụng cho một danh mục sản phẩm cụ thể. */
    public function scopeCategory(Builder $query, ?int $categoryId): Builder
    {
        if (! $categoryId) {
            return $query;
        }

        return $query->whereHas('categories', static function (Builder $q) use ($categoryId): void {
            $q->where('categories.id', $categoryId);
        });
    }
}
