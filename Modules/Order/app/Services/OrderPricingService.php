<?php

namespace Modules\Order\Services;

use Modules\Core\Contracts\CodeSequenceServiceContract;
use Modules\Core\Services\CodeSequenceService;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Models\Order;
use Modules\Order\Models\OrderItem;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service tính toán giá trị đơn hàng, phí dịch vụ và sinh mã đơn `Order`.
 * =====================================================================
 *
 * Gom toàn bộ phép tính tài chính (`subtotal`, `service_fee`, `paid_amount`),
 * kiểm tra sai khác danh sách `items` khi khóa kho ký gửi và sinh mã đơn hàng
 * theo chuẩn `ODR-DDMMYY-STT` để giữ `OrderService` gọn dưới 450 dòng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - sumItemsSubtotal(array $items): tính tổng tiền hàng hóa từ `line_total`.
 * - sumServiceFee(array $items): tính tiền dịch vụ in ly (`170đ × SL`) cho dòng có ghi chú in.
 * - resolvePaidAmount(array $data, string $paymentStatus, float $total, float $currentPaid): tính số tiền đã thu.
 * - resolveOrderCode(?string $requestedCode): sinh mã duy nhất dạng `ODR-DDMMYY-STT`.
 * - itemsChanged(Order $locked, array $incomingItems): kiểm tra thay đổi hàng hóa/SL/giá.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Mảng hạng mục `order_items` đã chuẩn hóa, tham số thanh toán hoặc `Order` đang khóa ghi.
 * - OUTPUT: Số tiền làm tròn 2 chữ số, mã `ODR-...` duy nhất hoặc cờ `bool` kiểm tra thay đổi.
 * =====================================================================
 */
class OrderPricingService
{
    public const SERVICE_FEE_PER_UNIT = 170.0;

    public function __construct(
        private readonly ?CodeSequenceServiceContract $sequenceService = null,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Tính tổng tiền hàng hóa (`subtotal`) từ các dòng `order_items`.
     * =====================================================================
     *
     * INPUT: array<int, array<string, mixed>> $items (đã tính sẵn `line_total`).
     * OUTPUT: float (làm tròn 2 chữ số thập phân).
     * SIDE EFFECT: Không có.
     * EXCEPTION/TRANSACTION: Không có.
     *
     * @param  array<int, array<string, mixed>>  $items
     * =====================================================================
     */
    public function sumItemsSubtotal(array $items): float
    {
        $sum = 0.0;
        foreach ($items as $item) {
            $sum += (float) ($item['line_total'] ?? 0);
        }

        return round($sum, 2);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tính tiền dịch vụ in ly (170đ × số lượng) cho các dòng có nhập `specifications_note`.
     * =====================================================================
     *
     * INPUT: array<int, array<string, mixed>> $items.
     * OUTPUT: float (VNĐ, làm tròn 2 chữ số thập phân).
     * SIDE EFFECT: Không có.
     * EXCEPTION/TRANSACTION: Không có.
     *
     * @param  array<int, array<string, mixed>>  $items
     * =====================================================================
     */
    public function sumServiceFee(array $items): float
    {
        $sum = 0.0;
        foreach ($items as $item) {
            if (array_key_exists('service_total', $item)) {
                $sum += max(0, (float) $item['service_total']);
                continue;
            }

            $qty = max(1, (int) ($item['quantity'] ?? 1));
            if (! empty($item['product_service_id']) || array_key_exists('service_unit_price', $item)) {
                $sum += $qty * max(0, (float) ($item['service_unit_price'] ?? 0));
                continue;
            }

            if (trim((string) ($item['specifications_note'] ?? '')) === '') {
                continue;
            }

            $sum += $qty * self::SERVICE_FEE_PER_UNIT;
        }

        return round($sum, 2);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xác định `paid_amount` phù hợp trạng thái thanh toán (auto fill nếu đặt `paid`).
     * =====================================================================
     *
     * INPUT:
     * - $data (array<string, mixed>): payload request.
     * - $paymentStatus (string): trạng thái thanh toán mục tiêu.
     * - $total (float): tổng giá trị đơn hàng sau dịch vụ/chiết khấu/ship.
     * - $currentPaid (float): số tiền đã trả hiện có trên đơn.
     *
     * OUTPUT: float.
     * SIDE EFFECT: Không có.
     * EXCEPTION/TRANSACTION: Không có.
     *
     * @param  array<string, mixed>  $data
     * =====================================================================
     */
    public function resolvePaidAmount(array $data, string $paymentStatus, float $total, float $currentPaid = 0.0): float
    {
        if (array_key_exists('paid_amount', $data) && $data['paid_amount'] !== null && $data['paid_amount'] !== '') {
            $explicit = max(0, (float) $data['paid_amount']);
            if ($paymentStatus === OrderPaymentStatus::Paid->value && $explicit === 0.0 && $total > 0) {
                return $total;
            }

            return $explicit;
        }

        return match ($paymentStatus) {
            OrderPaymentStatus::Paid->value     => $total,
            OrderPaymentStatus::Unpaid->value   => 0.0,
            OrderPaymentStatus::Refunded->value => 0.0,
            default                             => $currentPaid,
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Sinh mã đơn hàng duy nhất dạng `ODR-DDMMYY-STT` (vd `ODR-161226-001`) qua bảng `code_sequences`.
     * =====================================================================
     *
     * INPUT: ?string $requestedCode (mã do client gửi lên nếu muốn tự đặt).
     * OUTPUT: string (mã in hoa, duy nhất kể cả bản ghi xóa mềm).
     * SIDE EFFECT: Cấp phát số thứ tự tăng dần qua `CodeSequenceServiceContract` (`scope = 'order_code'`).
     * EXCEPTION/TRANSACTION: An toàn concurrency qua `lockForUpdate()` trên 1 dòng sequence.
     * =====================================================================
     */
    public function resolveOrderCode(?string $requestedCode): string
    {
        $clean = strtoupper(trim((string) $requestedCode));
        if ($clean !== '') {
            return $clean;
        }

        $prefix = 'ODR-' . now()->format('dmy') . '-';
        $sequence = $this->resolveSequenceService();

        if ($sequence !== null) {
            do {
                $candidate = $sequence->nextFormatted(
                    scope: 'order_code',
                    prefix: $prefix,
                    padLength: 3,
                    seedResolver: fn (): int => $this->maxDailySuffixForPrefix($prefix),
                );
            } while (Order::withTrashed()->where('order_code', $candidate)->exists());

            return $candidate;
        }

        $nextSeq = $this->maxDailySuffixForPrefix($prefix) + 1;
        do {
            $candidate = $prefix . str_pad((string) $nextSeq, 3, '0', STR_PAD_LEFT);
            $nextSeq++;
        } while (Order::withTrashed()->where('order_code', $candidate)->exists());

        return $candidate;
    }

    /**
     * CHỨC NĂNG: Tìm hậu tố số thứ tự lớn nhất hiện có của prefix ngày để seed sequence lần đầu.
     */
    private function maxDailySuffixForPrefix(string $prefix): int
    {
        $existingCodes = Order::withTrashed()
            ->where('order_code', 'like', $prefix . '%')
            ->pluck('order_code');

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
     * CHỨC NĂNG: So sánh xem danh sách `items` gửi lên khi cập nhật có thay đổi so với DB không.
     * =====================================================================
     *
     * Cho phép người dùng lưu chỉnh sửa `note`, `payment_status`, `paid_amount` từ UI
     * mà không bị báo lỗi khóa kho ký gửi nếu sản phẩm và số lượng không thay đổi.
     *
     * INPUT: Order $locked (đã load `items`), array<int, array<string, mixed>> $incomingItems.
     * OUTPUT: bool (`true` nếu có khác biệt về số dòng, SP, biến thể, số lượng, giá, đơn vị).
     * SIDE EFFECT: Không có.
     * EXCEPTION/TRANSACTION: Không có.
     *
     * @param  array<int, array<string, mixed>>  $incomingItems
     * =====================================================================
     */
    public function itemsChanged(Order $locked, array $incomingItems): bool
    {
        $existing = $locked->items->values();
        if ($existing->count() !== count($incomingItems)) {
            return true;
        }

        foreach ($incomingItems as $index => $next) {
            /** @var OrderItem|null $prev */
            $prev = $existing->get($index);
            if (! $prev) {
                return true;
            }

            $sameProduct = (int) ($prev->product_id ?? 0) === (int) ($next['product_id'] ?? 0);
            $sameVariant = (int) ($prev->product_variant_id ?? 0) === (int) ($next['product_variant_id'] ?? 0);
            $sameService = (int) ($prev->product_service_id ?? 0) === (int) ($next['product_service_id'] ?? 0);
            $sameName = trim((string) $prev->product_name) === trim((string) ($next['product_name'] ?? ''));
            $sameSku = trim((string) ($prev->sku ?? '')) === trim((string) ($next['sku'] ?? ''));
            $sameUnit = trim((string) ($prev->unit ?: 'cái')) === trim((string) ($next['unit'] ?: 'cái'));
            $sameQty = (int) $prev->quantity === (int) ($next['quantity'] ?? 0);
            $samePrice = round((float) $prev->unit_price, 2) === round((float) ($next['unit_price'] ?? 0), 2);

            if (! ($sameProduct && $sameVariant && $sameService && $sameName && $sameSku && $sameUnit && $sameQty && $samePrice)) {
                return true;
            }
        }

        return false;
    }
}
