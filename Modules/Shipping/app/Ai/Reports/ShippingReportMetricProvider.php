<?php

namespace Modules\Shipping\Ai\Reports;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Contracts\ReportMetricProviderContract;
use Modules\Shipping\Enums\ShipmentStatus;
use Modules\Shipping\Models\Shipment;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cung cấp số liệu tổng hợp `COUNT` / `SUM` của module
 * Vận chuyển (`shipping`) cho Tool `studio.executive_summary`.
 * =====================================================================
 *
 * Tổng hợp số phiếu giao theo từng trạng thái (chờ xuất, đã xuất/đang giao,
 * đã giao, hoàn về xưởng, hủy) và tổng cước phí vận chuyển phát sinh.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / label() / description() / requiredPermission().
 * - summarize(?CarbonInterface $from, ?CarbonInterface $to).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Khoảng ngày tùy chọn `?$from`, `?$to`.
 * - OUTPUT: Mảng `{active_snapshot, shipments_summary}` phục vụ Center Agent.
 * =====================================================================
 */
class ShippingReportMetricProvider implements ReportMetricProviderContract
{
    public const KEY = 'shipping';

    /**
     * CHỨC NĂNG: Trả khóa domain `'shipping'`.
     * INPUT: Không có. OUTPUT: string.
     */
    public function key(): string
    {
        return self::KEY;
    }

    /**
     * CHỨC NĂNG: Trả nhãn tiếng Việt hiển thị trên báo cáo tổng hợp.
     * INPUT: Không có. OUTPUT: string.
     */
    public function label(): string
    {
        return 'Vận chuyển & Xuất kho theo đợt';
    }

    /**
     * CHỨC NĂNG: Trả mô tả ngắn phạm vi chỉ số vận chuyển.
     * INPUT: Không có. OUTPUT: string.
     */
    public function description(): string
    {
        return 'Tổng hợp số đợt chờ xuất, đang giao, giao thành công, hoàn hàng về xưởng và tổng cước vận chuyển.';
    }

    /**
     * CHỨC NĂNG: Trả quyền Spatie bắt buộc (`shipping.view`).
     * INPUT: Không có. OUTPUT: ?string.
     */
    public function requiredPermission(): ?string
    {
        return 'shipping.view';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tính snapshot phiếu vận chuyển hiện tại & tổng hợp trong khoảng ngày.
     * =====================================================================
     *
     * INPUT: ?CarbonInterface $from, ?CarbonInterface $to.
     * OUTPUT: array<string, mixed>.
     * SIDE EFFECT: Chỉ đọc DB.
     * =====================================================================
     */
    public function summarize(?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        $activeCounts = Shipment::query()
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as pending_cnt', [ShipmentStatus::Pending->value])
            ->selectRaw('SUM(CASE WHEN status IN (?, ?) THEN 1 ELSE 0 END) as transit_cnt', [
                ShipmentStatus::Dispatched->value,
                ShipmentStatus::Shipping->value,
            ])
            ->first();

        $rangeQuery = Shipment::query();
        $this->applyDateRange($rangeQuery, 'created_at', $from, $to);

        $statusRows = (clone $rangeQuery)
            ->selectRaw('status, COUNT(*) as cnt')
            ->groupBy('status')
            ->pluck('cnt', 'status')
            ->map(static fn ($v): int => (int) $v)
            ->all();

        $totalFee = (float) (clone $rangeQuery)
            ->where('status', '!=', ShipmentStatus::Cancelled->value)
            ->sum('shipping_fee');

        return [
            'active_snapshot' => [
                'pending_dispatch_count' => (int) ($activeCounts?->pending_cnt ?? 0),
                'in_transit_count'       => (int) ($activeCounts?->transit_cnt ?? 0),
            ],
            'shipments_summary' => [
                'total_shipments_count' => array_sum($statusRows),
                'delivered_count'       => (int) ($statusRows[ShipmentStatus::Delivered->value] ?? 0),
                'returned_count'        => (int) ($statusRows[ShipmentStatus::Returned->value] ?? 0),
                'cancelled_count'       => (int) ($statusRows[ShipmentStatus::Cancelled->value] ?? 0),
                'by_status'             => $statusRows,
                'total_shipping_fee'    => round($totalFee, 2),
            ],
        ];
    }

    /**
     * CHỨC NĂNG: Áp dụng điều kiện khoảng ngày lên cột thời gian của Query Builder.
     * INPUT: Builder $query, string $column, ?CarbonInterface $from, ?CarbonInterface $to. OUTPUT: void.
     */
    protected function applyDateRange(Builder $query, string $column, ?CarbonInterface $from, ?CarbonInterface $to): void
    {
        if ($from !== null) {
            $query->where($column, '>=', $from);
        }
        if ($to !== null) {
            $query->where($column, '<=', $to);
        }
    }
}
