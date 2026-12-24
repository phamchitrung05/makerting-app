<?php

namespace Modules\AiWorkflow\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\AiAgentStudio\Ai\Presets\CentralAssistantPreset;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiWorkflow\Ai\Entities\AiWorkflowRunQueryEntity;
use Modules\AiWorkflow\Ai\Tools\ControlWorkflowRunTool;
use Modules\AiWorkflow\Ai\Tools\InspectWorkflowRunsTool;
use Modules\AiWorkflow\Ai\Tools\ToggleWorkflowStatusTool;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Models\AiWorkflowVersion;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\Contracts\WorkflowChannelResponderContract;
use Modules\Core\Contracts\WorkflowChannelResponderRegistryContract;
use Modules\Core\DTOs\QueryEntityRequestDto;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test xác minh Task W9 phần Center Agent (Mai) —
 * `AiWorkflowRunQueryEntity` và 3 Tool (`workflow.inspect_runs`,
 * `workflow.control_run`, `workflow.toggle_status`).
 * =====================================================================
 */
class AiWorkflowCenterAgentToolsTest extends TestCase
{
    use RefreshDatabase;

    private function makePublishedApprovalWorkflow(string $code = 'wf_w9_center_test'): AiWorkflow
    {
        $graph = [
            'nodes' => [
                ['id' => 't1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => ['label' => 'Tin nhắn mới', 'trigger_type' => 'inbox_message']],
                [
                    'id'       => 'a1',
                    'type'     => 'handoff_escalate',
                    'position' => ['x' => 300, 'y' => 0],
                    'data'     => [
                        'label'            => 'Cổng duyệt báo giá',
                        'mode'             => 'approval',
                        'approval_message' => 'Xin duyệt báo giá cho khách.',
                        'timeout_seconds'  => 3600,
                    ],
                ],
                [
                    'id'       => 'e1',
                    'type'     => 'handoff_escalate',
                    'position' => ['x' => 600, 'y' => 0],
                    'data'     => [
                        'label'      => 'Chuyển nhân viên chốt',
                        'mode'       => 'escalate',
                        'reason'     => 'Đã duyệt báo giá, mời nhân viên xác nhận đơn.',
                        'reply_text' => 'Dạ báo giá đã được duyệt rồi ạ!',
                    ],
                ],
            ],
            'edges' => [
                ['id' => 'edge_1', 'source' => 't1', 'sourceHandle' => 'out', 'target' => 'a1'],
                ['id' => 'edge_ok', 'source' => 'a1', 'sourceHandle' => 'approved', 'target' => 'e1'],
            ],
        ];

        $wf = AiWorkflow::query()->create([
            'code'              => $code,
            'name'              => 'Quy trình Báo giá Tem Nhãn',
            'module_scope'      => 'omni_inbox',
            'trigger_type'      => 'inbox_message',
            'status'            => 'published',
            'published_version' => 1,
            'is_active'         => true,
            'graph_json'        => $graph,
        ]);

        AiWorkflowVersion::query()->create([
            'workflow_id'  => $wf->id,
            'version'      => 1,
            'name'         => $wf->name,
            'trigger_type' => 'inbox_message',
            'graph_json'   => $graph,
            'checksum'     => hash('sha256', json_encode($graph)),
            'published_at' => now(),
        ]);

        return $wf;
    }

    public function test_center_agent_registers_workflow_entity_and_three_tools(): void
    {
        $entityRegistry = app(QueryableEntityRegistryContract::class);
        $toolRegistry = app(AgentToolRegistryContract::class);

        $this->assertNotNull($entityRegistry->get(AiWorkflowRunQueryEntity::ENTITY_KEY));
        $this->assertNotNull($toolRegistry->get(InspectWorkflowRunsTool::KEY));
        $this->assertNotNull($toolRegistry->get(ControlWorkflowRunTool::KEY));
        $this->assertNotNull($toolRegistry->get(ToggleWorkflowStatusTool::KEY));

        $presetDef = (new CentralAssistantPreset())->definition();
        $this->assertContains(InspectWorkflowRunsTool::KEY, $presetDef['enabled_tools_json']);
        $this->assertContains(ControlWorkflowRunTool::KEY, $presetDef['enabled_tools_json']);
        $this->assertContains(ToggleWorkflowStatusTool::KEY, $presetDef['enabled_tools_json']);
        $this->assertContains(AiWorkflowRunQueryEntity::ENTITY_KEY, $presetDef['allowed_query_entities_json']);
    }

    public function test_query_entity_and_inspect_tool_summarize_live_runs_excluding_sandbox(): void
    {
        $wf = $this->makePublishedApprovalWorkflow();

        $waitingRun = AiWorkflowRun::query()->create([
            'workflow_id'        => $wf->id,
            'workflow_version'   => 1,
            'correlation_type'   => 'inbox_conversation',
            'correlation_id'     => 101,
            'status'             => WorkflowRunStatus::WaitingApproval->value,
            'current_node_id'    => 'a1',
            'state_json'         => ['slots' => ['qty' => 500]],
            'missing_slots_json' => ['size'],
            'is_sandbox'         => false,
            'timeout_at'         => now()->addHour(),
            'started_at'         => now()->subMinutes(10),
            'last_activity_at'   => now()->subMinutes(2),
        ]);

        // Sandbox run phải bị ẩn khỏi truy vấn mặc định của Center Agent.
        AiWorkflowRun::query()->create([
            'workflow_id'      => $wf->id,
            'workflow_version' => 1,
            'correlation_type' => 'sandbox',
            'correlation_id'   => 999,
            'status'           => WorkflowRunStatus::Failed->value,
            'current_node_id'  => 'a1',
            'is_sandbox'       => true,
            'last_error'       => 'Lỗi sandbox không được tính vào báo cáo live',
            'started_at'       => now(),
            'last_activity_at' => now(),
        ]);

        $entity = new AiWorkflowRunQueryEntity();
        $rows = $entity->executeQuery(new QueryEntityRequestDto(
            entity: AiWorkflowRunQueryEntity::ENTITY_KEY,
            fields: $entity->defaultFields(),
            filters: ['active_only' => true],
            includes: ['workflow'],
            limit: 10,
        ));

        $this->assertCount(1, $rows);
        $this->assertSame($waitingRun->id, $rows[0]['id']);
        $this->assertSame('Cổng duyệt báo giá', $rows[0]['current_node_label']);
        $this->assertSame($wf->code, $rows[0]['workflow']['code']);

        $ctx = new AgentExecutionContext(userId: 1);
        $inspectPayload = json_decode((new InspectWorkflowRunsTool())->execute(['status' => 'active'], $ctx), true);

        $this->assertTrue($inspectPayload['ok']);
        $this->assertSame(1, $inspectPayload['summary']['waiting_approval']);
        $this->assertSame(0, $inspectPayload['summary']['failed']);
        $this->assertCount(1, $inspectPayload['runs']);
        $this->assertSame('Cổng duyệt báo giá', $inspectPayload['runs'][0]['current_node_label']);
    }

    public function test_control_run_and_toggle_status_tools_execute_safely(): void
    {
        $wf = $this->makePublishedApprovalWorkflow();

        $sentLog = [];
        $escalateLog = [];
        app(WorkflowChannelResponderRegistryContract::class)->register(new class($sentLog, $escalateLog) implements WorkflowChannelResponderContract
        {
            public function __construct(
                public array &$sentLog,
                public array &$escalateLog,
            ) {}

            public function channelType(): string
            {
                return 'test_conv';
            }

            public function sendReply(int $correlationId, string $text, array $attachments = [], array $meta = []): array
            {
                $this->sentLog[] = [$correlationId, $text];

                return ['ok' => true];
            }

            public function saveDraftForApproval(int $correlationId, string $text, array $attachments = [], array $meta = []): array
            {
                return ['ok' => true];
            }

            public function escalate(int $correlationId, string $reason, array $meta = []): void
            {
                $this->escalateLog[] = [$correlationId, $reason];
            }

            public function isPausedForHuman(int $correlationId): bool
            {
                return false;
            }
        });

        $run = AiWorkflowRun::query()->create([
            'workflow_id'      => $wf->id,
            'workflow_version' => 1,
            'correlation_type' => 'test_conv',
            'correlation_id'   => 77,
            'status'           => WorkflowRunStatus::WaitingApproval->value,
            'current_node_id'  => 'a1',
            'state_json'       => [],
            'timeout_at'       => now()->addHour(),
            'is_sandbox'       => false,
            'started_at'       => now(),
            'last_activity_at' => now(),
        ]);

        $ctx = new AgentExecutionContext(userId: 1);
        $controlTool = new ControlWorkflowRunTool();

        // 1. Hủy nhắc hẹn tự động
        $pauseRes = json_decode($controlTool->execute([
            'action'           => 'pause_timeout',
            'correlation_id'   => 77,
            'correlation_type' => 'test_conv',
        ], $ctx), true);
        $this->assertTrue($pauseRes['ok']);
        $this->assertNull($run->fresh()->timeout_at);

        // 2. Duyệt cổng waiting_approval -> chạy tiếp tới node e1 (escalate + reply_text)
        $approveRes = json_decode($controlTool->execute([
            'action' => 'approve',
            'run_id' => $run->id,
            'reason' => 'Chủ shop đã duyệt trên Phòng Báo Cáo',
        ], $ctx), true);
        $this->assertTrue($approveRes['ok']);
        $this->assertSame(WorkflowRunStatus::Escalated->value, $run->fresh()->status);
        $this->assertCount(1, $sentLog);
        $this->assertCount(1, $escalateLog);

        // 3. Tạm dừng & bật lại quy trình qua workflow.toggle_status
        $toggleTool = new ToggleWorkflowStatusTool();
        $offRes = json_decode($toggleTool->execute([
            'workflow_code' => $wf->code,
            'is_active'     => false,
        ], $ctx), true);
        $this->assertTrue($offRes['ok']);
        $this->assertFalse($wf->fresh()->is_active);

        $onRes = json_decode($toggleTool->execute([
            'workflow_id' => $wf->id,
            'is_active'   => true,
        ], $ctx), true);
        $this->assertTrue($onRes['ok']);
        $this->assertTrue($wf->fresh()->is_active);

        // 4. Quy trình bản nháp (chưa publish) bị chặn không cho bật live
        $draftWf = AiWorkflow::query()->create([
            'code'         => 'wf_w9_draft_only',
            'name'         => 'Bản nháp chưa xuất bản',
            'module_scope' => 'omni_inbox',
            'trigger_type' => 'inbox_message',
            'status'       => 'draft',
            'is_active'    => false,
            'graph_json'   => ['nodes' => [], 'edges' => []],
        ]);
        $draftRes = json_decode($toggleTool->execute([
            'workflow_id' => $draftWf->id,
            'is_active'   => true,
        ], $ctx), true);
        $this->assertFalse($draftRes['ok']);
        $this->assertSame('workflow_not_published', $draftRes['error']);
    }
}
