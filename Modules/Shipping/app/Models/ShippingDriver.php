<?php

namespace Modules\Shipping\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Identity\Models\User;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Eloquent Model cho bảng `shipping_drivers` (danh mục tài xế / nhà xe).
 * =====================================================================
 *
 * Lưu hồ sơ tài xế, shipper hoặc chành xe thường xuyên phục vụ giao hàng,
 * hỗ trợ gắn phương thức mặc định và cấp snapshot cho `Order` / `Shipment`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - shippingMethod() / shipments() / creator() / updater().
 * - scopeActive() / scopeSearch() / scopeForMethod().
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Dữ liệu bảng `shipping_drivers`.
 * - OUTPUT: Model `ShippingDriver` phục vụ danh mục và tạo snapshot chứng từ.
 * =====================================================================
 */
class ShippingDriver extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'shipping_drivers';

    protected $fillable = [
        'shipping_method_id',
        'name',
        'phone',
        'vehicle_plate',
        'vehicle_type',
        'note',
        'is_active',
        'created_by',
        'updated_by',
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Khai báo kiểu cast chuẩn cho khóa ngoại và trạng thái hoạt động.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: array<string, string>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    protected function casts(): array
    {
        return [
            'shipping_method_id' => 'integer',
            'is_active'          => 'boolean',
            'created_by'         => 'integer',
            'updated_by'         => 'integer',
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Phương thức vận chuyển mà tài xế / nhà xe này thường chạy.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: BelongsTo<ShippingMethodConfig, ShippingDriver>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function shippingMethod(): BelongsTo
    {
        return $this->belongsTo(ShippingMethodConfig::class, 'shipping_method_id');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Các phiếu giao hàng đã gán cho tài xế / nhà xe này.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: HasMany<Shipment, ShippingDriver>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class, 'shipping_driver_id')->orderByDesc('id');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nhân viên tạo hồ sơ tài xế.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: BelongsTo<User, ShippingDriver>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nhân viên cập nhật hồ sơ tài xế gần nhất.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: BelongsTo<User, ShippingDriver>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lọc tài xế theo trạng thái hoạt động.
     * =====================================================================
     *
     * INPUT: Builder $query, ?bool $activeOnly.
     * OUTPUT: Builder.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function scopeActive(Builder $query, ?bool $activeOnly = true): Builder
    {
        if ($activeOnly === null) {
            return $query;
        }

        return $query->where('is_active', $activeOnly);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tìm kiếm tài xế theo tên, SĐT, biển số hoặc loại xe.
     * =====================================================================
     *
     * INPUT: Builder $query, ?string $keyword.
     * OUTPUT: Builder.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function scopeSearch(Builder $query, ?string $keyword): Builder
    {
        $clean = trim((string) $keyword);
        if ($clean === '') {
            return $query;
        }

        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $clean);
        $like = "%{$escaped}%";

        return $query->where(function (Builder $sub) use ($like): void {
            $sub->where('name', 'like', $like)
                ->orWhere('phone', 'like', $like)
                ->orWhere('vehicle_plate', 'like', $like)
                ->orWhere('vehicle_type', 'like', $like);
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lọc danh sách tài xế theo phương thức vận chuyển.
     * =====================================================================
     *
     * INPUT: Builder $query, ?int $shippingMethodId.
     * OUTPUT: Builder.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function scopeForMethod(Builder $query, ?int $shippingMethodId): Builder
    {
        if (! $shippingMethodId || $shippingMethodId <= 0) {
            return $query;
        }

        return $query->where('shipping_method_id', $shippingMethodId);
    }
}
