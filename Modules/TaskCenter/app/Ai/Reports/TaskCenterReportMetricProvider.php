<?php

namespace Modules\TaskCenter\Ai\Reports;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Contracts\ReportMetricProviderContract;
use Modules\TaskCenter\Models\AiUsageLog;
use Modules\TaskCenter\Models\SystemAlert;
use Modules\TaskCenter\Models\SystemTaskRun;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cung cấp số liệu tổng hợp `COUNT` / `SUM` của module
 * TaskCenter (`task_center`) cho Tool `studio.executive_summary`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / label() / description() / requiredPermission(): metadata & quyền `task-center.view`.
 * - summarize(?CarbonInterface $from, ?CarbonInterface $to): tổng hợp job nền, cảnh báo chưa đọc & chi phí AI.
 * - applyDateRange(Builder, string, ?CarbonInterface, ?CarbonInterface): lọc mốc thời gian tùy chọn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Khoảng ngày tùy chọn `?$from`, `?$to`.
 * - OUTPUT: Mảng `{tasks_snapshot, unread_alerts, ai_usage}` phục vụ Center Agent.
 * =====================================================================
 */
class TaskCenterReportMetricProvider implements ReportMetricProviderContract
{
    public const KEY = 'task_center';

    /** CHỨC NĂNG: Trả khóa domain 'task_center'. INPUT: không. OUTPUT: string. */
    public function key(): string
    {
        return self::KEY;
    }

    /** CHỨC NĂNG: Trả nhãn tiếng Việt của section tiến trình & chi phí AI. INPUT: không. OUTPUT: string. */
    public function label(): string
    {
        return 'Tiến trình nền, Cảnh báo & Chi phí AI';
    }

    /** CHỨC NĂNG: Trả mô tả ngắn phạm vi chỉ số TaskCenter. INPUT: không. OUTPUT: string. */
    public function description(): string
    {
        return 'Tổng hợp số job đang chạy/bị lỗi, cảnh báo hệ thống chưa đọc và tổng chi phí AI sử dụng theo năng lực (text/vision/image).';
    }

    /** CHỨC NĂNG: Trả quyền Spatie bắt buộc (`task-center.view`). INPUT: không. OUTPUT: ?string. */
    public function requiredPermission(): ?string
    {
        return 'task-center.view';
    }

    /**
     * CHỨC NĂNG: Tổng hợp số job nền, cảnh báo chưa đọc và chi phí AI từ `AiUsageLog`.
     *
     * @return array<string, mixed>
     */
    public function summarize(?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        $activeJobsCount = (int) SystemTaskRun::query()->active()->count();

        $taskQuery = SystemTaskRun::query();
        $this->applyDateRange($taskQuery, 'created_at', $from, $to);

        $failedJobsCount = (int) (clone $taskQuery)
            ->whereIn('status', [SystemTaskRun::STATUS_FAILED, SystemTaskRun::STATUS_PARTIAL])
            ->count();
        $completedJobsCount = (int) (clone $taskQuery)
            ->where('status', SystemTaskRun::STATUS_COMPLETED)
            ->count();

        $unreadAlertsTotal = (int) SystemAlert::query()->unread()->count();
        $unreadCriticalCount = (int) SystemAlert::query()
            ->unread()
            ->where('severity', SystemAlert::SEV_CRITICAL)
            ->count();
        $unreadWarningCount = (int) SystemAlert::query()
            ->unread()
            ->where('severity', SystemAlert::SEV_WARNING)
            ->count();

        $usageQuery = AiUsageLog::query();
        $this->applyDateRange($usageQuery, 'created_at', $from, $to);

        $usageRows = $usageQuery
            ->selectRaw('capability, COUNT(*) as calls_cnt, COALESCE(SUM(input_units), 0) as in_sum, COALESCE(SUM(output_units), 0) as out_sum, COALESCE(SUM(estimated_cost_usd), 0) as cost_sum')
            ->groupBy('capability')
            ->get();

        $totalCostUsd = 0.0;
        $totalCalls = 0;
        $byCapability = [];

        foreach ($usageRows as $row) {
            $cap = (string) ($row->capability ?: 'unknown');
            $cost = round((float) ($row->cost_sum ?? 0), 6);
            $calls = (int) ($row->calls_cnt ?? 0);
            $totalCostUsd += $cost;
            $totalCalls += $calls;

            $byCapability[$cap] = [
                'calls_count'  => $calls,
                'input_units'  => (int) ($row->in_sum ?? 0),
                'output_units' => (int) ($row->out_sum ?? 0),
                'cost_usd'     => $cost,
            ];
        }

        return [
            'tasks_snapshot' => [
                'active_jobs_count'    => $activeJobsCount,
                'failed_jobs_count'    => $failedJobsCount,
                'completed_jobs_count' => $completedJobsCount,
            ],
            'unread_alerts' => [
                'total'    => $unreadAlertsTotal,
                'critical' => $unreadCriticalCount,
                'warning'  => $unreadWarningCount,
            ],
            'ai_usage' => [
                'calls_count'    => $totalCalls,
                'total_cost_usd' => round($totalCostUsd, 6),
                'by_capability'  => $byCapability,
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
