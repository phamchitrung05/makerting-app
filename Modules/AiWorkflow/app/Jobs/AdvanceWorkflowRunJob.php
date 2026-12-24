<?php

namespace Modules\AiWorkflow\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Queue Job chạy nền một lượt tiến triển (`tick`) của
 * `AiWorkflow` trên hàng đợi `ai-agent`.
 * =====================================================================
 */
class AdvanceWorkflowRunJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 180;

    /**
     * @param  array<string, mixed>  $inputPayload
     */
    public function __construct(
        public readonly array $inputPayload,
    ) {
        $this->onQueue((string) config('aiworkflow.queue', 'ai-agent'));
    }

    public function handle(WorkflowDispatcherContract $dispatcher): void
    {
        $dispatcher->dispatch(WorkflowDispatchInputDto::fromArray($this->inputPayload));
    }
}
