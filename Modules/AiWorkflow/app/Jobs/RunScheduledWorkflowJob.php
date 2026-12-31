<?php

namespace Modules\AiWorkflow\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\AiWorkflow\Services\Schedule\ScheduledWorkflowExecutor;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chạy một lượt hẹn giờ của quy trình trong hàng đợi.
 * =====================================================================
 *
 * Lỗi AI tạm thời thì thử lại tối đa 2 lần, cách nhau 5 phút. Hết lượt thử
 * thì `failed()` ghi lỗi và báo một dòng vào phòng Điều hành.
 * =====================================================================
 */
class RunScheduledWorkflowJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 300;

    /** Ngắn hơn giới hạn 150 giây của worker để job tự dừng và vào `failed()`. */
    public int $timeout = 140;

    public bool $failOnTimeout = true;

    public int $uniqueFor = 3600;

    public function __construct(public readonly int $slotId)
    {
        $this->onQueue((string) config('aiworkflow.queue', 'ai-agent'));
    }

    /** CHỨC NĂNG: Khóa để một lượt không nằm hai lần trong hàng đợi. */
    public function uniqueId(): string
    {
        return (string) $this->slotId;
    }

    /** CHỨC NĂNG: Chạy lượt. EXCEPTION: lỗi tạm thời được ném lại để thử lại. */
    public function handle(ScheduledWorkflowExecutor $executor): void
    {
        $executor->run($this->slotId);
    }

    /** CHỨC NĂNG: Hết lượt thử thì ghi lỗi và báo chủ shop. */
    public function failed(?Throwable $e): void
    {
        app(ScheduledWorkflowExecutor::class)->fail($this->slotId, $e?->getMessage() ?? 'Job bị dừng.');
    }
}
