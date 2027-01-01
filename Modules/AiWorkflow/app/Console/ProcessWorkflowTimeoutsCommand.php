<?php

namespace Modules\AiWorkflow\Console;

use Illuminate\Console\Command;
use Modules\AiWorkflow\Jobs\TriggerWorkflowTimeoutJob;
use Modules\AiWorkflow\Models\AiWorkflowRun;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Lệnh Artisan quét định kỳ mỗi phút các phiên chạy
 * `AiWorkflowRun` đã đến hạn `timeout_at <= now()` để kích hoạt nhắc khách.
 * CÁC HÀM/METHOD TRONG FILE: handle().
 * INPUT/OUTPUT CỦA CLASS (tổng thể): tùy chọn limit/sync → job timeout cho phiên live.
 * =====================================================================
 */
class ProcessWorkflowTimeoutsCommand extends Command
{
    protected $signature = 'ai-workflow:process-timeouts
        {--limit=100 : Số phiên tối đa xử lý trong 1 lượt quét}
        {--sync : Chạy trực tiếp trong tiến trình hiện tại thay vì đẩy Queue}';

    protected $description = 'Quét các phiên AiWorkflow đang chờ đã quá hạn timeout_at để kích hoạt nhánh nhắc khách.';

    /** INPUT: Tùy chọn CLI. OUTPUT: Mã thoát; SIDE EFFECT: dispatch timeout, loại Shadow/Sandbox. */
    public function handle(): int
    {
        $limit = max(1, min(500, (int) $this->option('limit')));
        $sync = (bool) $this->option('sync');

        $dueRunIds = AiWorkflowRun::query()
            ->dueTimeout()
            ->where('is_sandbox', false)
            ->where('is_shadow', false)
            ->orderBy('timeout_at')
            ->limit($limit)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        foreach ($dueRunIds as $runId) {
            if ($sync) {
                TriggerWorkflowTimeoutJob::dispatchSync($runId);
            } else {
                TriggerWorkflowTimeoutJob::dispatch($runId);
            }
        }

        $count = count($dueRunIds);
        $this->info("Đã kích hoạt xử lý timeout cho {$count} phiên Workflow.");

        return self::SUCCESS;
    }
}
