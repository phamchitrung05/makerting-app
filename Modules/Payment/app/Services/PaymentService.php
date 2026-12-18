<?php

namespace Modules\Payment\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Models\Order;
use Modules\Payment\Enums\PaymentMethod;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Enums\PaymentTransactionType;
use Modules\Payment\Models\Payment;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Facade Service điều phối nghiệp vụ Thanh toán & Hoàn tiền (`Payment`).
 * =====================================================================
 *
 * Giữ dưới 450 dòng bằng cách ủy quyền tra cứu/KPI sang `PaymentLookupService`,
 * kiểm tra toàn vẹn/mã/chứng từ sang `PaymentGuardService`, và đồng bộ công nợ
 * sang `PaymentSyncService`, đồng thời thực thi giao dịch CRUD trong `DB::transaction`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - options() / paginate() / summaryCounts() / lookupShipmentMap() / lookupOrders() / lookupShipments(): ủy quyền `PaymentLookupService`.
 * - findDetail(): nạp chi tiết giao dịch kèm bill & người thực hiện.
 * - create() / update() / updateStatus() / delete(): ghi giao dịch thu/hoàn và đồng bộ công nợ `Order`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Dữ liệu HTTP đã validate từ `PaymentController`.
 * - OUTPUT: Model `Payment` hoặc dữ liệu phân trang kèm KPI.
 * =====================================================================
 */
class PaymentService
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Tiêm các service cộng tác của module Payment.
     * =====================================================================
     *
     * INPUT: PaymentSyncService, PaymentLookupService, PaymentGuardService.
     * OUTPUT: Instance `PaymentService`.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function __construct(
        private readonly PaymentSyncService $paymentSyncService,
        private readonly PaymentLookupService $lookupService,
        private readonly PaymentGuardService $guardService,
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
        return $this->lookupService->options();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Truy vấn danh sách giao dịch thanh toán có phân trang & bộ lọc.
     * =====================================================================
     *
     * INPUT: array $filters, int $perPage, string $sortBy, string $sortDesc.
     * OUTPUT: LengthAwarePaginator<Payment>.
     * SIDE EFFECT: Chỉ đọc DB.
     * =====================================================================
     */
    public function paginate(
        array $filters,
        int $perPage = 15,
        string $sortBy = 'id',
        string $sortDesc = 'desc',
    ): LengthAwarePaginator {
        return $this->lookupService->paginate($filters, $perPage, $sortBy, $sortDesc);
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
        return $this->lookupService->summaryCounts($scopeFilters);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy bản đồ `shipment_id => shipment_code` an toàn không import chéo module.
     * =====================================================================
     *
     * INPUT: array<int, int> $shipmentIds.
     * OUTPUT: array<int, string>.
     * SIDE EFFECT: Chỉ đọc bảng `shipments`.
     * =====================================================================
     */
    public function lookupShipmentMap(array $shipmentIds): array
    {
        return $this->lookupService->lookupShipmentMap($shipmentIds);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tìm nhanh đơn hàng kèm số còn phải thu.
     * =====================================================================
     *
     * INPUT: ?string $keyword, ?int $customerId.
     * OUTPUT: Collection<int, array<string, mixed>>.
     * SIDE EFFECT: Chỉ đọc DB.
     * =====================================================================
     */
    public function lookupOrders(?string $keyword = null, ?int $customerId = null): Collection
    {
        return $this->lookupService->lookupOrders($keyword, $customerId);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tra cứu đợt giao hàng theo `order_id` hoặc `customer_id`.
     * =====================================================================
     *
     * INPUT: ?int $orderId, ?int $customerId.
     * OUTPUT: Collection<int, object>.
     * SIDE EFFECT: Chỉ đọc DB.
     * =====================================================================
     */
    public function lookupShipments(?int $orderId = null, ?int $customerId = null): Collection
    {
        return $this->lookupService->lookupShipments($orderId, $customerId);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tải chi tiết một giao dịch thanh toán kèm quan hệ & bill.
     * =====================================================================
     *
     * INPUT: Payment|int $payment.
     * OUTPUT: Payment.
     * SIDE EFFECT: Chỉ đọc DB.
     * =====================================================================
     */
    public function findDetail(Payment|int $payment): Payment
    {
        $id = $payment instanceof Payment ? $payment->id : $payment;

        return Payment::query()
            ->with($this->lookupService->detailRelations(true))
            ->findOrFail($id);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo mới giao dịch thu/hoàn tiền và tự đồng bộ công nợ đơn hàng.
     * =====================================================================
     *
     * INPUT: array $data, ?int $userId.
     * OUTPUT: Payment (đã eager-load quan hệ chi tiết).
     * SIDE EFFECT: Ghi `payments`, `media_asset_usages` và cập nhật `orders.paid_amount` + `payment_status`.
     * EXCEPTION/TRANSACTION: `DB::transaction` + `lockForUpdate()`; ném `ValidationException` (422) nếu không hợp lệ.
     * =====================================================================
     */
    public function create(array $data, ?int $userId = null): Payment
    {
        return DB::transaction(function () use ($data, $userId): Payment {
            /** @var Order $order */
            $order = Order::query()->lockForUpdate()->findOrFail((int) $data['order_id']);

            if ((string) $order->status !== OrderStatus::Completed->value) {
                throw ValidationException::withMessages([
                    'order_id' => ['Chỉ được tạo phiếu thanh toán khi đơn hàng đã Hoàn thành.'],
                ]);
            }

            $type = PaymentTransactionType::from((string) ($data['transaction_type'] ?? PaymentTransactionType::Payment->value));
            $method = PaymentMethod::from((string) ($data['method'] ?? PaymentMethod::BankTransfer->value));
            $status = PaymentStatus::from((string) ($data['status'] ?? PaymentStatus::Confirmed->value));
            $amount = round((float) $data['amount'], 2);

            $customerId = ! empty($data['customer_id'])
                ? (int) $data['customer_id']
                : ($order->customer_id ? (int) $order->customer_id : null);

            $shipmentId = ! empty($data['shipment_id']) ? (int) $data['shipment_id'] : null;
            $this->guardService->assertValidShipmentReference($shipmentId);

            if ($type === PaymentTransactionType::Refund && $status === PaymentStatus::Confirmed) {
                $this->guardService->assertRefundWithinPaidBalance($order, $amount);
            }

            $code = $this->guardService->resolvePaymentCode($data['payment_code'] ?? null);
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

            $this->guardService->syncReceipts($payment, $data);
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
     * EXCEPTION/TRANSACTION: `DB::transaction` + `lockForUpdate()`.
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
            $this->guardService->assertValidShipmentReference($shipmentId);

            if ($nextType === PaymentTransactionType::Refund && $nextStatus === PaymentStatus::Confirmed) {
                $this->guardService->assertRefundWithinPaidBalance($order, $nextAmount, (int) $locked->id);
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

            $this->guardService->syncReceipts($locked, $data);

            $this->paymentSyncService->syncOrderPaymentSummary($order);
            if ($previousOrderId !== $nextOrderId) {
                $this->paymentSyncService->syncOrderById($previousOrderId);
            }

            return $this->findDetail($locked->id);
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuyển nhanh trạng thái đối soát giao dịch (`pending`/`confirmed`).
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
     * EXCEPTION/TRANSACTION: `DB::transaction` + `lockForUpdate()`.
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
