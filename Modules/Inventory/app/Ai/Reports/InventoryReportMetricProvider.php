<?php

namespace Modules\Inventory\Ai\Reports;

use Carbon\CarbonInterface;
use Modules\Core\Contracts\ReportMetricProviderContract;
use Modules\Inventory\Models\InventoryItem;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cung cấp chỉ số Tồn kho cho Tool `studio.executive_summary`.
 * =====================================================================
 */
class InventoryReportMetricProvider implements ReportMetricProviderContract
{
    public const KEY = 'inventory';

    public function key(): string
    {
        return self::KEY;
    }

    public function description(): string
    {
        return 'Thống kê tổng số SKU, số lượng thực tế trong kho, giữ chỗ đơn hàng, khả dụng và cảnh báo hết hàng.';
    }

    public function label(): string
    {
        return 'Tồn kho & giữ chỗ đơn hàng';
    }

    public function requiredPermission(): ?string
    {
        return 'inventory.view';
    }

    /**
     * @return array<string, mixed>
     */
    public function summarize(?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        $row = InventoryItem::query()
            ->selectRaw('COUNT(*) as total_skus')
            ->selectRaw('SUM(CASE WHEN available_qty <= 0 THEN 1 ELSE 0 END) as out_of_stock_skus')
            ->selectRaw('SUM(CASE WHEN available_qty > 0 AND available_qty <= low_stock_threshold THEN 1 ELSE 0 END) as low_stock_skus')
            ->selectRaw('COALESCE(SUM(on_hand_qty), 0) as total_on_hand')
            ->selectRaw('COALESCE(SUM(reserved_qty), 0) as total_reserved')
            ->selectRaw('COALESCE(SUM(available_qty), 0) as total_available')
            ->first();

        return [
            'total_skus'        => (int) ($row->total_skus ?? 0),
            'out_of_stock_skus' => (int) ($row->out_of_stock_skus ?? 0),
            'low_stock_skus'    => (int) ($row->low_stock_skus ?? 0),
            'total_on_hand'     => (int) ($row->total_on_hand ?? 0),
            'total_reserved'    => (int) ($row->total_reserved ?? 0),
            'total_available'   => (int) ($row->total_available ?? 0),
        ];
    }
}
