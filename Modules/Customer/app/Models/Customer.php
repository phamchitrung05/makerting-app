<?php

namespace Modules\Customer\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Modules\Customer\Database\Factories\CustomerFactory;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Eloquent Model cho bảng `customers`.
 * =====================================================================
 *
 * Ánh xạ 8 cột của bảng `customers`: `id`, `name`, `phone`, `address`,
 * `note`, `is_active`, `last_order`, `created_at`. Bảng không sử dụng cột
 * `updated_at` nên khai báo `UPDATED_AT = null`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - newFactory(): trỏ tới `CustomerFactory`.
 * - casts(): ép kiểu `is_active`, `last_order` và `created_at`.
 * - scopeSearch(): tìm kiếm nhanh theo `name`, `phone`, `address`, `note`.
 * - scopeActive(): lọc theo trạng thái `is_active`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Thuộc tính dòng bảng `customers`.
 * - OUTPUT: Model Eloquent chuẩn hóa cho API và Service Customer.
 * =====================================================================
 */
class Customer extends Model
{
    use HasFactory;

    /**
     * Bảng `customers` chỉ có `created_at`, không có `updated_at`.
     */
    public const UPDATED_AT = null;

    protected $table = 'customers';

    protected $fillable = [
        'name',
        'phone',
        'address',
        'note',
        'is_active',
        'last_order',
        'created_at',
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Liên kết model với `CustomerFactory` của module.
     * =====================================================================
     *
     * INPUT: không. OUTPUT: CustomerFactory. SIDE EFFECT: không.
     * =====================================================================
     */
    protected static function newFactory(): CustomerFactory
    {
        return CustomerFactory::new();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Ép kiểu dữ liệu cho các cột boolean và ngày giờ.
     * =====================================================================
     *
     * INPUT: không. OUTPUT: array<string, string>. SIDE EFFECT: không.
     * =====================================================================
     */
    protected function casts(): array
    {
        return [
            'is_active'  => 'boolean',
            'last_order' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lọc theo từ khóa trên tên, số điện thoại, địa chỉ, ghi chú.
     * =====================================================================
     *
     * INPUT: Builder $query, ?string $term.
     * OUTPUT: Builder.
     * SIDE EFFECT: không.
     * =====================================================================
     */
    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $keyword = trim((string) $term);
        if ($keyword === '') {
            return $query;
        }

        return $query->where(function (Builder $sub) use ($keyword) {
            $like = '%' . $keyword . '%';
            $sub->where('name', 'like', $like)
                ->orWhere('phone', 'like', $like)
                ->orWhere('address', 'like', $like)
                ->orWhere('note', 'like', $like);
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lọc khách hàng theo cờ hoạt động `is_active`.
     * =====================================================================
     *
     * INPUT: Builder $query, bool $active.
     * OUTPUT: Builder.
     * SIDE EFFECT: không.
     * =====================================================================
     */
    public function scopeActive(Builder $query, bool $active = true): Builder
    {
        return $query->where('is_active', $active);
    }
}
