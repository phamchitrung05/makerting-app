<?php

namespace Modules\CustomerStock\Ai\Reports;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Contracts\ReportMetricProviderContract;
use Modules\CustomerStock\Enums\CustomerStockMovementType;
use Modules\CustomerStock\Enums\CustomerStockStatus;
use Modules\CustomerStock\Models\CustomerStock;
use Modules\CustomerStock\Models\CustomerStockMovement;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cung cấp số liệu tổng hợp `COUNT` / `SUM` của module
 * Kho hàng ký gửi (`customer_stock`) cho Tool `studio.executive_summary`.
 * =====================================================================
 *
 * Tính trực tiếp bằng SQL tổng số lô ký gửi theo trạng thái, tổng sản phẩm
 * khách còn gửi tại xưởng (`SUM(remaining_qty)`) và biến động nhập/xuất trong kỳ.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / label() / description() / requiredPermission().
 * - summarize(?CarbonInterface $from, ?CarbonInterface $to).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Khoảng ngày tùy chọn `?$from`, `?$to`.
 * - OUTPUT: Mảng `{stock_snapshot, movements_summary}` phục vụ Center Agent.
 * =====================================================================
 */
class CustomerStockReportMetricProvider implements ReportMetricProviderContract
{
    public const KEY = 'customer_stock';

    /**
     * CHỨC NĂNG: Trả khóa domain `'customer_stock'`.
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
        return 'Kho hàng ký gửi (Tồn tại xưởng)';
    }

    /**
     * CHỨC NĂNG: Trả mô tả ngắn phạm vi chỉ số kho ký gửi.
     * INPUT: Không có. OUTPUT: string.
     */
    public function description(): string
    {
        return 'Tổng hợp số lô ký gửi còn tồn, tổng sản phẩm khách gửi tại xưởng, số lô đã lấy hết và lượng xuất/nhập kho trong kỳ.';
    }

    /**
     * CHỨC NĂNG: Trả quyền Spatie bắt buộc (`customer_stock.view`).
     * INPUT: Không có. OUTPUT: ?string.
     */
    public function requiredPermission(): ?string
    {
        return 'customer_stock.view';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tính snapshot tồn kho ký gửi hiện tại và biến động xuất/nhập theo khoảng ngày.
     * =====================================================================
     *
     * INPUT: ?CarbonInterface $from, ?CarbonInterface $to.
     * OUTPUT: array<string, mixed>.
     * SIDE EFFECT: Chỉ đọc DB.
     * =====================================================================
     */
    public function summarize(?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        $snapshot = CustomerStock::query()
            ->selectRaw('COUNT(*) as total_lots')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as in_stock_lots', [CustomerStockStatus::InStock->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as partial_lots', [CustomerStockStatus::PartiallyDelivered->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as depleted_lots', [CustomerStockStatus::Depleted->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as cancelled_lots', [CustomerStockStatus::Cancelled->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN status != ? THEN initial_qty ELSE 0 END), 0) as sum_initial', [CustomerStockStatus::Cancelled->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN status != ? THEN delivered_qty ELSE 0 END), 0) as sum_delivered', [CustomerStockStatus::Cancelled->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN status != ? THEN remaining_qty ELSE 0 END), 0) as sum_remaining', [CustomerStockStatus::Cancelled->value])
            ->first();

        $stockedRange = CustomerStock::query();
        $this->applyDateRange($stockedRange, 'stocked_at', $from, $to);
        $stockedInRange = (clone $stockedRange)
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(initial_qty), 0) as qty_sum')
            ->first();

        $movementRange = CustomerStockMovement::query();
        $this->applyDateRange($movementRange, 'created_at', $from, $to);
        $dispatchedQty = (int) (clone $movementRange)
            ->where('type', CustomerStockMovementType::StockOut->value)
            ->selectRaw('COALESCE(SUM(ABS(qty_delta)), 0) as qty_sum')
            ->value('qty_sum');

        return [
            'stock_snapshot' => [
                'total_lots'          => (int) ($snapshot?->total_lots ?? 0),
                'active_lots_count'   => (int) ($snapshot?->in_stock_lots ?? 0) + (int) ($snapshot?->partial_lots ?? 0),
                'in_stock_lots'       => (int) ($snapshot?->in_stock_lots ?? 0),
                'partially_delivered' => (int) ($snapshot?->partial_lots ?? 0),
                'depleted_lots'       => (int) ($snapshot?->depleted_lots ?? 0),
                'cancelled_lots'      => (int) ($snapshot?->cancelled_lots ?? 0),
                'total_initial_qty'   => (int) ($snapshot?->sum_initial ?? 0),
                'total_delivered_qty' => (int) ($snapshot?->sum_delivered ?? 0),
                'total_remaining_qty' => (int) ($snapshot?->sum_remaining ?? 0),
            ],
            'movements_summary' => [
                'new_lots_stocked_count' => (int) ($stockedInRange?->cnt ?? 0),
                'new_qty_stocked'        => (int) ($stockedInRange?->qty_sum ?? 0),
                'qty_dispatched_out'     => $dispatchedQty,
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
