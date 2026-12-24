<?php

namespace Modules\AiWorkflow\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Services\AiWorkflowRunService;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `workflow.control_run` cho Center Agent (Mai)
 * duyệt bước chờ (`approve`/`reject`), dừng phiên (`cancel`), chuyển nhân viên
 * (`escalate`) hoặc tạm hoãn nhắc khách (`pause_timeout`) qua `AiWorkflowRunService`.
 * =====================================================================
 */
class ControlWorkflowRunTool implements StudioToolContract, HasToolMetadataContract
{
    public const KEY = 'workflow.control_run';

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'aiworkflow';
    }

    public function label(): string
    {
        return 'Điều khiển phiên chạy AI Workflow';
    }

    public function description(): string
    {
        return 'Cho phép Chủ shop điều khiển phiên AI Workflow từ Phòng Điều hành: duyệt/từ chối cổng chờ duyệt (approve/reject), dừng phiên (cancel), chuyển nhân viên xử lý (escalate) hoặc hủy hẹn nhắc khách (pause_timeout).';
    }

    public function requiredPermission(): ?string
    {
        return 'workflow.manage';
    }

    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_SPECIFIC;
    }

    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_WRITE;
    }

    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        return new class($owner, $context) implements Tool
        {
            public function __construct(
                protected ControlWorkflowRunTool $owner,
                protected AgentExecutionContextContract $context,
            ) {}

            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            public function handle(Request $request): Stringable|string
            {
                return $this->owner->execute($request->all(), $this->context);
            }

            public function schema(JsonSchema $schema): array
            {
                return [
                    'action' => $schema->string()
                        ->enum(['approve', 'reject', 'cancel', 'escalate', 'pause_timeout'])
                        ->required()
                        ->description('Hành động điều khiển phiên chạy.'),
                    'run_id' => $schema->integer()
                        ->min(1)
                        ->description('ID phiên chạy `ai_workflow_runs.id` (ưu tiên truyền trực tiếp nếu đã biết).'),
                    'correlation_id' => $schema->integer()
                        ->min(1)
                        ->description('ID đối tượng gắn (vd: ID hội thoại OmniInbox) dùng để tìm phiên đang mở khi chưa có `run_id`.'),
                    'correlation_type' => $schema->string()
                        ->description('Loại đối tượng gắn (mặc định `inbox_conversation`).'),
                    'reason' => $schema->string()
                        ->description('Ghi chú duyệt hoặc lý do dừng / chuyển nhân viên.'),
                ];
            }
        };
    }

    /**
     * @param  array<string, mixed>  $args
     */
    public function execute(array $args, AgentExecutionContextContract $context): string
    {
        $action = strtolower(trim((string) ($args['action'] ?? '')));
        if (! in_array($action, ['approve', 'reject', 'cancel', 'escalate', 'pause_timeout'], true)) {
            return $this->encodeJson([
                'ok'      => false,
                'error'   => 'invalid_action',
                'message' => 'Hành động chỉ hỗ trợ: approve, reject, cancel, escalate, pause_timeout.',
            ]);
        }

        $run = $this->resolveTargetRun($args);
        if ($run === null) {
            return $this->encodeJson([
                'ok'      => false,
                'error'   => 'run_not_found',
                'message' => 'Không tìm thấy phiên chạy AI Workflow đang mở phù hợp.',
            ]);
        }

        $reason = trim((string) ($args['reason'] ?? ''));
        $runService = app(AiWorkflowRunService::class);

        try {
            if ($action === 'approve' || $action === 'reject') {
                $decision = $action === 'approve' ? 'approved' : 'rejected';
                $bundle = $runService->approveRun($run, $decision, $reason ?: null, $context->userId());

                return $this->encodeJson([
                    'ok'      => true,
                    'action'  => $action,
                    'run_id'  => (int) $run->id,
                    'status'  => $bundle['result']['status'] ?? null,
                    'replies' => $bundle['result']['replies'] ?? [],
                    'message' => $action === 'approve'
                        ? "Đã duyệt phiên #{$run->id} và cho quy trình đi tiếp."
                        : "Đã từ chối bước chờ duyệt của phiên #{$run->id}.",
                ]);
            }

            if ($action === 'pause_timeout') {
                if (! $run->statusEnum()->isActive()) {
                    throw new InvalidArgumentException("Phiên #{$run->id} đã kết thúc (`{$run->status}`).");
                }

                $run->update([
                    'timeout_at'       => null,
                    'timeout_handle'   => null,
                    'last_activity_at' => now(),
                ]);

                return $this->encodeJson([
                    'ok'      => true,
                    'action'  => 'pause_timeout',
                    'run_id'  => (int) $run->id,
                    'status'  => $run->status,
                    'message' => "Đã hủy lịch nhắc tự động cho phiên #{$run->id}.",
                ]);
            }

            if ($action === 'cancel') {
                $runService->cancelRun($run, $reason ?: 'Đã dừng phiên theo lệnh từ Center Agent.');

                return $this->encodeJson([
                    'ok'      => true,
                    'action'  => 'cancel',
                    'run_id'  => (int) $run->id,
                    'status'  => WorkflowRunStatus::Cancelled->value,
                    'message' => "Đã dừng phiên Workflow #{$run->id}.",
                ]);
            }

            $runService->escalateRun($run, $reason ?: 'Chuyển nhân viên theo lệnh Chủ shop từ Center Agent.', 'center_agent');

            return $this->encodeJson([
                'ok'      => true,
                'action'  => 'escalate',
                'run_id'  => (int) $run->id,
                'status'  => WorkflowRunStatus::Escalated->value,
                'message' => "Đã dừng Workflow #{$run->id} và chuyển hội thoại sang nhân viên xử lý.",
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->encodeJson([
                'ok'      => false,
                'error'   => 'action_rejected',
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $args
     */
    protected function resolveTargetRun(array $args): ?AiWorkflowRun
    {
        $runId = isset($args['run_id']) && is_numeric($args['run_id']) ? (int) $args['run_id'] : 0;
        if ($runId > 0) {
            return AiWorkflowRun::query()->find($runId);
        }

        $correlationId = isset($args['correlation_id']) && is_numeric($args['correlation_id']) ? (int) $args['correlation_id'] : 0;
        if ($correlationId > 0) {
            $correlationType = trim((string) ($args['correlation_type'] ?? 'inbox_conversation')) ?: 'inbox_conversation';

            return AiWorkflowRun::query()
                ->forCorrelation($correlationType, $correlationId)
                ->where('is_sandbox', false)
                ->active()
                ->latest('id')
                ->first();
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function encodeJson(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }
}
