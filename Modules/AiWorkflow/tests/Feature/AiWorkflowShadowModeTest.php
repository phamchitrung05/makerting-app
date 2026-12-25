<?php

namespace Modules\AiWorkflow\Tests\Feature;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Ai\Contracts\Tool as SdkTool;
use Laravel\Ai\Tools\Request as SdkToolRequest;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Registries\WorkflowChannelResponderRegistry;
use Modules\AiWorkflow\Services\AiWorkflowRunService;
use Modules\AiWorkflow\Services\AiWorkflowService;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\Contracts\WorkflowChannelResponderContract;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Identity\Models\User;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử Chế độ Quan sát ngầm (`Shadow Mode` — Task 6):
 * - Ghi nhận đầy đủ phiên chạy (`is_shadow = true`) và bước chạy vào DB.
 * - Tuyệt đối 0 tin gửi ra Zalo (`sendReply` / `saveDraftForApproval`),
 *   0 cảnh báo `escalate`, 0 hẹn giờ `timeout_at`.
 * - Chặn tuyệt đối các Tool ghi dữ liệu (ví dụ tạo đơn hàng) trong Shadow Mode
 *   nhưng vẫn giả lập kết quả an toàn để ghi trọn trace đối chiếu.
 * - Không trộn lẫn với các phiên Live trong `hasActiveRun` / `findActiveRunSummary` / `summaryForWorkflow`.
 * =====================================================================
 */
class AiWorkflowShadowModeTest extends TestCase
{
    use RefreshDatabase;

    public function test_shadow_mode_records_full_trace_with_zero_outbound_zero_timeout_and_zero_write_tool_side_effects(): void
    {
        $owner = User::query()->create([
            'name'     => 'Shadow Tester',
            'email'    => 'shadow-' . uniqid() . '@example.test',
            'password' => Hash::make('secret123'),
        ]);

        // 1. Đăng ký 1 Responder theo dõi: trong Shadow Mode KHÔNG BAO GIỜ được phép gọi bất kỳ method nào!
        $responderCalls = (object) ['sent' => 0, 'draft' => 0, 'escalated' => 0];
        app(WorkflowChannelResponderRegistry::class)->register(new class($responderCalls) implements WorkflowChannelResponderContract
        {
            public function __construct(private object $calls) {}

            public function channelType(): string { return 'inbox_conversation'; }

            public function sendReply(int $correlationId, string $text, array $attachments = [], array $meta = []): array
            {
                $this->calls->sent++;

                return ['ok' => true, 'status' => 'auto_sent'];
            }

            public function saveDraftForApproval(int $correlationId, string $text, array $attachments = [], array $meta = []): array
            {
                $this->calls->draft++;

                return ['ok' => true, 'status' => 'draft_saved'];
            }

            public function escalate(int $correlationId, string $reason, array $meta = []): void
            {
                $this->calls->escalated++;
            }

            public function isPausedForHuman(int $correlationId): bool { return false; }
        });

        // 2. Đăng ký 1 Write Tool giả lập: trong Shadow Mode KHÔNG ĐƯỢC PHÉP chạy thật!
        $writeToolCalls = (object) ['count' => 0];
        app(AgentToolRegistryContract::class)->register(new class($writeToolCalls) implements StudioToolContract
        {
            public function __construct(private object $calls) {}

            public function key(): string { return 'order.create_real_order_shadow_test'; }

            public function label(): string { return 'Tạo đơn thật'; }

            public function description(): string { return 'Write tool'; }

            public function module(): string { return 'order'; }

            public function requiredPermission(): ?string { return null; }

            public function toSdkTool(AgentExecutionContextContract $context): SdkTool
            {
                $calls = $this->calls;

                return new class($calls) implements SdkTool
                {
                    public function __construct(private object $calls) {}

                    public function description(): string { return 'Write tool'; }

                    public function handle(SdkToolRequest $request): string
                    {
                        $this->calls->count++;

                        return (string) json_encode(['ok' => true, 'order_id' => 999]);
                    }

                    public function schema(JsonSchema $schema): array { return []; }
                };
            }
        });

        /** @var AiWorkflowService $service */
        $service = app(AiWorkflowService::class);
        $wf = $service->create([
            'code'         => 'wf_shadow_safety_check',
            'name'         => 'Workflow Kiểm chứng Shadow Mode',
            'module_scope' => 'omni_inbox',
            'trigger_type' => 'inbox_message',
            'graph_json'   => [
                'nodes' => [
                    ['id' => 't1', 'type' => 'trigger', 'data' => []],
                    [
                        'id'   => 'w1_create_order',
                        'type' => 'tool_action',
                        'data' => [
                            'tool_key'   => 'order.create_real_order_shadow_test',
                            'output_key' => 'draft_order',
                            'arguments'  => ['qty' => 500],
                        ],
                    ],
                    [
                        'id'   => 'a1_approval',
                        'type' => 'handoff_escalate',
                        'data' => [
                            'mode'             => 'approval',
                            'approval_message' => 'Trình duyệt đơn nháp shadow',
                            'timeout_seconds'  => 3600,
                        ],
                    ],
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 't1', 'sourceHandle' => 'out', 'target' => 'w1_create_order'],
                    ['id' => 'e2', 'source' => 'w1_create_order', 'sourceHandle' => 'success', 'target' => 'a1_approval'],
                ],
            ],
        ], $owner->id);
        $service->publish($wf, $owner->id);

        /** @var WorkflowDispatcherContract $dispatcher */
        $dispatcher = app(WorkflowDispatcherContract::class);
        $res = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: WorkflowDispatchInputDto::TRIGGER_INBOX_MESSAGE,
            correlationType: 'inbox_conversation',
            correlationId: 901,
            workflowId: $wf->id,
            messageText: 'Chốt in 500 tem giúp chị',
            isSandbox: false,
            isShadow: true,
        ));

        $this->assertSame(WorkflowRunStatus::WaitingApproval->value, $res['status']);
        $this->assertSame(3, $res['steps_executed']);
        $this->assertSame('shadow', $res['replies'][0]['mode']);

        // 0 outbound, 0 draft, 0 escalate, 0 write tool thực thi thật!
        $this->assertSame(0, $responderCalls->sent);
        $this->assertSame(0, $responderCalls->draft);
        $this->assertSame(0, $responderCalls->escalated);
        $this->assertSame(0, $writeToolCalls->count);
        $this->assertTrue((bool) ($res['state']['draft_order']['shadow_skipped'] ?? false));

        /** @var AiWorkflowRun $run */
        $run = AiWorkflowRun::query()->findOrFail((int) $res['run_id']);
        $this->assertTrue($run->is_shadow);
        $this->assertFalse($run->is_sandbox);
        $this->assertNull($run->timeout_at, 'Shadow run tuyệt đối không được hẹn giờ timeout thật.');

        // Không làm nhiễu live active run / progress card
        $this->assertFalse($dispatcher->hasActiveRun('inbox_conversation', 901));
        $this->assertNull($dispatcher->findActiveRunSummary('inbox_conversation', 901));

        // Summary & filter theo run_mode tách bạch Live / Shadow / Sandbox
        $runService = app(AiWorkflowRunService::class);
        $summary = $runService->summaryForWorkflow($wf->id);
        $this->assertSame(1, $summary['all']);
        $this->assertSame(0, $summary['live']);
        $this->assertSame(1, $summary['shadow']);
        $this->assertSame(0, $summary['sandbox']);
        $this->assertSame(1, $runService->paginateForWorkflow($wf, ['run_mode' => 'shadow'])->total());
        $this->assertSame(0, $runService->paginateForWorkflow($wf, ['run_mode' => 'live'])->total());
    }
}
