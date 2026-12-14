<?php

namespace Modules\Customer\Ai\Reports;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Contracts\ReportMetricProviderContract;
use Modules\Customer\Models\Customer;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cung cấp số liệu tổng hợp `COUNT` của module Customer
 * (`customer`) cho Tool `studio.executive_summary`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / label() / description() / requiredPermission(): metadata & quyền `customer.view`.
 * - summarize(?CarbonInterface $from, ?CarbonInterface $to): tổng hợp tổng khách, khách mới và khách phát sinh đơn.
 * - applyDateRange(Builder, string, ?CarbonInterface, ?CarbonInterface): lọc mốc thời gian tùy chọn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Khoảng ngày tùy chọn `?$from`, `?$to`.
 * - OUTPUT: Mảng chỉ số khách hàng CRM `array<string, int>`.
 * =====================================================================
 */
class CustomerReportMetricProvider implements ReportMetricProviderContract
{
    public const KEY = 'customer';

    /** CHỨC NĂNG: Trả khóa domain 'customer'. INPUT: không. OUTPUT: string. */
    public function key(): string
    {
        return self::KEY;
    }

    /** CHỨC NĂNG: Trả nhãn tiếng Việt của section khách hàng CRM. INPUT: không. OUTPUT: string. */
    public function label(): string
    {
        return 'Khách hàng CRM';
    }

    /** CHỨC NĂNG: Trả mô tả ngắn phạm vi chỉ số khách hàng. INPUT: không. OUTPUT: string. */
    public function description(): string
    {
        return 'Tổng hợp tổng khách hàng CRM đang hoạt động, khách hàng mới và khách phát sinh đơn.';
    }

    /** CHỨC NĂNG: Trả quyền Spatie bắt buộc (`customer.view`). INPUT: không. OUTPUT: ?string. */
    public function requiredPermission(): ?string
    {
        return 'customer.view';
    }

    /**
     * CHỨC NĂNG: Tính tổng khách hàng CRM và khách hàng mới tạo trong khoảng ngày (nếu có).
     *
     * @return array<string, mixed>
     */
    public function summarize(?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        $totalCustomers = (int) Customer::query()->count();
        $activeCustomers = (int) Customer::query()->active()->count();

        $newQuery = Customer::query();
        $this->applyDateRange($newQuery, 'created_at', $from, $to);
        $newCustomersCount = (int) $newQuery->count();

        $orderedQuery = Customer::query()->whereNotNull('last_order');
        $this->applyDateRange($orderedQuery, 'last_order', $from, $to);
        $orderedCustomersCount = (int) $orderedQuery->count();

        return [
            'total_customers'             => $totalCustomers,
            'active_customers'            => $activeCustomers,
            'new_customers_count'         => $newCustomersCount,
            'customers_with_orders_count' => $orderedCustomersCount,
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
