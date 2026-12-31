<?php

namespace Modules\AiWorkflow\Console;

use Illuminate\Console\Command;
use Modules\AiWorkflow\Services\Schedule\WorkflowScheduleDispatcher;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Lệnh chạy mỗi phút, đưa các quy trình tới giờ hẹn vào hàng đợi.
 * =====================================================================
 */
class RunScheduledWorkflowsCommand extends Command
{
    protected $signature = 'ai-workflow:run-scheduled';

    protected $description = 'Đưa các quy trình tới giờ hẹn vào hàng đợi.';

    /** CHỨC NĂNG: Xét lịch và in số lượt đã đưa vào hàng đợi. */
    public function handle(WorkflowScheduleDispatcher $dispatcher): int
    {
        $this->info(sprintf('Đã đưa %d lượt hẹn giờ vào hàng đợi.', $dispatcher->dispatchDue()));

        return self::SUCCESS;
    }
}
