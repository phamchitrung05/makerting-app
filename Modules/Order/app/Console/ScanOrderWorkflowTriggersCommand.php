<?php

namespace Modules\Order\Console;

use Illuminate\Console\Command;
use Modules\Order\Services\OrderWorkflowTriggerService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Lệnh Artisan quét đơn nháp quá hạn & đơn hoàn thành còn
 * công nợ để kích hoạt các quy trình `AiWorkflow` đã xuất bản (Task W10).
 * =====================================================================
 */
class ScanOrderWorkflowTriggersCommand extends Command
{
    protected $signature = 'order:scan-workflow-triggers
                            {--draft-hours=24 : Số giờ chờ trước khi cảnh báo đơn nháp chưa xác nhận}
                            {--min-unpaid=1 : Ngưỡng dư nợ tối thiểu (VNĐ) để kích hoạt workflow công nợ}
                            {--limit=50 : Số đơn tối đa mỗi lượt quét}';

    protected $description = 'Quét đơn nháp quá hạn xác nhận và đơn hoàn thành còn công nợ để kích hoạt AI Workflow.';

    public function handle(OrderWorkflowTriggerService $triggerService): int
    {
        $draftHours = max(1, (int) $this->option('draft-hours'));
        $minUnpaid = max(0, (float) $this->option('min-unpaid'));
        $limit = max(1, min(200, (int) $this->option('limit')));

        $draftResult = $triggerService->scanDraftUnconfirmedOrders($draftHours, $limit);
        $unpaidResult = $triggerService->scanCompletedUnpaidOrders($minUnpaid, $limit);

        $this->info(sprintf(
            'Đã quét %d đơn nháp (kích hoạt %d phiên) và %d đơn công nợ (kích hoạt %d phiên).',
            $draftResult['scanned'],
            $draftResult['dispatched'],
            $unpaidResult['scanned'],
            $unpaidResult['dispatched'],
        ));

        return self::SUCCESS;
    }
}
