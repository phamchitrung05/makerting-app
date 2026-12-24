<?php

namespace Modules\Payment\Console;

use Illuminate\Console\Command;
use Modules\Payment\Services\PaymentDebtWorkflowService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Lệnh Artisan tổng hợp công nợ hàng ngày và kích hoạt
 * quy trình `payment.debt_report_scheduled` báo cáo Chủ shop (Task W10).
 * =====================================================================
 */
class DispatchDebtWorkflowReportCommand extends Command
{
    protected $signature = 'payment:dispatch-debt-workflow-report';

    protected $description = 'Tổng hợp công nợ đơn hàng và kích hoạt AI Workflow báo cáo Chủ shop.';

    public function handle(PaymentDebtWorkflowService $service): int
    {
        $result = $service->dispatchDebtSummaryReport();

        $this->info(sprintf(
            'Công nợ hiện tại: %d đơn (%sđ) — đã kích hoạt %d phiên Workflow.',
            $result['debt_summary']['total_unpaid_orders'],
            number_format((float) $result['debt_summary']['total_unpaid_amount'], 0, ',', '.'),
            $result['dispatched'],
        ));

        return self::SUCCESS;
    }
}
