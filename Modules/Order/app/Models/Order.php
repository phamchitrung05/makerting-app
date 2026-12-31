<?php

namespace Modules\Order\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Customer\Models\Customer;
use Modules\Media\Models\MediaAssetUsage;
use Modules\Media\Traits\HasMediaSlots;
use Modules\Order\Database\Factories\OrderFactory;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderSource;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Enums\OrderType;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Eloquent Model cho bảng `orders` trong module Order.
 * =====================================================================
 *
 * Lưu thông tin đơn hàng tổng hợp, liên kết khách hàng, phân loại `order_type`,
 * tổng tiền, trạng thái xử lý & thanh toán và quan hệ 1-N `items()` tới `OrderItem`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - customer() / items() / customerNotices() / attachmentUsages(): quan hệ Eloquent của đơn hàng.
 * - scopeSearch() / scopeStatus() / scopePaymentStatus() / scopeSource() / scopeOrderType().
 * - statusEnum() / paymentStatusEnum() / sourceEnum() / orderTypeEnum(): ánh xạ enum an toàn.
 * =====================================================================
 */
class Order extends Model
{
    use HasFactory, HasMediaSlots, SoftDeletes;

    /** Ánh xạ alias -> tên slot đầy đủ cho `HasMediaSlots`. */
    protected array $mediaSlots = [
        'attachments' => 'order.attachments',
    ];

    protected $table = 'orders';

    /** Trạng thái các phiếu giao đang hiệu lực được nạp theo batch từ Contract (không lưu DB). */
    public ?array $resolvedShipmentStatuses = null;

    /** Tóm tắt thực thu thanh toán được nạp theo batch từ Payment Contract (không lưu DB). */
    public ?array $resolvedPaymentSummary = null;

    /** Tên phương thức vận chuyển được nạp theo batch từ Contract (không lưu DB). */
    public ?string $resolvedShippingMethodName = null;

    protected $fillable = [
        'order_code',
        'customer_id',
        'conversation_id',
        'status',
        'payment_status',
        'payment_method',
        'source',
        'order_type',
        'is_urgent',
        'delivery_type',
        'shipping_method',
        'shipping_method_id',
        'shipping_driver_id',
        'driver_name',
        'driver_phone',
        'driver_vehicle_plate',
        'shipping_tracking_code',
        'subtotal',
        'discount_amount',
        'shipping_fee',
        'service_fee',
        'total_amount',
        'paid_amount',
        'expected_delivery_at',
        'confirmed_at',
        'completed_at',
        'cancelled_at',
        'cancel_reason',
        'note',
        'internal_note',
        'created_by',
        'updated_by',
    ];

    /**
     * CHỨC NĂNG: Liên kết model với `OrderFactory`.
     * INPUT: không. OUTPUT: OrderFactory.
     */
    protected static function newFactory(): OrderFactory
    {
        return OrderFactory::new();
    }

    /**
     * CHỨC NĂNG: Khai báo kiểu cast chuẩn cho số tiền, khóa ngoại và mốc thời gian.
     * INPUT: không. OUTPUT: array<string, string>.
     */
    protected function casts(): array
    {
        return [
            'customer_id'          => 'integer',
            'conversation_id'      => 'integer',
            'shipping_method_id'   => 'integer',
            'shipping_driver_id'   => 'integer',
            'subtotal'             => 'float',
            'discount_amount'      => 'float',
            'shipping_fee'         => 'float',
            'service_fee'          => 'float',
            'total_amount'         => 'float',
            'paid_amount'          => 'float',
            'expected_delivery_at' => 'datetime',
            'confirmed_at'         => 'datetime',
            'completed_at'         => 'datetime',
            'cancelled_at'         => 'datetime',
            'created_by'           => 'integer',
            'updated_by'           => 'integer',
            'is_urgent'            => 'boolean',
        ];
    }

    /**
     * CHỨC NĂNG: Khách hàng sở hữu đơn hàng (N Order - 1 Customer).
     * INPUT: không. OUTPUT: BelongsTo<Customer, Order>.
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    /**
     * CHỨC NĂNG: Danh sách hạng mục sản phẩm trong đơn hàng.
     * INPUT: không. OUTPUT: HasMany<OrderItem, Order>.
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'order_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    /**
     * CHỨC NĂNG: Danh sách các tin thông báo trạng thái đơn hàng cho khách.
     * INPUT: không. OUTPUT: HasMany<OrderCustomerNotice, Order>.
     */
    public function customerNotices(): HasMany
    {
        return $this->hasMany(OrderCustomerNotice::class, 'order_id');
    }

    /**
     * CHỨC NĂNG: Tìm kiếm theo mã đơn, thông tin khách hàng liên kết hoặc sản phẩm trong đơn.
     * INPUT: Builder $query, ?string $term. OUTPUT: Builder.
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
            $sub->where('order_code', 'like', $like)
                ->orWhereHas('customer', static function (Builder $custQuery) use ($like): void {
                    $custQuery->where('name', 'like', $like)
                        ->orWhere('phone', 'like', $like)
                        ->orWhere('address', 'like', $like);
                })
                ->orWhereHas('items', static function (Builder $itemQuery) use ($like): void {
                    $itemQuery->where('product_name', 'like', $like)
                        ->orWhere('sku', 'like', $like);
                });
        });
    }

    /**
     * CHỨC NĂNG: Lọc theo trạng thái đơn hàng.
     * INPUT: Builder $query, ?string $status. OUTPUT: Builder.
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
     * CHỨC NĂNG: Lọc theo trạng thái thanh toán.
     * INPUT: Builder $query, ?string $paymentStatus. OUTPUT: Builder.
     */
    public function scopePaymentStatus(Builder $query, ?string $paymentStatus): Builder
    {
        $clean = trim((string) $paymentStatus);
        if ($clean === '' || $clean === 'all') {
            return $query;
        }

        return $query->where('payment_status', $clean);
    }

    /**
     * CHỨC NĂNG: Lọc theo nguồn đơn hàng.
     * INPUT: Builder $query, ?string $source. OUTPUT: Builder.
     */
    public function scopeSource(Builder $query, ?string $source): Builder
    {
        $clean = trim((string) $source);
        if ($clean === '' || $clean === 'all') {
            return $query;
        }

        return $query->where('source', $clean);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lọc theo loại đơn hàng (`one_time` | `consignment`).
     * =====================================================================
     *
     * INPUT: Builder $query, ?string $orderType.
     * OUTPUT: Builder.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function scopeOrderType(Builder $query, ?string $orderType): Builder
    {
        $clean = trim((string) $orderType);
        if ($clean === '' || $clean === 'all') {
            return $query;
        }

        return $query->where('order_type', $clean);
    }

    /**
     * CHỨC NĂNG: Helper đọc enum trạng thái đơn an toàn.
     * INPUT: không. OUTPUT: OrderStatus.
     */
    public function statusEnum(): OrderStatus
    {
        return OrderStatus::normalize($this->status);
    }

    /**
     * CHỨC NĂNG: Helper đọc enum trạng thái thanh toán an toàn.
     * INPUT: không. OUTPUT: OrderPaymentStatus.
     */
    public function paymentStatusEnum(): OrderPaymentStatus
    {
        return OrderPaymentStatus::tryFrom((string) $this->payment_status) ?? OrderPaymentStatus::Unpaid;
    }

    /**
     * CHỨC NĂNG: Helper đọc enum nguồn đơn an toàn.
     * INPUT: không. OUTPUT: OrderSource.
     */
    public function sourceEnum(): OrderSource
    {
        return OrderSource::tryFrom((string) $this->source) ?? OrderSource::Admin;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Helper đọc enum phân loại đơn (`one_time` | `consignment`) an toàn.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: OrderType.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function orderTypeEnum(): OrderType
    {
        return OrderType::tryFrom((string) $this->order_type) ?? OrderType::OneTime;
    }

    /**
     * CHỨC NĂNG: Liên kết 1-N tới danh sách tệp đính kèm đơn hàng (`order.attachments`).
     * INPUT: không. OUTPUT: MorphMany<MediaAssetUsage, Order>.
     */
    public function attachmentUsages(): MorphMany
    {
        return $this->morphMany(MediaAssetUsage::class, 'linkable')
            ->where('slot', 'order.attachments')
            ->orderBy('sort_order');
    }
}
