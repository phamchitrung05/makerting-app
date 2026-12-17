<?php

namespace Modules\Payment\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Contracts\CodeSequenceServiceContract;
use Modules\Core\Services\CodeSequenceService;
use Modules\Media\Contracts\MediaUsageServiceContract;
use Modules\Order\Models\Order;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Enums\PaymentTransactionType;
use Modules\Payment\Models\Payment;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service kiểm tra toàn vẹn, cấp mã ngày `PAY-DDMMYY-001` & đồng bộ bill.
 * =====================================================================
 *
 * Tách nhóm nghiệp vụ kiểm tra tham chiếu `shipments`, chặn hoàn tiền vượt thực thu,
 * sinh mã tuần tự theo ngày và đồng bộ chứng từ Media `payment.receipts` khỏi
 * `PaymentService` để giữ Service chính gọn nhẹ `< 450` dòng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - assertValidShipmentReference(?int $shipmentId): kiểm tra đợt giao hợp lệ.
 * - assertRefundWithinPaidBalance(Order $order, float $refundAmount, ?int $excludePaymentId): chặn hoàn vượt thu.
 * - resolvePaymentCode(?string $requestedCode): cấp phát mã `PAY-DDMMYY-001` qua `code_sequences`.
 * - syncReceipts(Payment $payment, array $data): gắn/gỡ chứng từ Media ở slot `payment.receipts`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : ID đợt giao, đơn hàng `Order`, số tiền hoàn và payload đính kèm.
 * - OUTPUT: Đảm bảo ràng buộc toàn vẹn (hoặc ném `ValidationException`) và mã giao dịch duy nhất.
 * =====================================================================
 */
class PaymentGuardService
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Tiêm tùy chọn `CodeSequenceServiceContract`.
     * =====================================================================
     *
     * INPUT: ?CodeSequenceServiceContract $sequenceService.
     * OUTPUT: Instance `PaymentGuardService`.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function __construct(
        private readonly ?CodeSequenceServiceContract $sequenceService = null,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra `shipment_id` (nếu có) có tồn tại hợp lệ trong bảng `shipments`.
     * =====================================================================
     *
     * INPUT: ?int $shipmentId.
     * OUTPUT: void.
     * SIDE EFFECT: Ném `ValidationException` (422) nếu ID đợt giao không hợp lệ.
     * =====================================================================
     */
    public function assertValidShipmentReference(?int $shipmentId): void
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
    public function assertRefundWithinPaidBalance(Order $order, float $refundAmount, ?int $excludePaymentId = null): void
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
    public function resolvePaymentCode(?string $requestedCode): string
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
     * =====================================================================
     * CHỨC NĂNG: Đồng bộ danh sách ảnh/bill chuyển khoản vào slot `payment.receipts`.
     * =====================================================================
     *
     * INPUT: Payment $payment, array $data.
     * OUTPUT: void.
     * SIDE EFFECT: Cập nhật bảng `media_asset_usages`.
     * =====================================================================
     */
    public function syncReceipts(Payment $payment, array $data): void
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
     * CHỨC NĂNG: Tìm số thứ tự lớn nhất hiện có trong ngày của tiền tố `PAY-DDMMYY-` để seed sequence.
     * =====================================================================
     *
     * INPUT: string $prefix.
     * OUTPUT: int.
     * SIDE EFFECT: Chỉ đọc cột `payment_code` bảng `payments`.
     * =====================================================================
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
     * =====================================================================
     * CHỨC NĂNG: Resolve `CodeSequenceServiceContract` từ Container hoặc fallback `CodeSequenceService`.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: ?CodeSequenceServiceContract.
     * SIDE EFFECT: Không có.
     * =====================================================================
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
}
