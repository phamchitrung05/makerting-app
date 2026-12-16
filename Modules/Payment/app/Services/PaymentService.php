<?php

namespace Modules\Payment\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Contracts\CodeSequenceServiceContract;
use Modules\Core\Services\CodeSequenceService;
use Modules\Customer\Models\Customer;
use Modules\Media\Contracts\MediaUsageServiceContract;
use Modules\Media\Models\MediaAssetUsage;
use Modules\Order\Models\Order;
use Modules\Payment\Enums\PaymentMethod;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Enums\PaymentTransactionType;
use Modules\Payment\Models\Payment;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service điều phối toàn bộ nghiệp vụ Thanh toán & Hoàn tiền (`Payment`).
 * =====================================================================
 *
 * Quản lý CRUD phiếu thu/chi, đối soát trạng thái (`pending`/`confirmed`/`cancelled`),
 * đính kèm ảnh bill chuyển khoản (`payment.receipts`), liên kết tùy chọn tới đợt giao
 * (`shipment_id` dạng số nguyên) và tự động kích hoạt `PaymentSyncService` để giữ
 * `orders.paid_amount` + `orders.payment_status` luôn khớp sổ cái.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - options() / paginate() / summaryCounts() / findDetail() / lookupShipmentMap().
 * - create() / update() / updateStatus() / delete().
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Dữ liệu HTTP đã validate từ `PaymentController`.
 * - OUTPUT: Model `Payment` hoặc dữ liệu phân trang kèm KPI.
 * =====================================================================
 */
class PaymentService
{
    public function __construct(
        private readonly PaymentSyncService $paymentSyncService,
        private readonly ?CodeSequenceServiceContract $sequenceService = null,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả cấu hình tùy chọn dropdown cho giao diện `Payment`.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: array<string, mixed>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function options(): array
    {
        return [
            'transaction_types' => PaymentTransactionType::toOptions(),
            'methods'           => PaymentMethod::toOptions(),
            'statuses'          => PaymentStatus::toOptions(),
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Truy vấn danh sách giao dịch thanh toán có phân trang & bộ lọc.
     * =====================================================================
     *
     * INPUT: array $filters, int $perPage, string $sortBy, string $sortDesc.
     * OUTPUT: LengthAwarePaginator.
     * SIDE EFFECT: Chỉ đọc DB.
     * =====================================================================
     */
    public function paginate(
        array $filters,
        int $perPage = 15,
        string $sortBy = 'id',
        string $sortDesc = 'desc',
    ): LengthAwarePaginator {
        $query = Payment::query()
            ->with($this->detailRelations(false))
            ->search($filters['q'] ?? null)
            ->status($filters['status'] ?? null)
            ->transactionType($filters['transaction_type'] ?? null)
            ->method($filters['method'] ?? null)
            ->forOrder(isset($filters['order_id']) ? (int) $filters['order_id'] : null)
            ->forCustomer(isset($filters['customer_id']) ? (int) $filters['customer_id'] : null)
            ->forShipment(isset($filters['shipment_id']) ? (int) $filters['shipment_id'] : null);

        $dir = strtolower($sortDesc) === 'asc' ? 'asc' : 'desc';
        if ($sortBy === 'customer_name') {
            $query->orderBy(
                Customer::query()->select('name')->whereColumn('customers.id', 'payments.customer_id')->limit(1),
                $dir,
            );
        } else {
            $query->orderBy($sortBy, $dir);
        }

        return $query->paginate(max(1, min($perPage, 100)));
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thống kê KPI thu/chi theo trạng thái và dòng tiền thực nhận.
     * =====================================================================
     *
     * INPUT: array $scopeFilters (`order_id`, `customer_id`, `shipment_id`).
     * OUTPUT: array<string, int|float>.
     * SIDE EFFECT: Chỉ đọc DB.
     * =====================================================================
     */
    public function summaryCounts(array $scopeFilters = []): array
    {
        $base = Payment::query()
            ->forOrder(isset($scopeFilters['order_id']) ? (int) $scopeFilters['order_id'] : null)
            ->forCustomer(isset($scopeFilters['customer_id']) ? (int) $scopeFilters['customer_id'] : null)
            ->forShipment(isset($scopeFilters['shipment_id']) ? (int) $scopeFilters['shipment_id'] : null);

        $row = (clone $base)
            ->selectRaw('COUNT(*) as total_all')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as pending_count', [PaymentStatus::Pending->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as confirmed_count', [PaymentStatus::Confirmed->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as cancelled_count', [PaymentStatus::Cancelled->value])
            ->selectRaw(
                'SUM(CASE WHEN status = ? AND transaction_type = ? THEN amount ELSE 0 END) as confirmed_in',
                [PaymentStatus::Confirmed->value, PaymentTransactionType::Payment->value],
            )
            ->selectRaw(
                'SUM(CASE WHEN status = ? AND transaction_type = ? THEN amount ELSE 0 END) as confirmed_refund',
                [PaymentStatus::Confirmed->value, PaymentTransactionType::Refund->value],
            )
            ->selectRaw(
                'SUM(CASE WHEN status = ? AND transaction_type = ? THEN amount ELSE 0 END) as pending_in',
                [PaymentStatus::Pending->value, PaymentTransactionType::Payment->value],
            )
            ->first();

        $confirmedIn = round((float) ($row?->confirmed_in ?? 0), 2);
        $confirmedRefund = round((float) ($row?->confirmed_refund ?? 0), 2);

        return [
            'all'                      => (int) ($row?->total_all ?? 0),
            'pending'                  => (int) ($row?->pending_count ?? 0),
            'confirmed'                => (int) ($row?->confirmed_count ?? 0),
            'cancelled'                => (int) ($row?->cancelled_count ?? 0),
            'total_confirmed_payment'  => $confirmedIn,
            'total_confirmed_refund'   => $confirmedRefund,
            'net_collected'            => round(max(0.0, $confirmedIn - $confirmedRefund), 2),
            'pending_amount'           => round((float) ($row?->pending_in ?? 0), 2),
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy bản đồ `shipment_id => shipment_code` an toàn không import chéo module.
     * =====================================================================
     *
     * INPUT: array<int, int> $shipmentIds.
     * OUTPUT: array<int, string>.
     * SIDE EFFECT: Đọc nhẹ bảng `shipments` nếu module `Shipping` đã cài đặt.
     * =====================================================================
     */
    public function lookupShipmentMap(array $shipmentIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $shipmentIds), fn (int $id) => $id > 0)));
        if ($ids === [] || ! Schema::hasTable('shipments')) {
            return [];
        }

        return DB::table('shipments')
            ->whereIn('id', $ids)
            ->pluck('shipment_code', 'id')
            ->mapWithKeys(fn ($code, $id) => [(int) $id => (string) $code])
            ->all();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tải chi tiết một giao dịch thanh toán kèm quan hệ & bill.
     * =====================================================================
     *
     * INPUT: Payment|int $payment.
     * OUTPUT: Payment.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function findDetail(Payment|int $payment): Payment
    {
        $id = $payment instanceof Payment ? $payment->id : $payment;

        return Payment::query()->with($this->detailRelations(true))->findOrFail($id);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo mới giao dịch thu/hoàn tiền và tự đồng bộ công nợ đơn hàng.
     * =====================================================================
     *
     * INPUT: array $data, ?int $userId.
     * OUTPUT: Payment (đã eager-load quan hệ chi tiết).
     * SIDE EFFECT: Ghi `payments`, `media_asset_usages` và cập nhật `orders.paid_amount` + `payment_status`.
     * EXCEPTION/TRANSACTION: Ném `ValidationException` (422) nếu `shipment_id` không tồn tại
     * hoặc hoàn tiền vượt quá số đã thanh toán xác nhận.
     * =====================================================================
     */
    public function create(array $data, ?int $userId = null): Payment
    {
        return DB::transaction(function () use ($data, $userId): Payment {
            /** @var Order $order */
            $order = Order::query()->lockForUpdate()->findOrFail((int) $data['order_id']);

            $type = PaymentTransactionType::from((string) ($data['transaction_type'] ?? PaymentTransactionType::Payment->value));
            $method = PaymentMethod::from((string) ($data['method'] ?? PaymentMethod::BankTransfer->value));
            $status = PaymentStatus::from((string) ($data['status'] ?? PaymentStatus::Confirmed->value));
            $amount = round((float) $data['amount'], 2);

            $customerId = ! empty($data['customer_id'])
                ? (int) $data['customer_id']
                : ($order->customer_id ? (int) $order->customer_id : null);

            $shipmentId = ! empty($data['shipment_id']) ? (int) $data['shipment_id'] : null;
            $this->assertValidShipmentReference($shipmentId);

            if ($type === PaymentTransactionType::Refund && $status === PaymentStatus::Confirmed) {
                $this->assertRefundWithinPaidBalance($order, $amount);
            }

            $code = $this->resolvePaymentCode($data['payment_code'] ?? null);
            $paidAt = ! empty($data['paid_at'])
                ? Carbon::parse((string) $data['paid_at'])
                : ($status === PaymentStatus::Confirmed ? now() : null);

            /** @var Payment $payment */
            $payment = Payment::query()->create([
                'payment_code'     => $code,
                'order_id'         => $order->id,
                'customer_id'      => $customerId,
                'shipment_id'      => $shipmentId,
                'transaction_type' => $type->value,
                'method'           => $method->value,
                'amount'           => $amount,
                'status'           => $status->value,
                'reference_code'   => $this->nullableTrim($data['reference_code'] ?? null),
                'paid_at'          => $paidAt,
                'note'             => $this->nullableTrim($data['note'] ?? null),
                'created_by'       => $userId,
                'confirmed_by'     => $status === PaymentStatus::Confirmed ? $userId : null,
            ]);

            $this->syncReceipts($payment, $data);
            $this->paymentSyncService->syncOrderPaymentSummary($order);

            return $this->findDetail($payment->id);
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cập nhật giao dịch thanh toán và đồng bộ lại công nợ đơn hàng.
     * =====================================================================
     *
     * INPUT: Payment $payment, array $data, ?int $userId.
     * OUTPUT: Payment.
     * SIDE EFFECT: Cập nhật `payments`, `media_asset_usages` và tính lại công nợ cho `Order`.
     * =====================================================================
     */
    public function update(Payment $payment, array $data, ?int $userId = null): Payment
    {
        return DB::transaction(function () use ($payment, $data, $userId): Payment {
            /** @var Payment $locked */
            $locked = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            $previousOrderId = (int) $locked->order_id;
            $nextOrderId = ! empty($data['order_id']) ? (int) $data['order_id'] : $previousOrderId;

            /** @var Order $order */
            $order = Order::query()->lockForUpdate()->findOrFail($nextOrderId);

            $nextType = PaymentTransactionType::from((string) ($data['transaction_type'] ?? $locked->transaction_type));
            $nextMethod = PaymentMethod::from((string) ($data['method'] ?? $locked->method));
            $nextStatus = PaymentStatus::from((string) ($data['status'] ?? $locked->status));
            $nextAmount = array_key_exists('amount', $data) ? round((float) $data['amount'], 2) : (float) $locked->amount;

            $shipmentId = array_key_exists('shipment_id', $data)
                ? (! empty($data['shipment_id']) ? (int) $data['shipment_id'] : null)
                : $locked->shipment_id;
            $this->assertValidShipmentReference($shipmentId);

            if ($nextType === PaymentTransactionType::Refund && $nextStatus === PaymentStatus::Confirmed) {
                $this->assertRefundWithinPaidBalance($order, $nextAmount, (int) $locked->id);
            }

            $customerId = array_key_exists('customer_id', $data)
                ? (! empty($data['customer_id']) ? (int) $data['customer_id'] : null)
                : ($locked->customer_id ?? $order->customer_id);

            $paidAt = $locked->paid_at;
            if (array_key_exists('paid_at', $data)) {
                $paidAt = ! empty($data['paid_at']) ? Carbon::parse((string) $data['paid_at']) : null;
            } elseif ($nextStatus === PaymentStatus::Confirmed && $paidAt === null) {
                $paidAt = now();
            }

            $confirmedBy = $locked->confirmed_by;
            if ($nextStatus === PaymentStatus::Confirmed && $confirmedBy === null) {
                $confirmedBy = $userId;
            }

            $locked->update([
                'order_id'         => $nextOrderId,
                'customer_id'      => $customerId,
                'shipment_id'      => $shipmentId,
                'transaction_type' => $nextType->value,
                'method'           => $nextMethod->value,
                'amount'           => $nextAmount,
                'status'           => $nextStatus->value,
                'reference_code'   => array_key_exists('reference_code', $data) ? $this->nullableTrim($data['reference_code']) : $locked->reference_code,
                'paid_at'          => $paidAt,
                'note'             => array_key_exists('note', $data) ? $this->nullableTrim($data['note']) : $locked->note,
                'confirmed_by'     => $confirmedBy,
            ]);

            $this->syncReceipts($locked, $data);

            $this->paymentSyncService->syncOrderPaymentSummary($order);
            if ($previousOrderId !== $nextOrderId) {
                $this->paymentSyncService->syncOrderById($previousOrderId);
            }

            return $this->findDetail($locked->id);
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuyển nhanh trạng thái đối soát giao dịch (`pending`/`confirmed`/`cancelled`).
     * =====================================================================
     *
     * INPUT: Payment $payment, string $status, ?int $userId, ?string $note.
     * OUTPUT: Payment.
     * SIDE EFFECT: Cập nhật trạng thái, `paid_at`/`confirmed_by` và đồng bộ công nợ `Order`.
     * =====================================================================
     */
    public function updateStatus(Payment $payment, string $status, ?int $userId = null, ?string $note = null): Payment
    {
        $payload = ['status' => $status];
        if ($note !== null) {
            $payload['note'] = $note;
        }

        return $this->update($payment, $payload, $userId);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa mềm giao dịch thanh toán và tính lại công nợ đơn hàng ngay lập tức.
     * =====================================================================
     *
     * INPUT: Payment $payment.
     * OUTPUT: void.
     * SIDE EFFECT: Soft delete `Payment` và gọi `PaymentSyncService::syncOrderById()`.
     * =====================================================================
     */
    public function delete(Payment $payment): void
    {
        DB::transaction(function () use ($payment): void {
            /** @var Payment $locked */
            $locked = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            $orderId = (int) $locked->order_id;
            $locked->delete();

            $this->paymentSyncService->syncOrderById($orderId);
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra `shipment_id` (nếu có) có tồn tại hợp lệ trong bảng `shipments`.
     * =====================================================================
     *
     * INPUT: ?int $shipmentId.
     * OUTPUT: void.
     * SIDE EFFECT: Không có; ném `ValidationException` (422) nếu ID đợt giao không hợp lệ.
     * =====================================================================
     */
    private function assertValidShipmentReference(?int $shipmentId): void
    {
        if ($shipmentId === null) {
            return;
        }

        if (! Schema::hasTable('shipments')) {
            throw ValidationException::withMessages([
                'shipment_id' => ['Module Vận chuyển chưa được kích hoạt nên chưa thể liên kết đợt giao.'],
            ]);
        }

        $exists = DB::table('shipments')
            ->where('id', $shipmentId)
            ->whereNull('deleted_at')
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages([
                'shipment_id' => ['Đợt giao hàng được chọn không tồn tại hoặc đã bị xóa.'],
            ]);
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chặn hoàn tiền vượt quá tổng thực thu đã xác nhận của đơn hàng.
     * =====================================================================
     *
     * INPUT: Order $order, float $refundAmount, ?int $excludePaymentId.
     * OUTPUT: void.
     * SIDE EFFECT: Ném `ValidationException` (422) nếu `refundAmount` vượt số đã thu.
     * =====================================================================
     */
    private function assertRefundWithinPaidBalance(Order $order, float $refundAmount, ?int $excludePaymentId = null): void
    {
        $query = Payment::query()
            ->where('order_id', $order->id)
            ->where('status', PaymentStatus::Confirmed->value);

        if ($excludePaymentId !== null) {
            $query->where('id', '!=', $excludePaymentId);
        }

        $confirmedRows = $query->get(['transaction_type', 'amount']);
        $paidIn = (float) $confirmedRows
            ->where('transaction_type', PaymentTransactionType::Payment->value)
            ->sum('amount');
        $refundOut = (float) $confirmedRows
            ->where('transaction_type', PaymentTransactionType::Refund->value)
            ->sum('amount');

        $netAvailable = round(max(0.0, $paidIn - $refundOut), 2);
        if ($refundAmount > $netAvailable) {
            throw ValidationException::withMessages([
                'amount' => [
                    'Số tiền hoàn (' . number_format($refundAmount, 0, ',', '.')
                    . ' ₫) vượt quá số tiền đã thu xác nhận còn lại (' . number_format($netAvailable, 0, ',', '.') . ' ₫).',
                ],
            ]);
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Sinh mã giao dịch thanh toán duy nhất dạng `PAY-DDMMYY-001` qua bảng `code_sequences`.
     * =====================================================================
     *
     * INPUT: ?string $requestedCode.
     * OUTPUT: string.
     * SIDE EFFECT: Cấp phát số thứ tự tăng dần theo ngày (`scope = 'payment_code'`).
     * =====================================================================
     */
    private function resolvePaymentCode(?string $requestedCode): string
    {
        $clean = strtoupper(trim((string) $requestedCode));
        if ($clean !== '') {
            return $clean;
        }

        $prefix = 'PAY-' . now()->format('dmy') . '-';
        $sequence = $this->resolveSequenceService();

        if ($sequence !== null) {
            do {
                $candidate = $sequence->nextFormatted(
                    scope: 'payment_code',
                    prefix: $prefix,
                    padLength: 3,
                    seedResolver: fn (): int => $this->maxDailySuffixForPrefix($prefix),
                );
            } while (Payment::withTrashed()->where('payment_code', $candidate)->exists());

            return $candidate;
        }

        $nextSeq = $this->maxDailySuffixForPrefix($prefix) + 1;
        do {
            $candidate = $prefix . str_pad((string) $nextSeq, 3, '0', STR_PAD_LEFT);
            $nextSeq++;
        } while (Payment::withTrashed()->where('payment_code', $candidate)->exists());

        return $candidate;
    }

    /**
     * CHỨC NĂNG: Tìm số thứ tự lớn nhất hiện có trong ngày của tiền tố `PAY-DDMMYY-` để seed sequence lần đầu.
     */
    private function maxDailySuffixForPrefix(string $prefix): int
    {
        $existingCodes = Payment::withTrashed()
            ->where('payment_code', 'like', $prefix . '%')
            ->pluck('payment_code');

        $maxSeq = 0;
        foreach ($existingCodes as $code) {
            $suffix = substr((string) $code, strlen($prefix));
            if (ctype_digit($suffix)) {
                $maxSeq = max($maxSeq, (int) $suffix);
            }
        }

        return $maxSeq;
    }

    /**
     * CHỨC NĂNG: Resolve `CodeSequenceServiceContract` từ container hoặc fallback `CodeSequenceService`.
     */
    private function resolveSequenceService(): ?CodeSequenceServiceContract
    {
        if ($this->sequenceService !== null) {
            return $this->sequenceService;
        }

        if (app()->bound(CodeSequenceServiceContract::class)) {
            return app(CodeSequenceServiceContract::class);
        }

        return class_exists(CodeSequenceService::class) ? new CodeSequenceService() : null;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đồng bộ danh sách ảnh/bill chuyển khoản vào slot `payment.receipts`.
     * =====================================================================
     *
     * INPUT: Payment $payment, array $data.
     * OUTPUT: void.
     * SIDE EFFECT: Cập nhật bảng `media_asset_usages`.
     * =====================================================================
     */
    private function syncReceipts(Payment $payment, array $data): void
    {
        if (
            ! array_key_exists('receipt_media_ids', $data)
            || ! is_array($data['receipt_media_ids'])
            || ! interface_exists(MediaUsageServiceContract::class)
            || ! app()->bound(MediaUsageServiceContract::class)
        ) {
            return;
        }

        $ids = array_values(array_unique(array_filter(
            array_map('intval', $data['receipt_media_ids']),
            fn (int $id) => $id > 0,
        )));

        if ($ids === []) {
            $payment->detachAllMedia('receipts');

            return;
        }

        $payment->syncMedia($ids, 'receipts');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả danh sách quan hệ Eloquent cần eager-load cho danh sách / chi tiết.
     * =====================================================================
     *
     * INPUT: bool $includeMedia (`true` nếu cần nạp kèm chứng từ `payment.receipts`).
     * OUTPUT: array<int, string>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    private function detailRelations(bool $includeMedia): array
    {
        $relations = [
            'order:id,order_code,total_amount,paid_amount,payment_status,customer_id',
            'customer:id,name,phone',
            'creator:id,name',
            'confirmer:id,name',
        ];

        if ($includeMedia && class_exists(MediaAssetUsage::class)) {
            $relations[] = 'receiptUsages.mediaAsset.media';
        }

        return $relations;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cắt khoảng trắng đầu cuối và trả về `null` nếu chuỗi rỗng.
     * =====================================================================
     *
     * INPUT: mixed $value.
     * OUTPUT: ?string.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    private function nullableTrim(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
