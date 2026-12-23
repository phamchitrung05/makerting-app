<?php

namespace Modules\Order\Ai\Reports;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Contracts\ReportMetricProviderContract;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Models\Order;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cung cấp số liệu tổng hợp `COUNT` / `SUM` của module Order
 * (`order`) cho Tool `studio.executive_summary`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / label() / description() / requiredPermission(): metadata & quyền `order.view`.
 * - summarize(?CarbonInterface $from, ?CarbonInterface $to): tính snapshot đơn tồn/công nợ và doanh thu kỳ.
 * - applyDateRange(Builder, string, ?CarbonInterface, ?CarbonInterface): lọc mốc thời gian tùy chọn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Khoảng ngày tùy chọn `?$from`, `?$to`.
 * - OUTPUT: Mảng `{backlog_snapshot, orders_summary}` tính trực tiếp bằng SQL.
 * =====================================================================
 */
class OrderReportMetricProvider implements ReportMetricProviderContract
{
    public const KEY = 'order';

    /** CHỨC NĂNG: Trả khóa domain 'order'. INPUT: không. OUTPUT: string. */
    public function key(): string
    {
        return self::KEY;
    }

    /** CHỨC NĂNG: Trả nhãn tiếng Việt của section báo cáo đơn hàng. INPUT: không. OUTPUT: string. */
    public function label(): string
    {
        return 'Đơn hàng, Doanh thu & Công nợ';
    }

    /** CHỨC NĂNG: Trả mô tả ngắn phạm vi chỉ số đơn hàng. INPUT: không. OUTPUT: string. */
    public function description(): string
    {
        return 'Tổng hợp số đơn theo trạng thái, doanh thu, tiền đã thu, đơn tồn quá hạn giao và công nợ còn phải thu.';
    }

    /** CHỨC NĂNG: Trả quyền Spatie bắt buộc (`order.view`). INPUT: không. OUTPUT: ?string. */
    public function requiredPermission(): ?string
    {
        return 'order.view';
    }

    /**
     * CHỨC NĂNG: Tính snapshot đơn tồn/công nợ hiện tại và tổng hợp doanh số theo khoảng ngày (nếu có).
     *
     * @return array<string, mixed>
     */
    public function summarize(?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        $activeStatuses = [
            OrderStatus::Pending->value,
            OrderStatus::Processing->value,
        ];

        $unpaidStatuses = [
            OrderPaymentStatus::Unpaid->value,
            OrderPaymentStatus::Partial->value,
        ];

        $activeByStatus = [];
        foreach ($activeStatuses as $st) {
            $activeByStatus[$st] = (int) Order::query()->where('status', $st)->count();
        }

        $overdueCount = (int) Order::query()
            ->whereIn('status', $activeStatuses)
            ->whereNotNull('expected_delivery_at')
            ->where('expected_delivery_at', '<', now())
            ->count();

        $urgentActiveCount = (int) Order::query()
            ->whereIn('status', $activeStatuses)
            ->where('is_urgent', true)
            ->count();

        $debtAggregate = Order::query()
            ->whereNotIn('status', [OrderStatus::Draft->value, OrderStatus::Cancelled->value])
            ->whereIn('payment_status', $unpaidStatuses)
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(CASE WHEN total_amount > paid_amount THEN total_amount - paid_amount ELSE 0 END), 0) as debt_sum')
            ->first();

        $rangeQuery = Order::query();
        $this->applyDateRange($rangeQuery, 'created_at', $from, $to);

        $statusRows = (clone $rangeQuery)
            ->selectRaw('status, COUNT(*) as cnt')
            ->groupBy('status')
            ->pluck('cnt', 'status')
            ->map(static fn ($v): int => (int) $v)
            ->all();

        $revenueAggregate = (clone $rangeQuery)
            ->whereNotIn('status', [OrderStatus::Draft->value, OrderStatus::Cancelled->value])
            ->selectRaw('COUNT(*) as non_cancelled_cnt, COALESCE(SUM(total_amount), 0) as gross_sum, COALESCE(SUM(paid_amount), 0) as paid_sum')
            ->first();

        return [
            'backlog_snapshot' => [
                'active_orders_count'     => array_sum($activeByStatus),
                'by_active_status'        => $activeByStatus,
                'urgent_active_count'     => $urgentActiveCount,
                'overdue_delivery_count'  => $overdueCount,
                'unpaid_orders_count'     => (int) ($debtAggregate->cnt ?? 0),
                'outstanding_debt_amount' => round((float) ($debtAggregate->debt_sum ?? 0), 2),
            ],
            'orders_summary' => [
                'total_orders_count'    => array_sum($statusRows),
                'valid_orders_count'    => (int) ($revenueAggregate->non_cancelled_cnt ?? 0),
                'cancelled_count'       => (int) ($statusRows[OrderStatus::Cancelled->value] ?? 0),
                'completed_count'       => (int) ($statusRows[OrderStatus::Completed->value] ?? 0),
                'by_status'             => $statusRows,
                'gross_revenue'         => round((float) ($revenueAggregate->gross_sum ?? 0), 2),
                'collected_amount'      => round((float) ($revenueAggregate->paid_sum ?? 0), 2),
            ],
        ];
    }

    /**
     * CHỨC NĂNG: Áp dụng điều kiện khoảng ngày tùy chọn lên cột thời gian của Query Builder.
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
