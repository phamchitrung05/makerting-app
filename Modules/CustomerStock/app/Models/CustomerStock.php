<?php

namespace Modules\CustomerStock\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Customer\Models\Customer;
use Modules\CustomerStock\Enums\CustomerStockStatus;
use Modules\Identity\Models\User;
use Modules\Order\Models\Order;
use Modules\Order\Models\OrderItem;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Eloquent Model cho bảng `customer_stocks` (lô hàng ký gửi).
 * =====================================================================
 *
 * Lưu trạng thái tồn kho theo từng dòng sản phẩm của đơn hàng ký gửi đã hoàn thành
 * (`order_item_id` unique), kèm quan hệ tới `Customer`, `Order` và sổ cái
 * `CustomerStockMovement`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - customer() / order() / movements() / creator() / updater(): quan hệ Eloquent.
 * - scopeSearch() / scopeStatus() / scopeForCustomer() / scopeForOrder() / scopeOnlyAvailable().
 * - statusEnum(): chuyển cột `status` sang Enum an toàn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Dữ liệu bảng `customer_stocks`.
 * - OUTPUT: Model `CustomerStock` phục vụ nghiệp vụ tồn kho & tra cứu API.
 * =====================================================================
 */
class CustomerStock extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'customer_stocks';

    protected $fillable = [
        'stock_code',
        'customer_id',
        'order_id',
        'order_item_id',
        'product_id',
        'product_variant_id',
        'product_name',
        'variant_name',
        'sku',
        'unit',
        'initial_qty',
        'delivered_qty',
        'remaining_qty',
        'status',
        'stocked_at',
        'last_dispatched_at',
        'depleted_at',
        'note',
        'created_by',
        'updated_by',
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Khai báo kiểu cast chuẩn cho số lượng, khóa ngoại và mốc thời gian.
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
            'customer_id'        => 'integer',
            'order_id'           => 'integer',
            'order_item_id'      => 'integer',
            'product_id'         => 'integer',
            'product_variant_id' => 'integer',
            'initial_qty'        => 'integer',
            'delivered_qty'      => 'integer',
            'remaining_qty'      => 'integer',
            'stocked_at'         => 'datetime',
            'last_dispatched_at' => 'datetime',
            'depleted_at'        => 'datetime',
            'created_by'         => 'integer',
            'updated_by'         => 'integer',
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Khách hàng sở hữu lô hàng ký gửi này.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: BelongsTo<Customer, CustomerStock>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đơn hàng nguồn đã sinh ra lô ký gửi này.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: BelongsTo<Order, CustomerStock>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Dòng sản phẩm gốc trên Đơn hàng (chứa đơn giá & ghi chú quy cách dịch vụ).
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: BelongsTo<OrderItem, CustomerStock>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Sổ cái biến động xuất/nhập/điều chỉnh của lô ký gửi (mới nhất trước).
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: HasMany<CustomerStockMovement, CustomerStock>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function movements(): HasMany
    {
        return $this->hasMany(CustomerStockMovement::class, 'customer_stock_id')
            ->orderByDesc('id');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nhân viên tạo/nhập kho ban đầu.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: BelongsTo<User, CustomerStock>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nhân viên cập nhật gần nhất.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: BelongsTo<User, CustomerStock>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tìm kiếm theo mã lô, sản phẩm, SKU, mã đơn hoặc tên/SĐT khách hàng.
     * =====================================================================
     *
     * INPUT: Builder $query, ?string $term.
     * OUTPUT: Builder.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $keyword = trim((string) $term);
        if ($keyword === '') {
            return $query;
        }

        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $keyword);
        $like = "%{$escaped}%";

        return $query->where(function (Builder $sub) use ($like): void {
            $sub->where('stock_code', 'like', $like)
                ->orWhere('product_name', 'like', $like)
                ->orWhere('variant_name', 'like', $like)
                ->orWhere('sku', 'like', $like);

            if (class_exists(Order::class)) {
                $sub->orWhereHas('order', static function (Builder $orderQuery) use ($like): void {
                    $orderQuery->where('order_code', 'like', $like);
                });
            }

            if (class_exists(Customer::class)) {
                $sub->orWhereHas('customer', static function (Builder $custQuery) use ($like): void {
                    $custQuery->where('name', 'like', $like)
                        ->orWhere('phone', 'like', $like);
                });
            }
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lọc theo trạng thái lô hàng ký gửi.
     * =====================================================================
     *
     * INPUT: Builder $query, ?string $status.
     * OUTPUT: Builder.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function scopeStatus(Builder $query, ?string $status): Builder
    {
        $clean = trim((string) $status);
        if ($clean === '' || $clean === 'all') {
            return $query;
        }

        return $query->where('status', $clean);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lọc các lô thuộc một khách hàng cụ thể.
     * =====================================================================
     *
     * INPUT: Builder $query, ?int $customerId.
     * OUTPUT: Builder.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function scopeForCustomer(Builder $query, ?int $customerId): Builder
    {
        if (! $customerId || $customerId <= 0) {
            return $query;
        }

        return $query->where('customer_id', $customerId);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lọc các lô phát sinh từ một đơn hàng cụ thể.
     * =====================================================================
     *
     * INPUT: Builder $query, ?int $orderId.
     * OUTPUT: Builder.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function scopeForOrder(Builder $query, ?int $orderId): Builder
    {
        if (! $orderId || $orderId <= 0) {
            return $query;
        }

        return $query->where('order_id', $orderId);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chỉ lấy các lô vẫn còn tồn khả dụng để xuất kho (`remaining_qty > 0`).
     * =====================================================================
     *
     * INPUT: Builder $query, bool $onlyAvailable.
     * OUTPUT: Builder.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function scopeOnlyAvailable(Builder $query, bool $onlyAvailable = true): Builder
    {
        if (! $onlyAvailable) {
            return $query;
        }

        return $query->where('remaining_qty', '>', 0)
            ->where('status', '!=', CustomerStockStatus::Cancelled->value);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Helper ánh xạ cột `status` sang `CustomerStockStatus` an toàn.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: CustomerStockStatus.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function statusEnum(): CustomerStockStatus
    {
        return CustomerStockStatus::tryFrom((string) $this->status) ?? CustomerStockStatus::InStock;
    }
}
