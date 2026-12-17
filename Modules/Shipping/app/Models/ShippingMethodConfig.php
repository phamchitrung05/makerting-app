<?php

namespace Modules\Shipping\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Identity\Models\User;
use Modules\Shipping\Enums\ShippingMethod;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Eloquent Model cho bảng `shipping_methods` (danh mục phương thức vận chuyển).
 * =====================================================================
 *
 * Lưu cấu hình động các hình thức giao nhận của xưởng (chuyển phát nhanh,
 * xe máy nội thành, chành xe cụ thể, khách tự lấy...) thay cho danh sách tĩnh.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - drivers() / shipments() / creator() / updater().
 * - scopeActive() / scopeSearch() / scopeGroupType().
 * - groupEnum().
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Dữ liệu bảng `shipping_methods`.
 * - OUTPUT: Model `ShippingMethodConfig` phục vụ danh mục, Order và Shipping.
 * =====================================================================
 */
class ShippingMethodConfig extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'shipping_methods';

    protected $fillable = [
        'code',
        'name',
        'group_type',
        'default_fee',
        'requires_driver',
        'note',
        'is_active',
        'sort_order',
        'created_by',
        'updated_by',
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Khai báo kiểu cast chuẩn cho phí mặc định, cờ kích hoạt và thứ tự.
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
            'default_fee'     => 'float',
            'requires_driver' => 'boolean',
            'is_active'       => 'boolean',
            'sort_order'      => 'integer',
            'created_by'      => 'integer',
            'updated_by'      => 'integer',
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Danh sách tài xế / nhà xe gắn với phương thức vận chuyển này.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: HasMany<ShippingDriver, ShippingMethodConfig>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function drivers(): HasMany
    {
        return $this->hasMany(ShippingDriver::class, 'shipping_method_id')->orderBy('name');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Danh sách phiếu giao hàng sử dụng phương thức này.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: HasMany<Shipment, ShippingMethodConfig>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class, 'shipping_method_id')->orderByDesc('id');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nhân viên tạo cấu hình phương thức.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: BelongsTo<User, ShippingMethodConfig>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nhân viên cập nhật cấu hình phương thức gần nhất.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: BelongsTo<User, ShippingMethodConfig>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lọc phương thức theo trạng thái kích hoạt.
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
     * CHỨC NĂNG: Tìm kiếm phương thức theo mã, tên hiển thị hoặc ghi chú.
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
            $sub->where('code', 'like', $like)
                ->orWhere('name', 'like', $like)
                ->orWhere('note', 'like', $like);
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lọc theo nhóm hình thức vận chuyển nền (`group_type`).
     * =====================================================================
     *
     * INPUT: Builder $query, ?string $groupType.
     * OUTPUT: Builder.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function scopeGroupType(Builder $query, ?string $groupType): Builder
    {
        $clean = trim((string) $groupType);
        if ($clean === '' || $clean === 'all') {
            return $query;
        }

        return $query->where('group_type', $clean);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Ánh xạ `group_type` sang Enum `ShippingMethod` để lấy màu và icon.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: ShippingMethod.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function groupEnum(): ShippingMethod
    {
        return ShippingMethod::tryFrom((string) $this->group_type) ?? ShippingMethod::LocalCourier;
    }
}
