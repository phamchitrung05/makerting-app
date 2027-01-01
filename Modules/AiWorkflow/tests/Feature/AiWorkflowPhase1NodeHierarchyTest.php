<?php

namespace Modules\AiWorkflow\Tests\Feature;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Contracts\Tool as SdkTool;
use Laravel\Ai\Tools\Request as SdkToolRequest;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Modules\AiWorkflow\Enums\WorkflowNodeType;
use Modules\AiWorkflow\Services\Engine\WorkflowRunStateManager;
use Modules\AiWorkflow\Services\Graph\WorkflowGraphValidator;
use Modules\AiWorkflow\Services\Nodes\AiToolActionNodeExecutor;
use Modules\AiWorkflow\Services\Nodes\Groups\AbstractAiNode;
use Modules\AiWorkflow\Services\Nodes\Groups\AbstractFlowPauseNode;
use Modules\AiWorkflow\Services\Nodes\Groups\AbstractPhpLogicNode;
use Modules\AiWorkflow\Services\Nodes\Groups\AbstractTriggerNode;
use Modules\AiWorkflow\Services\Nodes\ToolActionNodeExecutor;
use Modules\AiWorkflow\Services\Nodes\Support\WorkflowToolInvocationRunner;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\HasWorkflowNodeDefinitionContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\Contracts\WorkflowCallableToolContract;
use Modules\Core\Contracts\WorkflowNodeContract;
use Modules\Core\Contracts\WorkflowNodeExecutorContract;
use Modules\Core\Contracts\WorkflowNodeRegistryContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Core\DTOs\WorkflowStepResultDto;
use Modules\Core\Traits\ExposesWorkflowToolSchema;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\Identity\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm chứng phân nhóm node và thực thi Tool PHP/AI giai đoạn 1.
 * CÁC HÀM/METHOD TRONG FILE:
 * - test_catalog_groups_preserve_builtin_and_legacy_plugin_contracts(): nhóm và API.
 * - test_schema_trait_maps_types_and_validates_static_and_interpolated_arguments(): schema.
 * - test_publish_and_draft_validation_enforce_kind_and_required_arguments(): kiểm định.
 * - test_ai_tool_uses_owner_permission_interpolation_attachments_and_shadow_guard(): thực thi.
 * - test_transient_errors_retry_only_live_and_other_errors_follow_error_edge(): retry.
 * - test_runner_preserves_idempotency_scopes_and_does_not_repeat_attachments(): cache.
 * - test_ai_execution_id_prefers_tool_result_and_ignores_stale_gateway_run(): liên kết AI.
 * - owner(), toolNode(), graph(): dữ liệu giả trong SQLite :memory:.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): fixture giả → assertion; không gọi AI/HTTP thật.
 * =====================================================================
 */
class AiWorkflowPhase1NodeHierarchyTest extends TestCase
{
    use RefreshDatabase;

    /** INPUT: Không có. OUTPUT: Chín node đúng nhóm, mode/cổng cũ và plugin không cần contract mới. */
    public function test_catalog_groups_preserve_builtin_and_legacy_plugin_contracts(): void
    {
        $registry = app(WorkflowNodeRegistryContract::class);
        $expected = [
            'trigger' => ['trigger', AbstractTriggerNode::class, 'php', ['out']],
            'condition' => ['php_logic', AbstractPhpLogicNode::class, 'php', ['true', 'false']],
            'tool_action' => ['php_logic', AbstractPhpLogicNode::class, 'php', ['success', 'error']],
            'ai_router' => ['ai', AbstractAiNode::class, 'llm', ['fallback']],
            'agent_step' => ['ai', AbstractAiNode::class, 'llm', ['next', 'slot_changed', 'waiting', 'timeout', 'escalate']],
            'ai_tool_action' => ['ai', AbstractAiNode::class, 'llm', ['success', 'error']],
            'collect_brief' => ['flow_pause', AbstractFlowPauseNode::class, 'pause', ['complete', 'deferred', 'timeout', 'escalate']],
            'followup_wait' => ['flow_pause', AbstractFlowPauseNode::class, 'pause', ['reminded', 'max_reached']],
            'handoff_escalate' => ['flow_pause', AbstractFlowPauseNode::class, 'php', []],
        ];
        foreach ($expected as $type => [$group, $parent, $mode, $handles]) {
            $executor = $registry->get($type);
            $this->assertInstanceOf(WorkflowNodeContract::class, $executor);
            $this->assertInstanceOf($parent, $executor);
            $this->assertSame($group, $executor->groupKey());
            $this->assertSame($mode, $executor->executionMode());
            $this->assertSame($handles, $executor->allowedSourceHandles());
            $this->assertSame($group === 'flow_pause' && $type !== 'handoff_escalate', $executor->pausesExecution());
            $this->assertSame($group, WorkflowNodeType::from($type)->toCatalogItem()['group_key']);
            $this->assertSame($mode, WorkflowNodeType::from($type)->executionMode());
        }
        $this->assertSame(['approved', 'rejected', 'timeout'], $registry->get('handoff_escalate')->allowedSourceHandles(['mode' => 'approval']));
        $this->assertTrue($registry->get('handoff_escalate')->pausesExecution(['mode' => 'approval']));
        $this->assertFalse($registry->get('agent_step')->pausesExecution());
        $this->assertTrue($registry->get('agent_step')->pausesExecution(['wait_for_reply' => true]));
        foreach (['trigger', 'ai', 'flow', 'handoff', 'logic', 'action'] as $category) {
            $plugin = Mockery::mock(WorkflowNodeExecutorContract::class . ', ' . HasWorkflowNodeDefinitionContract::class);
            $plugin->shouldReceive('type')->andReturn('test.plugin_' . $category);
            $plugin->shouldReceive('label', 'description')->andReturn('Node ngoài');
            $plugin->shouldReceive('category')->andReturn($category);
            $plugin->shouldReceive('icon')->andReturn('tabler-box');
            $plugin->shouldReceive('color')->andReturn('info');
            $plugin->shouldReceive('executionMode')->andReturn('php');
            $plugin->shouldReceive('pausesExecution')->andReturn(false);
            $plugin->shouldReceive('defaultData', 'configSchema')->andReturn([]);
            $plugin->shouldReceive('allowedSourceHandles')->andReturn(['out']);
            $registry->register($plugin);
        }
        $minimal = Mockery::mock(WorkflowNodeExecutorContract::class);
        $minimal->shouldReceive('type')->andReturn('test.minimal');
        $minimal->shouldReceive('label')->andReturn('Node tối giản');
        $minimal->shouldReceive('executionMode')->andReturn('php');
        $registry->register($minimal);
        Sanctum::actingAs($this->owner(['workflow.view']), ['*']);
        $items = $this->getJson('/api/v1/admin/ai-workflow/catalog')->assertOk()->assertJsonCount(16, 'data.node_types')->json('data.node_types');
        $groups = array_column($items, 'group_key', 'value');
        foreach ($expected as $type => [$group]) {
            $this->assertSame($group, $groups[$type]);
        }
        foreach (['trigger' => 'trigger', 'ai' => 'ai', 'flow' => 'flow_pause', 'handoff' => 'flow_pause', 'logic' => 'php_logic', 'action' => 'php_logic'] as $category => $group) {
            $this->assertSame($group, $groups['test.plugin_' . $category]);
        }
        $this->assertSame('php_logic', $groups['test.minimal']);
    }

    /** INPUT: Schema mẫu. OUTPUT: SDK đúng kiểu và validator không coi 0/false/nội suy là rỗng. */
    public function test_schema_trait_maps_types_and_validates_static_and_interpolated_arguments(): void
    {
        $tool = new WorkflowPhase1SchemaTool();
        $schema = new \Illuminate\JsonSchema\JsonSchemaTypeFactory();
        $properties = $tool->buildSdkSchemaFromWorkflowFields($schema);
        $json = $schema->object($properties)->toArray();
        foreach (['title' => 'string', 'qty' => 'integer', 'price' => 'number', 'enabled' => 'boolean', 'mode' => 'string', 'tags' => 'array', 'payload' => 'string'] as $key => $type) {
            $this->assertSame($type, $json['properties'][$key]['type']);
        }
        $this->assertSame(['one', 'two'], $json['properties']['mode']['enum']);
        $this->assertSame('string', $json['properties']['tags']['items']['type']);
        $this->assertEqualsCanonicalizing(['qty', 'enabled'], $json['required']);
        $this->assertSame(['MISSING_TOOL_ARGUMENT', 'MISSING_TOOL_ARGUMENT'], array_column($tool->validateWorkflowToolArguments([], true), 'code'));
        foreach ([0, '0', '{{ slots.qty }}'] as $qty) {
            $this->assertSame([], $tool->validateWorkflowToolArguments(['qty' => $qty, 'enabled' => false], true));
        }
        $this->assertSame([], $tool->validateWorkflowToolArguments([], false));
        $this->assertCount(2, $tool->validateWorkflowToolArguments(['mode' => 'bad', 'payload' => '{broken'], false));
        $this->assertSame([], $tool->validateWorkflowToolArguments(['mode' => '{{ slots.mode }}', 'payload' => '{{ state.payload }}'], false));
    }

    /** INPUT: Tool PHP, AI, legacy và contract không trait. OUTPUT: Lỗi đúng khi publish/draft. */
    public function test_publish_and_draft_validation_enforce_kind_and_required_arguments(): void
    {
        $registry = app(AgentToolRegistryContract::class);
        $registry->register(new WorkflowPhase1SchemaTool('php'));
        $registry->register(new WorkflowPhase1SchemaTool('ai'));
        $legacy = Mockery::mock(StudioToolContract::class);
        $legacy->shouldReceive('key')->andReturn('test.legacy');
        $registry->register($legacy);
        $bare = Mockery::mock(StudioToolContract::class . ', ' . WorkflowCallableToolContract::class);
        $bare->shouldReceive('key')->andReturn('test.bare');
        $bare->shouldReceive('workflowExecutionKind')->andReturn('php');
        $bare->shouldReceive('workflowFieldsSchema')->andReturn([['key' => 'qty', 'required' => true]]);
        $registry->register($bare);
        $validator = app(WorkflowGraphValidator::class);
        foreach ([['tool_action', 'test.php', []], ['tool_action', 'test.legacy', []], ['ai_tool_action', 'test.ai', []], ['tool_action', 'test.ai', ['mismatched_tool_kind']], ['ai_tool_action', 'test.php', ['mismatched_tool_kind']], ['ai_tool_action', 'test.legacy', ['tool_not_ai_workflow_callable']]] as [$type, $key, $codes]) {
            $this->assertSame($codes, array_column($validator->validateForPublish($this->graph($type, $key, ['qty' => 0, 'enabled' => false])), 'code'));
        }
        $this->assertContains('MISSING_TOOL_ARGUMENT', array_column($validator->validateForPublish($this->graph('tool_action', 'test.php', [])), 'code'));
        $this->assertSame([], $validator->validateForDraft($this->graph('ai_tool_action', 'test.ai', [])));
        $this->assertContains('mismatched_tool_kind', array_column($validator->validateForDraft($this->graph('tool_action', 'test.ai', [])), 'code'));
        $this->assertContains('mismatched_tool_kind', array_column($validator->validateForDraft($this->graph('ai_tool_action', 'test.php', [])), 'code'));
        $this->assertContains('INVALID_TOOL_ARGUMENT', array_column($validator->validateForDraft($this->graph('ai_tool_action', 'test.ai', ['mode' => 'bad'])), 'code'));
        foreach ([0, '0', false, '{{ slots.qty }}'] as $value) {
            $this->assertSame([], $validator->validateForPublish($this->graph('tool_action', 'test.bare', ['qty' => $value])));
        }
        $this->assertContains('MISSING_TOOL_ARGUMENT', array_column($validator->validateForPublish($this->graph('tool_action', 'test.bare', [])), 'code'));
        $runner = app(WorkflowToolInvocationRunner::class);
        foreach ([['idempotency_mode' => 'invalid'], [], ['tool_key' => 'test.unknown']] as $index => $data) {
            $this->assertSame(['invalid_idempotency_mode', 'missing_tool_key', 'unknown_tool_key'][$index], $runner->validateData($data, true, 'ai')[0]['code']);
        }
    }

    /** INPUT: Webhook không userId, chủ có quyền. OUTPUT: Nội suy/ảnh đúng, Shadow và thiếu quyền không gọi Tool. */
    public function test_ai_tool_uses_owner_permission_interpolation_attachments_and_shadow_guard(): void
    {
        $owner = $this->owner(['workflow.test_tool']);
        $agentRunner = Mockery::mock(\Modules\AiAgentStudio\Services\AgentStudioRunner::class);
        $agentRunner->shouldNotReceive('resolveAgent', 'executePrepared');
        $this->app->instance(\Modules\AiAgentStudio\Services\AgentStudioRunner::class, $agentRunner);
        $tool = new WorkflowPhase1SchemaTool(permission: 'workflow.test_tool');
        app(AgentToolRegistryContract::class)->register($tool);
        $executor = app(AiToolActionNodeExecutor::class);
        $node = $this->toolNode(['queue_attachments_for_channel' => true]);
        $state = ['slots' => ['qty' => 500]];
        $input = new WorkflowDispatchInputDto('inbox_message', 'inbox_conversation', 42, payload: ['enabled_tools_json' => []]);
        $context = ['workflow_owner_id' => $owner->id, 'wired_handles' => ['error']];
        $result = $executor->execute($node, $state, $input, $context);
        $this->assertSame('success', $result->nextHandle);
        $this->assertSame(500, $tool->lastArguments['qty']);
        $this->assertSame($owner->id, $tool->context->userId());
        $this->assertSame([], $result->attachments);
        $this->assertSame($tool->result['attachments'], $result->statePatch[WorkflowRunStateManager::PATCH_APPEND_ATTACHMENTS]);
        $shadow = $executor->execute($node, $state, new WorkflowDispatchInputDto('inbox_message', 'inbox_conversation', isShadow: true), $context);
        $this->assertTrue($shadow->output['shadow_blocked_write']);
        $this->assertTrue($shadow->statePatch['last_tool']['shadow_skipped']);
        $denied = $executor->execute($node, $state, new WorkflowDispatchInputDto('inbox_message', 'inbox_conversation', userId: $this->owner([])->id), $context);
        $this->assertSame('error', $denied->nextHandle);
        $this->assertSame('permission_denied', $denied->output['error']);
        $this->assertSame(1, $tool->calls);
    }

    /** INPUT: Lỗi AI tạm thời/vĩnh viễn và chế độ chạy. OUTPUT: Chỉ live ném lại, còn lại rẽ error. */
    public function test_transient_errors_retry_only_live_and_other_errors_follow_error_edge(): void
    {
        $tool = new WorkflowPhase1SchemaTool();
        // Khai báo IMPACT_READ để Shadow và Sandbox thực sự gọi Tool và đi vào nhánh catch lỗi.
        $tool->toolKey = 'test.read_ai';
        $tool->impact = HasToolMetadataContract::IMPACT_READ;
        app(AgentToolRegistryContract::class)->register($tool);
        $node = $this->toolNode(['tool_key' => $tool->key()]);
        $tool->error = AiGatewayException::network('Mạng tạm thời');
        $executor = app(AiToolActionNodeExecutor::class);
        try {
            $executor->execute($node, [], new WorkflowDispatchInputDto('inbox_message', 'test'), ['wired_handles' => ['error']]);
            $this->fail('Lỗi AI live phải được ném lại cho Queue retry.');
        } catch (AiGatewayException $e) {
            $this->assertSame($tool->error, $e);
        }
        foreach ([new WorkflowDispatchInputDto('inbox_message', 'test', isSandbox: true), new WorkflowDispatchInputDto('inbox_message', 'test', isShadow: true), new WorkflowDispatchInputDto('timeout', 'test')] as $input) {
            $this->assertSame('error', $executor->execute($node, [], $input, ['wired_handles' => ['error']])->nextHandle);
        }
        $tool->error = AiGatewayException::auth('Không hợp lệ');
        $this->assertSame('error', $executor->execute($node, [], new WorkflowDispatchInputDto('inbox_message', 'test'), ['wired_handles' => ['error']])->nextHandle);
        $this->assertSame(WorkflowStepResultDto::STATUS_FAILED, $executor->execute($node, [], new WorkflowDispatchInputDto('inbox_message', 'test'))->status);
        $tool->error = AiGatewayException::network('Mạng tạm thời');
        $this->assertSame('error', app(ToolActionNodeExecutor::class)->execute($node, [], new WorkflowDispatchInputDto('inbox_message', 'test'), ['wired_handles' => ['error']])->nextHandle);
    }

    /** INPUT: Ba chế độ cache và phiên bản brief. OUTPUT: Không gọi lại/đính kèm lại khi trúng cache. */
    public function test_runner_preserves_idempotency_scopes_and_does_not_repeat_attachments(): void
    {
        $tool = new WorkflowPhase1SchemaTool();
        app(AgentToolRegistryContract::class)->register($tool);
        $executor = app(AiToolActionNodeExecutor::class);
        $manager = app(WorkflowRunStateManager::class);
        $input = new WorkflowDispatchInputDto('manual', 'test');
        foreach (['none', 'per_run', 'per_brief_version'] as $mode) {
            $node = $this->toolNode(['idempotency_mode' => $mode, 'extract_first_item' => true, 'queue_attachments_for_channel' => true]);
            $state = ['slots' => ['qty' => 7]];
            $first = $executor->execute($node, $state, $input);
            $state = $manager->mergePatch($state, $first->statePatch);
            $calls = $tool->calls;
            $second = $executor->execute($node, $state, $input);
            $this->assertSame($calls + ($mode === 'none' ? 1 : 0), $tool->calls);
            $this->assertSame($mode !== 'none', $second->output['idempotent_hit']);
            $this->assertSame(['id' => 1], $second->statePatch['last_tool_first']);
            if ($mode !== 'none') {
                $this->assertArrayNotHasKey(WorkflowRunStateManager::PATCH_APPEND_ATTACHMENTS, $second->statePatch);
                $state[WorkflowRunStateManager::KEY_BRIEF_VERSION] = 2;
                $third = $executor->execute($node, $state, $input);
                $this->assertSame($mode === 'per_run', $third->output['idempotent_hit']);
            }
        }
    }

    /** INPUT: ID do Tool trả và lastRun thay đổi/không đổi. OUTPUT: Ưu tiên ID tường minh, bỏ ID cũ. */
    public function test_ai_execution_id_prefers_tool_result_and_ignores_stale_gateway_run(): void
    {
        $tool = new WorkflowPhase1SchemaTool();
        app(AgentToolRegistryContract::class)->register($tool);
        // Mock có method thật lastRun để nhánh method_exists được kiểm chứng.
        /**
         * CHỨC NĂNG FILE: Gateway giả chỉ cung cấp lastRun cho kiểm thử liên kết AI.
         * CÁC HÀM/METHOD TRONG FILE: lastRun(): lần lượt đọc ID giả đã cấu hình.
         * INPUT/OUTPUT CỦA CLASS (tổng thể): danh sách ID → lượt AI giả hoặc null.
         */
        $gateway = new class {
            public array $ids = [];
            /** INPUT: Không có. OUTPUT: Lượt AI giả kế tiếp, không gọi dịch vụ ngoài. */
            public function lastRun(): ?object { $id = array_shift($this->ids); return $id === null ? null : (object) ['id' => $id]; }
        };
        $this->app->instance(CoreAiGatewayContract::class, $gateway);
        foreach ([[[], ['old', 'new'], 'new'], [[], ['old', 'old'], null], [['ai_execution_id' => 'execution'], ['old', 'new'], 'execution'], [['ai_run_id' => 'run', 'ai_execution_id' => 'execution'], ['old', 'new'], 'run']] as [$ids, $runs, $expected]) {
            $gateway->ids = $runs;
            $tool->result = ['ok' => true] + $ids;
            $result = app(AiToolActionNodeExecutor::class)->execute($this->toolNode(), [], new WorkflowDispatchInputDto('manual', 'test'));
            $this->assertSame($expected, $result->aiExecutionId);
        }
    }

    /** INPUT: Quyền cần cấp. OUTPUT: User giả; SIDE EFFECT: ghi SQLite trong transaction test. */
    private function owner(array $permissions): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user = User::query()->create(['name' => 'Chủ kiểm thử', 'email' => uniqid('phase1-') . '@example.test', 'password' => 'fixture-only']);
        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'admin']);
            $user->givePermissionTo($permission);
        }
        return $user;
    }

    /** INPUT: Cấu hình ghi đè. OUTPUT: Node AI Tool có tham số nội suy. */
    private function toolNode(array $data = []): array
    {
        return ['id' => 'tool', 'type' => 'ai_tool_action', 'data' => $data + ['tool_key' => 'test.ai', 'arguments' => ['qty' => '{{ slots.qty }}', 'enabled' => false]]];
    }

    /** INPUT: Loại node, mã Tool và tham số. OUTPUT: Đồ thị tối thiểu có trigger hợp lệ. */
    private function graph(string $type, string $toolKey, array $arguments): array
    {
        return ['nodes' => [['id' => 'start', 'type' => 'trigger'], ['id' => 'tool', 'type' => $type, 'data' => ['tool_key' => $toolKey, 'arguments' => $arguments]]], 'edges' => [['id' => 'edge', 'source' => 'start', 'sourceHandle' => 'out', 'target' => 'tool']]];
    }
}

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool giả dùng trait thật, ghi lại tham số mà không gọi AI/HTTP.
 * CÁC HÀM/METHOD TRONG FILE: __construct(), key(), module(), label(), description(),
 * requiredPermission(), workflowExecutionKind(), workflowCategoryLabel(): khai báo Tool;
 * workflowFieldsSchema(), schema(): schema; toSdkTool(), handle(): ghi nhận thực thi.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): request giả → JSON hoặc exception cấu hình sẵn.
 * =====================================================================
 */
class WorkflowPhase1SchemaTool implements StudioToolContract, HasToolMetadataContract, WorkflowCallableToolContract, SdkTool
{
    use ExposesWorkflowToolSchema;

    public int $calls = 0;
    public array $lastArguments = [];
    public ?AgentExecutionContextContract $context = null;
    public ?Throwable $error = null;
    public ?string $toolKey = null;
    public string $impact = HasToolMetadataContract::IMPACT_WRITE;
    public array $result = ['ok' => true, 'items' => [['id' => 1]], 'attachments' => [['type' => 'image', 'url' => 'https://example.test/image.png']]];

    /** INPUT: Loại Tool và quyền. OUTPUT: Fixture độc lập. */
    public function __construct(private string $kind = 'ai', private ?string $permission = null) {}
    /** INPUT: Không có. OUTPUT: Mã Tool giả. */
    public function key(): string { return $this->toolKey ?? 'test.' . $this->kind; }
    /** INPUT: Không có. OUTPUT: Module giả. */
    public function module(): string { return 'aiworkflow'; }
    /** INPUT: Không có. OUTPUT: Nhãn Tool giả. */
    public function label(): string { return 'Công cụ kiểm thử'; }
    /** INPUT: Không có. OUTPUT: Mô tả Tool giả. */
    public function description(): string { return 'Công cụ không gọi dịch vụ ngoài'; }
    /** INPUT: Không có. OUTPUT: Quyền đã cấu hình. */
    public function requiredPermission(): ?string { return $this->permission; }
    /** INPUT: Không có. OUTPUT: Loại Tool metadata giả. */
    public function toolType(): string { return HasToolMetadataContract::TYPE_ACTION; }
    /** INPUT: Không có. OUTPUT: Mức ảnh hưởng dữ liệu cho cơ chế Shadow/Sandbox. */
    public function impactLevel(): string { return $this->impact; }
    /** INPUT: Không có. OUTPUT: Loại PHP/AI đã cấu hình. */
    public function workflowExecutionKind(): string { return $this->kind; }
    /** INPUT: Không có. OUTPUT: Nhãn nhóm kiểm thử. */
    public function workflowCategoryLabel(): string { return 'Kiểm thử'; }
    /** INPUT: Không có. OUTPUT: Các kiểu field và hai tham số bắt buộc. */
    public function workflowFieldsSchema(): array
    {
        return [
            ['key' => 'title', 'type' => 'text'], ['key' => 'qty', 'type' => 'integer', 'required' => true],
            ['key' => 'price', 'type' => 'number'], ['key' => 'enabled', 'type' => 'boolean', 'required' => true],
            ['key' => 'mode', 'type' => 'select', 'options' => [['value' => 'one'], ['value' => 'two']]],
            ['key' => 'tags', 'type' => 'tags'], ['key' => 'payload', 'type' => 'json'],
        ];
    }
    /** INPUT: Bộ dựng SDK. OUTPUT: Schema sinh từ trait thật. */
    public function schema(JsonSchema $schema): array { return $this->buildSdkSchemaFromWorkflowFields($schema); }
    /** INPUT: Ngữ cảnh. OUTPUT: Chính fixture SDK; SIDE EFFECT: lưu ngữ cảnh để assertion. */
    public function toSdkTool(AgentExecutionContextContract $context): SdkTool { $this->context = $context; return $this; }
    /** INPUT: Request giả. OUTPUT: JSON; SIDE EFFECT: tăng bộ đếm; EXCEPTION: lỗi giả nếu cấu hình. */
    public function handle(SdkToolRequest $request): string
    {
        $this->calls++;
        $this->lastArguments = ['qty' => $request['qty'] ?? null, 'enabled' => $request['enabled'] ?? null];
        if ($this->error !== null) {
            throw $this->error;
        }
        return (string) json_encode($this->result);
    }
}
