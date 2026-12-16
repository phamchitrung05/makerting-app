<?php

namespace Modules\Payment\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Customer\Models\Customer;
use Modules\Identity\Models\User;
use Modules\Media\Models\MediaAssetUsage;
use Modules\Media\Traits\HasMediaSlots;
use Modules\Order\Models\Order;
use Modules\Payment\Enums\PaymentMethod;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Enums\PaymentTransactionType;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Eloquent Model cho bảng `payments` (lịch sử thu/hoàn tiền nhiều đợt).
 * =====================================================================
 *
 * Lưu thông tin từng giao dịch thanh toán / đặt cọc / hoàn tiền gắn với `Order`,
 * `Customer`, tùy chọn `shipment_id` (số nguyên không import chéo module `Shipping`)
 * và slot ảnh bill chuyển khoản `payment.receipts`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - order() / customer() / creator() / confirmer() / receiptUsages().
 * - scopeSearch() / scopeStatus() / scopeTransactionType() / scopeMethod().
 * - scopeForOrder() / scopeForCustomer() / scopeForShipment().
 * - typeEnum() / methodEnum() / statusEnum().
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Dữ liệu bảng `payments`.
 * - OUTPUT: Model `Payment`.
 * =====================================================================
 */
class Payment extends Model
{
    use HasFactory, HasMediaSlots, SoftDeletes;

    /** Ánh xạ alias -> tên slot đầy đủ cho `HasMediaSlots`. */
    protected array $mediaSlots = [
        'receipts' => 'payment.receipts',
    ];

    protected $table = 'payments';

    protected $fillable = [
        'payment_code',
        'order_id',
        'customer_id',
        'shipment_id',
        'transaction_type',
        'method',
        'amount',
        'status',
        'reference_code',
        'paid_at',
        'note',
        'created_by',
        'confirmed_by',
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Khai báo cast chuẩn cho số tiền, khóa ngoại và mốc thời gian.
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
            'order_id'     => 'integer',
            'customer_id'  => 'integer',
            'shipment_id'  => 'integer',
            'amount'       => 'float',
            'paid_at'      => 'datetime',
            'created_by'   => 'integer',
            'confirmed_by' => 'integer',
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đơn hàng gắn với giao dịch thu/hoàn tiền này.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: BelongsTo<Order, Payment>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Khách hàng thực hiện thanh toán / nhận hoàn tiền.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: BelongsTo<Customer, Payment>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nhân viên tạo phiếu thanh toán.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: BelongsTo<User, Payment>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nhân viên xác nhận đối soát giao dịch.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: BelongsTo<User, Payment>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Ảnh/tài liệu bill chuyển khoản & phiếu thu (`payment.receipts`).
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: MorphMany<MediaAssetUsage, Payment>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function receiptUsages(): MorphMany
    {
        return $this->morphMany(MediaAssetUsage::class, 'linkable')
            ->where('slot', 'payment.receipts')
            ->orderBy('sort_order');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tìm kiếm theo mã giao dịch, mã tham chiếu ngân hàng, mã đơn hoặc khách.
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
            $q->where('payment_code', 'like', $like)
                ->orWhere('reference_code', 'like', $like)
                ->orWhere('note', 'like', $like)
                ->orWhereHas('order', fn (Builder $oq) => $oq->where('order_code', 'like', $like))
                ->orWhereHas('customer', function (Builder $cq) use ($like) {
                    $cq->where('name', 'like', $like)->orWhere('phone', 'like', $like);
                });
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lọc theo trạng thái đối soát.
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
     * CHỨC NĂNG: Lọc theo loại giao dịch (`payment` | `refund`).
     * =====================================================================
     *
     * INPUT: Builder $query, ?string $transactionType.
     * OUTPUT: Builder.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function scopeTransactionType(Builder $query, ?string $transactionType): Builder
    {
        $clean = trim((string) $transactionType);
        if ($clean === '' || $clean === 'all') {
            return $query;
        }

        return $query->where('transaction_type', $clean);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lọc theo phương thức thanh toán.
     * =====================================================================
     *
     * INPUT: Builder $query, ?string $method.
     * OUTPUT: Builder.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function scopeMethod(Builder $query, ?string $method): Builder
    {
        $clean = trim((string) $method);
        if ($clean === '' || $clean === 'all') {
            return $query;
        }

        return $query->where('method', $clean);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lọc theo ID đơn hàng.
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

        return $query->where('order_id', $orderId);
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
     * CHỨC NĂNG: Lọc các giao dịch gắn với một đợt giao hàng cụ thể (`shipment_id`).
     * =====================================================================
     *
     * INPUT: Builder $query, ?int $shipmentId.
     * OUTPUT: Builder.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function scopeForShipment(Builder $query, ?int $shipmentId): Builder
    {
        if (! $shipmentId) {
            return $query;
        }

        return $query->where('shipment_id', $shipmentId);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đọc enum loại giao dịch an toàn.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: PaymentTransactionType.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function typeEnum(): PaymentTransactionType
    {
        return PaymentTransactionType::tryFrom((string) $this->transaction_type) ?? PaymentTransactionType::Payment;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đọc enum phương thức thanh toán an toàn.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: PaymentMethod.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function methodEnum(): PaymentMethod
    {
        return PaymentMethod::tryFrom((string) $this->method) ?? PaymentMethod::BankTransfer;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đọc enum trạng thái giao dịch an toàn.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: PaymentStatus.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function statusEnum(): PaymentStatus
    {
        return PaymentStatus::tryFrom((string) $this->status) ?? PaymentStatus::Confirmed;
    }
}
