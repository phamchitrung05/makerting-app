<?php

namespace Modules\OmniInbox\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Job nền chạy ngầm đối chiếu AI Workflow ở chế độ Shadow
 * (`RunShadowWorkflowJob` — không gửi tin thật, không ghi DB nghiệp vụ).
 * =====================================================================
 *
 * Khi kênh OmniInbox bật `settings_json.ai_workflow_mode = 'shadow'`:
 * - Agent tư vấn tự do vẫn trả lời khách thật với độ trễ bằng 0.
 * - Job này chạy song song trên queue `ai-agent` với `isShadow = true`
 *   để ghi nhận đầy đủ nhật ký bước chạy vào `ai_workflow_runs` phục vụ đối chiếu.
 * =====================================================================
 */
class RunShadowWorkflowJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 180;

    /**
     * @param  array<string, mixed>  $dispatchDtoPayload
     */
    public function __construct(
        public readonly array $dispatchDtoPayload,
    ) {
        $this->onQueue((string) config('omniinbox.queues.ai', 'ai-agent'));
    }

    public function handle(): void
    {
        if (! app()->bound(WorkflowDispatcherContract::class)) {
            return;
        }

        $data = $this->dispatchDtoPayload;
        $data['is_shadow'] = true;
        $data['is_sandbox'] = false;

        try {
            app(WorkflowDispatcherContract::class)->dispatch(WorkflowDispatchInputDto::fromArray($data));
        } catch (Throwable $e) {
            Log::warning('OmniInbox Shadow Workflow run failed safely', [
                'workflow_id'    => $data['workflow_id'] ?? null,
                'correlation_id' => $data['correlation_id'] ?? null,
                'error'          => $e->getMessage(),
            ]);
        }
    }
}
