<?php

namespace Modules\Shipping\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Customer\Models\Customer;
use Modules\Identity\Models\User;
use Modules\Media\Models\MediaAssetUsage;
use Modules\Media\Traits\HasMediaSlots;
use Modules\Order\Models\Order;
use Modules\Shipping\Enums\ShipmentStatus;
use Modules\Shipping\Enums\ShipmentType;
use Modules\Shipping\Enums\ShippingMethod;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Eloquent Model cho bảng `shipments` (phiếu xuất/giao hàng theo đợt).
 * =====================================================================
 *
 * Quản lý thông tin chuyến giao hàng, cờ `is_stock_deducted`, quan hệ tới
 * `Customer`, `Order`, danh sách dòng hàng `ShipmentItem` và slot ảnh bằng chứng
 * giao/kiện hàng (`shipping.proofs`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - customer() / order() / items() / creator() / updater() / proofUsages().
 * - scopeSearch() / scopeStatus() / scopeShipmentType() / scopeShippingMethod().
 * - scopeForCustomer() / scopeForOrder() / scopeForCustomerStock().
 * - statusEnum() / typeEnum() / methodEnum().
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Dữ liệu bảng `shipments`.
 * - OUTPUT: Model `Shipment` phục vụ service, API và Media slot.
 * =====================================================================
 */
class Shipment extends Model
{
    use HasFactory, HasMediaSlots, SoftDeletes;

    /** Ánh xạ alias -> tên slot đầy đủ cho `HasMediaSlots`. */
    protected array $mediaSlots = [
        'proofs' => 'shipping.proofs',
    ];

    protected $table = 'shipments';

    protected $fillable = [
        'shipment_code',
        'shipment_type',
        'customer_id',
        'order_id',
        'shipping_method',
        'shipping_method_id',
        'shipping_driver_id',
        'driver_name',
        'driver_phone',
        'driver_vehicle_plate',
        'carrier_name',
        'tracking_code',
        'recipient_name',
        'recipient_phone',
        'shipping_address',
        'shipping_fee',
        'status',
        'is_stock_deducted',
        'expected_at',
        'dispatched_at',
        'delivered_at',
        'returned_at',
        'cancelled_at',
        'note',
        'created_by',
        'updated_by',
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Khai báo kiểu cast chuẩn cho cước phí, cờ kho và mốc thời gian.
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
            'shipping_method_id' => 'integer',
            'shipping_driver_id' => 'integer',
            'shipping_fee'       => 'float',
            'is_stock_deducted' => 'boolean',
            'expected_at'       => 'datetime',
            'dispatched_at'     => 'datetime',
            'delivered_at'      => 'datetime',
            'returned_at'       => 'datetime',
            'cancelled_at'      => 'datetime',
            'created_by'        => 'integer',
            'updated_by'        => 'integer',
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Khách hàng nhận đợt hàng này.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: BelongsTo<Customer, Shipment>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đơn hàng chính gắn với phiếu giao (nullable nếu gộp nhiều lô).
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: BelongsTo<Order, Shipment>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cấu hình phương thức vận chuyển gắn với phiếu giao.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: BelongsTo<ShippingMethodConfig, Shipment>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function shippingMethodConfig(): BelongsTo
    {
        return $this->belongsTo(ShippingMethodConfig::class, 'shipping_method_id');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tài xế / nhà xe đảm nhận chuyến giao hàng này.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: BelongsTo<ShippingDriver, Shipment>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(ShippingDriver::class, 'shipping_driver_id');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Danh sách dòng hàng xuất/giao trong phiếu này.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: HasMany<ShipmentItem, Shipment>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function items(): HasMany
    {
        return $this->hasMany(ShipmentItem::class, 'shipment_id')->orderBy('id');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nhân viên tạo phiếu giao hàng.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: BelongsTo<User, Shipment>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nhân viên cập nhật phiếu gần nhất.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: BelongsTo<User, Shipment>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Ảnh/chứng từ bằng chứng xuất kho & giao hàng (`shipping.proofs`).
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: MorphMany<MediaAssetUsage, Shipment>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function proofUsages(): MorphMany
    {
        return $this->morphMany(MediaAssetUsage::class, 'linkable')
            ->where('slot', 'shipping.proofs')
            ->orderBy('sort_order');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tìm kiếm phiếu theo mã phiếu, vận đơn, người nhận, ĐT hoặc khách hàng.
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

        $like = "%{$clean}%";

        return $query->where(function (Builder $q) use ($like) {
            $q->where('shipment_code', 'like', $like)
                ->orWhere('tracking_code', 'like', $like)
                ->orWhere('carrier_name', 'like', $like)
                ->orWhere('driver_name', 'like', $like)
                ->orWhere('driver_phone', 'like', $like)
                ->orWhere('driver_vehicle_plate', 'like', $like)
                ->orWhere('recipient_name', 'like', $like)
                ->orWhere('recipient_phone', 'like', $like)
                ->orWhereHas('customer', function (Builder $cq) use ($like) {
                    $cq->where('name', 'like', $like)->orWhere('phone', 'like', $like);
                })
                ->orWhereHas('items', function (Builder $iq) use ($like) {
                    $iq->where('product_name', 'like', $like)->orWhere('sku', 'like', $like);
                });
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lọc phiếu theo trạng thái.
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
     * CHỨC NĂNG: Lọc theo loại phiếu giao (`consignment_dispatch` | `direct_order`).
     * =====================================================================
     *
     * INPUT: Builder $query, ?string $shipmentType.
     * OUTPUT: Builder.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function scopeShipmentType(Builder $query, ?string $shipmentType): Builder
    {
        $clean = trim((string) $shipmentType);
        if ($clean === '' || $clean === 'all') {
            return $query;
        }

        return $query->where('shipment_type', $clean);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lọc theo hình thức vận chuyển.
     * =====================================================================
     *
     * INPUT: Builder $query, ?string $shippingMethod.
     * OUTPUT: Builder.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function scopeShippingMethod(Builder $query, ?string $shippingMethod): Builder
    {
        $clean = trim((string) $shippingMethod);
        if ($clean === '' || $clean === 'all') {
            return $query;
        }

        return $query->where('shipping_method', $clean);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lọc theo ID khách hàng.
     * =====================================================================
     *
     * INPUT: Builder $query, ?int $customerId.
     * OUTPUT: Builder.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function scopeForCustomer(Builder $query, ?int $customerId): Builder
    {
        if (! $customerId) {
            return $query;
        }

        return $query->where('customer_id', $customerId);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lọc theo ID đơn hàng (khớp header `shipments.order_id` hoặc `shipment_items.order_id`).
     * =====================================================================
     *
     * INPUT: Builder $query, ?int $orderId.
     * OUTPUT: Builder.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function scopeForOrder(Builder $query, ?int $orderId): Builder
    {
        if (! $orderId) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($orderId) {
            $q->where('order_id', $orderId)
                ->orWhereHas('items', fn (Builder $iq) => $iq->where('order_id', $orderId));
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lọc các phiếu giao có xuất hàng từ một lô `CustomerStock` cụ thể.
     * =====================================================================
     *
     * INPUT: Builder $query, ?int $customerStockId.
     * OUTPUT: Builder.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function scopeForCustomerStock(Builder $query, ?int $customerStockId): Builder
    {
        if (! $customerStockId) {
            return $query;
        }

        return $query->whereHas('items', function (Builder $iq) use ($customerStockId) {
            $iq->where('customer_stock_id', $customerStockId);
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Ánh xạ an toàn cột `status` sang `ShipmentStatus`.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: ShipmentStatus.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function statusEnum(): ShipmentStatus
    {
        return ShipmentStatus::tryFrom((string) $this->status) ?? ShipmentStatus::Pending;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Ánh xạ an toàn cột `shipment_type` sang `ShipmentType`.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: ShipmentType.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function typeEnum(): ShipmentType
    {
        return ShipmentType::tryFrom((string) $this->shipment_type) ?? ShipmentType::ConsignmentDispatch;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Ánh xạ an toàn cột `shipping_method` sang `ShippingMethod`.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: ShippingMethod.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function methodEnum(): ShippingMethod
    {
        return ShippingMethod::tryFrom((string) $this->shipping_method) ?? ShippingMethod::LocalCourier;
    }
}
