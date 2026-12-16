<?php

namespace Modules\Payment\Ai\Reports;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Contracts\ReportMetricProviderContract;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Enums\PaymentTransactionType;
use Modules\Payment\Models\Payment;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cung cấp số liệu tổng hợp `COUNT` / `SUM` của module
 * Thanh toán (`payment`) cho Tool `studio.executive_summary`.
 * =====================================================================
 *
 * Tổng hợp dòng tiền thực thu đã xác nhận, tổng hoàn tiền, số tiền chờ đối
 * soát (`pending`) và phân bổ theo phương thức thanh toán trong khoảng ngày.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / label() / description() / requiredPermission().
 * - summarize(?CarbonInterface $from, ?CarbonInterface $to).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Khoảng ngày tùy chọn `?$from`, `?$to`.
 * - OUTPUT: Mảng `{pending_snapshot, cashflow_summary}` phục vụ Center Agent.
 * =====================================================================
 */
class PaymentReportMetricProvider implements ReportMetricProviderContract
{
    public const KEY = 'payment';

    /**
     * CHỨC NĂNG: Trả khóa domain `'payment'`.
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
        return 'Dòng tiền Thanh toán & Đối soát';
    }

    /**
     * CHỨC NĂNG: Trả mô tả ngắn phạm vi chỉ số thanh toán.
     * INPUT: Không có. OUTPUT: string.
     */
    public function description(): string
    {
        return 'Tổng hợp thực thu xác nhận, tổng hoàn tiền, giao dịch đang chờ đối soát và phân tích theo phương thức thanh toán.';
    }

    /**
     * CHỨC NĂNG: Trả quyền Spatie bắt buộc (`payment.view`).
     * INPUT: Không có. OUTPUT: ?string.
     */
    public function requiredPermission(): ?string
    {
        return 'payment.view';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tính snapshot giao dịch chờ đối soát và dòng tiền thu/chi theo kỳ.
     * =====================================================================
     *
     * INPUT: ?CarbonInterface $from, ?CarbonInterface $to.
     * OUTPUT: array<string, mixed>.
     * SIDE EFFECT: Chỉ đọc DB.
     * =====================================================================
     */
    public function summarize(?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        $pendingAgg = Payment::query()
            ->where('status', PaymentStatus::Pending->value)
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(amount), 0) as sum_amount')
            ->first();

        $rangeQuery = Payment::query();
        $this->applyDateRange($rangeQuery, 'created_at', $from, $to);

        $confirmedAgg = (clone $rangeQuery)
            ->where('status', PaymentStatus::Confirmed->value)
            ->selectRaw('COUNT(*) as cnt')
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN transaction_type = ? THEN amount ELSE 0 END), 0) as sum_in',
                [PaymentTransactionType::Payment->value],
            )
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN transaction_type = ? THEN amount ELSE 0 END), 0) as sum_refund',
                [PaymentTransactionType::Refund->value],
            )
            ->first();

        $byMethod = (clone $rangeQuery)
            ->where('status', PaymentStatus::Confirmed->value)
            ->where('transaction_type', PaymentTransactionType::Payment->value)
            ->selectRaw('method, COALESCE(SUM(amount), 0) as sum_amount')
            ->groupBy('method')
            ->pluck('sum_amount', 'method')
            ->map(static fn ($v): float => round((float) $v, 2))
            ->all();

        $confirmedIn = round((float) ($confirmedAgg?->sum_in ?? 0), 2);
        $confirmedRefund = round((float) ($confirmedAgg?->sum_refund ?? 0), 2);

        return [
            'pending_snapshot' => [
                'pending_transactions_count' => (int) ($pendingAgg?->cnt ?? 0),
                'pending_amount'             => round((float) ($pendingAgg?->sum_amount ?? 0), 2),
            ],
            'cashflow_summary' => [
                'confirmed_transactions_count' => (int) ($confirmedAgg?->cnt ?? 0),
                'total_confirmed_payment'      => $confirmedIn,
                'total_confirmed_refund'       => $confirmedRefund,
                'net_collected'                => round(max(0.0, $confirmedIn - $confirmedRefund), 2),
                'collected_by_method'          => $byMethod,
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
