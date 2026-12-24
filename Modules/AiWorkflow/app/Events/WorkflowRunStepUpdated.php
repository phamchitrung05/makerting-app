<?php

namespace Modules\AiWorkflow\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Sự kiện phát realtime qua Laravel Reverb mỗi khi
 * `WorkflowGraphRunner` thực thi xong 1 bước để tô sáng Node & Dây trên Canvas.
 * =====================================================================
 */
class WorkflowRunStepUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly int $workflowId,
        public readonly int $runId,
        public readonly array $payload,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('ai-workflow.workflow.' . $this->workflowId),
            new PrivateChannel('ai-workflow.run.' . $this->runId),
        ];
    }

    public function broadcastAs(): string
    {
        return 'workflow.run.step';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
