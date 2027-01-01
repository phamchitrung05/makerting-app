<?php

namespace Modules\AiWorkflow\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\AiWorkflow\Services\AiWorkflowService;
use Modules\AiWorkflow\Services\Graph\WorkflowGraphValidator;
use Modules\AiWorkflow\Services\Nodes\AiToolActionNodeExecutor;
use Modules\AiWorkflow\Services\Nodes\Groups\AbstractAiNode;
use Modules\AiWorkflow\Services\Nodes\Groups\AbstractFlowPauseNode;
use Modules\AiWorkflow\Services\Nodes\Groups\AbstractPhpLogicNode;
use Modules\AiWorkflow\Services\Nodes\Groups\AbstractTriggerNode;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\Contracts\SystemWorkflowRegistryContract;
use Modules\Core\Contracts\WorkflowCallableToolContract;
use Modules\Core\Contracts\WorkflowNodeContract;
use Modules\Core\Contracts\WorkflowNodeRegistryContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\Identity\Models\User;
use Modules\Order\Services\CustomerNotice\OrderNoticeConfig;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử tích hợp phân cấp Node, catalog và quyền/schema Tool.
 * CÁC HÀM/METHOD TRONG FILE:
 * - setUp(): chặn HTTP thật.
 * - test_catalog_separates_nine_nodes_and_all_thirty_four_tools(): API/registry.
 * - test_publish_validates_required_fields_and_accepts_slot_interpolation(): xuất bản thật.
 * - test_system_debt_workflow_remains_publishable(): bảo vệ graph hệ thống.
 * - test_ai_tool_uses_workflow_owner_and_propagates_live_transient_errors(): quyền/retry.
 * - owner(), graph(): dữ liệu giả và đồ thị tối thiểu.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): fixture SQLite :memory: → assertion; không gọi AI/HTTP thật.
 * =====================================================================
 */
class WorkflowNodeHierarchyAndToolSchemaTest extends TestCase
{
    use RefreshDatabase;

    /** INPUT: Không có. OUTPUT: Môi trường test chặn HTTP ngoài. */
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    /** INPUT: Registry và API thật. OUTPUT: Đúng chín Node/13 Tool PHP/7 AI/14 Tool nội bộ. */
    public function test_catalog_separates_nine_nodes_and_all_thirty_four_tools(): void
    {
        Sanctum::actingAs($this->owner(['workflow.view']), ['*']);
        $catalog = $this->getJson('/api/v1/admin/ai-workflow/catalog')->assertOk()->json('data');
        $nodes = array_column($catalog['node_types'], null, 'value');
        $this->assertCount(9, $nodes);
        $groups = [
            'trigger' => [AbstractTriggerNode::class, ['trigger']],
            'ai' => [AbstractAiNode::class, ['ai_router', 'ai_tool_action', 'agent_step']],
            'php_logic' => [AbstractPhpLogicNode::class, ['condition', 'tool_action']],
            'flow_pause' => [AbstractFlowPauseNode::class, ['collect_brief', 'followup_wait', 'handoff_escalate']],
        ];
        foreach ($groups as $group => [$parent, $types]) {
            foreach ($types as $type) {
                $executor = app(WorkflowNodeRegistryContract::class)->get($type);
                $this->assertInstanceOf(WorkflowNodeContract::class, $executor);
                $this->assertInstanceOf($parent, $executor);
                $this->assertSame($group, $executor->groupKey());
                $this->assertSame($group, $nodes[$type]['group_key']);
            }
        }
        $expected = [
            WorkflowCallableToolContract::KIND_PHP => [
                'studio.query_data', 'studio.aggregate_data', 'studio.search_knowledge',
                'order.upsert_draft_from_chat', 'order.render_quote_image', 'order.list_due_debts', 'order.send_debt_alert',
                'imposition.calculate_and_quote', 'media.attach_library_image', 'omni_inbox.update_contact_info',
                'visual_style.search', 'visual_style.resolve_mix', 'visual_style.select_taste_variant',
            ],
            WorkflowCallableToolContract::KIND_AI => [
                'media.generate_image', 'visual_style.propose_exploration_pack', 'product.match_catalog',
                'imposition.analyze_and_quote_image', 'studio.executive_summary', 'studio.search_web', 'studio.search_web_images',
            ],
            'internal' => [
                'studio.list_resources', 'studio.describe_resource', 'studio.save_knowledge', 'system.health_check', 'studio.delegate_agent',
                'omni_inbox.escalate_to_staff', 'omni_inbox.reply_quote', 'omni_inbox.send_message',
                'omni_inbox.get_conversation_context', 'omni_inbox.search_messages', 'omni_inbox.archive_message_media',
                'workflow.control_run', 'workflow.inspect_runs', 'workflow.toggle_status',
            ],
        ];
        $this->assertCount(34, $catalog['tools']);
        foreach ($expected as $kind => $keys) {
            $items = array_filter($catalog['tools'], static fn (array $tool): bool => $kind === 'internal'
                ? ! $tool['is_workflow_callable'] : $tool['is_workflow_callable'] && $tool['workflow_kind'] === $kind);
            $this->assertEqualsCanonicalizing($keys, array_column($items, 'key'));
            foreach ($items as $tool) {
                if ($kind === 'internal') {
                    $this->assertFalse($tool['is_workflow_callable']);
                    $this->assertNull($tool['workflow_kind']);
                    $this->assertSame([], $tool['workflow_fields']);
                } else {
                    $this->assertTrue($tool['is_workflow_callable']);
                    $this->assertNotEmpty($tool['workflow_fields']);
                }
            }
        }
    }

    /** INPUT: Graph thiếu required rồi graph dùng slots. OUTPUT: Publish thất bại/đạt đúng schema. */
    public function test_publish_validates_required_fields_and_accepts_slot_interpolation(): void
    {
        $owner = $this->owner([]);
        $service = app(AiWorkflowService::class);
        foreach ([['tool_action', 'imposition.calculate_and_quote', ['shape', 'width_mm']],
            ['ai_tool_action', 'imposition.analyze_and_quote_image', ['width_mm']]] as [$type, $key, $required]) {
            $graph = $this->graph($type, $key, []);
            $errors = app(WorkflowGraphValidator::class)->validateForPublish($graph);
            $this->assertCount(count($required), $errors);
            foreach ($errors as $i => $error) {
                $this->assertSame('MISSING_TOOL_ARGUMENT', $error['code']);
                $this->assertSame('action', $error['node_id']);
                $this->assertStringContainsString($required[$i], $error['message']);
            }
            $workflow = $service->create(['code' => uniqid('schema_'), 'name' => 'Schema Tool',
                'trigger_type' => 'inbox_message', 'graph_json' => $graph], $owner->id);
            try {
                $service->publish($workflow, $owner->id);
                $this->fail('Không được xuất bản graph thiếu required.');
            } catch (\Illuminate\Validation\ValidationException $exception) {
                $this->assertNotEmpty($exception->errors());
                $this->assertNull($workflow->fresh()->published_version);
            }
            $args = array_combine($required, array_map(static fn (string $field): string => '{{ slots.' . $field . ' }}', $required));
            $workflow->update(['graph_json' => $this->graph($type, $key, $args)]);
            $this->assertSame([], app(WorkflowGraphValidator::class)->validateForPublish($workflow->graph_json));
            $service->publish($workflow, $owner->id);
            $this->assertSame('published', $workflow->fresh()->status);
        }
    }

    /** INPUT: Định nghĩa thật, cài đặt giả. OUTPUT: Workflow báo công nợ vẫn xuất bản được. */
    public function test_system_debt_workflow_remains_publishable(): void
    {
        $config = Mockery::mock(OrderNoticeConfig::class);
        $config->shouldReceive('debtAlertEnabled')->once()->andReturn(true);
        $config->shouldReceive('debtAlertDays')->once()->andReturn(5);
        $this->app->instance(OrderNoticeConfig::class, $config);
        $definition = app(SystemWorkflowRegistryContract::class)->all()['order_debt_alert_daily']();
        $graph = $definition['graph_json'];
        $this->assertSame([], app(WorkflowGraphValidator::class)->validateForPublish($graph));
        $owner = $this->owner([]);
        $service = app(AiWorkflowService::class);
        $workflow = $service->create(['code' => 'phase4_debt', 'name' => 'Báo nợ',
            'trigger_type' => $definition['trigger_type'], 'graph_json' => $graph], $owner->id);
        $service->publish($workflow, $owner->id);
        $this->assertSame('published', $workflow->fresh()->status);
    }

    /** INPUT: Agent không tool, chủ có/không quyền, lỗi mạng giả. OUTPUT: Quyền độc lập và live ném lỗi retry. */
    public function test_ai_tool_uses_workflow_owner_and_propagates_live_transient_errors(): void
    {
        $owner = $this->owner(['workflow.phase4_tool']);
        $agent = AiAgent::query()->create(['code' => 'phase4_agent', 'name' => 'Agent không Tool', 'module_scope' => 'omni_inbox',
            'system_prompt' => 'Agent kiểm thử', 'is_active' => true, 'enabled_tools_json' => []]);
        $this->assertSame([], $agent->fresh()->enabledTools());
        $agentRunner = Mockery::mock(AgentStudioRunner::class);
        $agentRunner->shouldNotReceive('runSync', 'resolveAgent', 'executePrepared');
        $this->app->instance(AgentStudioRunner::class, $agentRunner);
        $tool = Mockery::mock(StudioToolContract::class . ', ' . WorkflowCallableToolContract::class);
        $tool->shouldReceive('key')->andReturn('test.phase4_ai');
        $tool->shouldReceive('requiredPermission')->andReturn('workflow.phase4_tool');
        $tool->shouldReceive('workflowExecutionKind')->andReturn(WorkflowCallableToolContract::KIND_AI);
        $sdk = Mockery::mock(Tool::class);
        $tool->shouldReceive('toSdkTool')->twice()->withArgs(function (AgentExecutionContextContract $context) use ($owner): bool {
            $this->assertSame($owner->id, $context->userId());
            return true;
        })->andReturn($sdk);
        $sdk->shouldReceive('handle')->once()->withArgs(function (Request $request): bool {
            $this->assertSame(500, $request['qty']);
            return true;
        })->andReturn('{"ok":true}');
        $error = AiGatewayException::network('Mạng tạm thời');
        $sdk->shouldReceive('handle')->once()->andThrow($error);
        app(AgentToolRegistryContract::class)->register($tool);
        $executor = app(AiToolActionNodeExecutor::class);
        $node = ['id' => 'action', 'type' => 'ai_tool_action', 'data' => ['tool_key' => 'test.phase4_ai', 'arguments' => ['qty' => '{{ slots.qty }}']]];
        $input = new WorkflowDispatchInputDto('inbox_message', 'inbox_conversation', 42, payload: ['channel_agent_code' => $agent->code]);
        $context = ['workflow_owner_id' => $owner->id, 'wired_handles' => ['error']];
        $denied = $executor->execute($node, [], $input, ['workflow_owner_id' => $this->owner([])->id, 'wired_handles' => ['error']]);
        $this->assertSame('permission_denied', $denied->output['error']);
        $this->assertSame('success', $executor->execute($node, ['slots' => ['qty' => 500]], $input, $context)->nextHandle);
        $this->expectExceptionObject($error);
        $executor->execute($node, ['slots' => ['qty' => 500]], $input, $context);
    }

    /** INPUT: Quyền cần cấp. OUTPUT: Chủ Workflow giả; SIDE EFFECT: ghi SQLite test. */
    private function owner(array $permissions): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $owner = User::query()->create(['name' => 'Chủ test', 'email' => uniqid('phase4_') . '@example.test', 'password' => 'fixture-only']);
        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'admin']);
            $owner->givePermissionTo($permission);
        }
        return $owner;
    }

    /** INPUT: Loại node, mã Tool, tham số. OUTPUT: Graph hai node không mồ côi. */
    private function graph(string $type, string $key, array $arguments): array
    {
        return ['nodes' => [
            ['id' => 'trigger', 'type' => 'trigger', 'data' => ['trigger_type' => 'inbox_message']],
            ['id' => 'action', 'type' => $type, 'data' => ['tool_key' => $key, 'arguments' => $arguments]],
        ], 'edges' => [['id' => 'edge', 'source' => 'trigger', 'sourceHandle' => 'out', 'target' => 'action']]];
    }
}
