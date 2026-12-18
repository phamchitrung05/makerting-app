<?php

namespace Modules\Payment\Services;

use Modules\Core\Contracts\PaymentReadContract;
use Modules\Payment\Models\Payment;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Triển khai `PaymentReadContract` từ module Payment.
 * =====================================================================
 *
 * Cung cấp dữ liệu phiếu thu chỉ đọc cho các module ngang cấp (như `CustomerStock`)
 * thông qua `Core\Contracts\PaymentReadContract`, loại bỏ truy vấn `DB::table('payments')`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - latestByShipmentIds(array $shipmentIds): map `shipment_id => thông tin phiếu thu mới nhất`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Mảng `shipment_id`.
 * - OUTPUT: Mảng thuần `array<int, array<string, mixed>>`.
 * =====================================================================
 */
class PaymentReadService implements PaymentReadContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy phiếu thu hiệu lực mới nhất tương ứng từng `shipment_id`.
     * =====================================================================
     *
     * INPUT: array<int, int> $shipmentIds.
     * OUTPUT: array<int, array<string, mixed>>.
     * =====================================================================
     */
    public function latestByShipmentIds(array $shipmentIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $shipmentIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $rows = Payment::query()
            ->whereIn('shipment_id', $ids)
            ->orderByDesc('id')
            ->get([
                'id',
                'payment_code',
                'shipment_id',
                'method',
                'amount',
                'status',
                'paid_at',
                'created_by',
                'confirmed_by',
                'created_at',
            ]);

        $map = [];
        foreach ($rows as $payment) {
            $sid = (int) $payment->shipment_id;
            if (isset($map[$sid])) {
                continue;
            }

            $map[$sid] = [
                'id'           => (int) $payment->id,
                'payment_code' => (string) $payment->payment_code,
                'shipment_id'  => $sid,
                'method'       => (string) $payment->method,
                'amount'       => (float) $payment->amount,
                'status'       => (string) $payment->status,
                'paid_at'      => $payment->paid_at?->toIso8601String(),
                'created_by'   => $payment->created_by ? (int) $payment->created_by : null,
                'confirmed_by' => $payment->confirmed_by ? (int) $payment->confirmed_by : null,
                'created_at'   => $payment->created_at?->toIso8601String(),
            ];
        }

        return $map;
    }
}
