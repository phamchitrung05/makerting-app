<?php

namespace Modules\AiWorkflow\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Modules\AiWorkflow\Enums\WorkflowNodeType;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Services\AiWorkflowService;
use Modules\AiWorkflow\Services\Engine\WorkflowStateInterpolator;
use Modules\AiWorkflow\Services\Expression\SafeExpressionBag;
use Modules\AiWorkflow\Services\Expression\SafeExpressionEvaluator;
use Modules\AiWorkflow\Services\Graph\WorkflowGraphNavigator;
use Modules\AiWorkflow\Services\Graph\WorkflowGraphValidator;
use Modules\AiWorkflow\Services\Nodes\AiRouterNodeExecutor;
use Modules\AiWorkflow\Services\Nodes\ConditionNodeExecutor;
use Modules\AiWorkflow\Services\Nodes\FollowupWaitNodeExecutor;
use Modules\AiWorkflow\Services\Nodes\HandoffEscalateNodeExecutor;
use Modules\AiWorkflow\Services\Schedule\WorkflowScheduleReader;
use Modules\Core\Contracts\WorkflowNodeRegistryContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Core\DTOs\WorkflowStepResultDto;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\Identity\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử hồi quy biểu thức, đồ thị, node và đầu vào HTTP của AiWorkflow.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - setUp(), login(), input(), graph(), workflow(): chuẩn bị fixture giả lập.
 * - dangerousExpressions(), test_expression_parser_and_ast_reject_unsafe_syntax(): chặn cú pháp nguy hiểm.
 * - test_expression_literals_bags_and_missing_values_are_safe(), test_bag_supports_array_count_and_iteration(): dữ liệu an toàn.
 * - test_condition_cases_fall_through_and_validate_keys(), test_router_custom_fallback_is_publishable(): nhánh động.
 * - test_handoff_modes_and_timeout_handles(), test_schedule_detection_and_trimmed_node_types(): pause/lịch.
 * - test_schedule_reader_accepts_registered_plugin_trigger(), test_workflow_schedule_metadata_cannot_bypass_wait_guard(): lịch plugin/model.
 * - test_navigator_does_not_restart_a_deleted_current_node(): tiếp tục đúng node.
 * - test_followup_llm_failure_uses_template_or_default_and_keeps_waiting(), test_followup_delivery_modes_are_validated(): fallback LLM.
 * - test_api_rejects_invalid_input_without_server_errors(), test_publish_validates_note_and_graph_once(): HTTP.
 * - test_update_preserves_required_columns_and_duplicate_limits_unicode_name(), test_delete_guard_and_soft_delete(): lưu dữ liệu.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): fixture SQLite :memory: và AI giả → assertion; không gọi dịch vụ ngoài.
 * =====================================================================
 */
class AiWorkflowAuditValidatorAndExpressionTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/admin/ai-workflow/workflows';

    /** INPUT: Không có. OUTPUT: Môi trường test; SIDE EFFECT: chặn mọi HTTP ngoài chưa giả lập. */
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    /** INPUT: Không có. OUTPUT: Các biểu thức bị cấm, gồm đủ năm trường hợp của test cũ. */
    public static function dangerousExpressions(): array
    {
        return array_map(static fn (string $expression): array => [$expression], [
            'state.user->delete()', 'App\\Models\\User::all()', 'new stdClass()', 'constant("APP_KEY")', '`ls`',
            'constant/**/("PHP_VERSION")', 'enum/**/("SomeEnum::Case")', "enum\x0b(\"SomeEnum::Case\")",
            'enum("SomeEnum::Case")', 'min(1, 2)', 'max(1, 2)', '0..1000000',
            'message matches "/(a+)+$/"', 'state.user.delete()', 'state.map.toArray()',
            'false and state.map.count() > 0', 'count([0..1000000])', 'true ? 1 : (message matches "/a/")',
        ]);
    }

    /** INPUT: Biểu thức nguy hiểm. OUTPUT: Cả validate và evaluate đều từ chối trước khi thực thi. */
    #[DataProvider('dangerousExpressions')]
    public function test_expression_parser_and_ast_reject_unsafe_syntax(string $expression): void
    {
        $evaluator = app(SafeExpressionEvaluator::class);
        $this->assertNotNull($evaluator->validate($expression));
        $this->expectException(InvalidArgumentException::class);
        $evaluator->evaluate($expression);
    }

    /** INPUT: Chuỗi literal, list/map/null/object giả. OUTPUT: Đọc an toàn và giữ đúng so sánh null. */
    public function test_expression_literals_bags_and_missing_values_are_safe(): void
    {
        $evaluator = app(SafeExpressionEvaluator::class);
        $vars = ['slots' => ['qty' => 12, 'status' => 'new order'], 'message' => 'A -> B', 'state' => [
            'map' => ['first' => 'TEM', 'second' => 12], 'items' => [1, 2], 'empty' => [], 'obj' => new \stdClass(),
        ]];
        foreach ([
            'slots.status == "new order"', 'str_contains(message, "->")', "slots['qty'] == slots.qty",
            'count(state.map) == 2', 'count(state.items) == 2', 'in_array(12, state.map)',
            'strtolower(state.map) == ""', 'strlen(state.map) == 0', 'not str_contains(state.map, "x")',
            'str_contains("text", state.map)', 'is_empty(state.empty)', 'state.empty == []', 'not is_empty(state.map)',
            'state.missing == null', 'state.obj == null', 'not in_array(1, null)', 'count(null) == 0',
            'strtolower(null) == ""', 'strlen([1, 2]) == 0', 'str_contains(null, null)',
        ] as $expression) {
            $this->assertNull($evaluator->validate($expression), $expression);
            $this->assertTrue($evaluator->evaluateBoolean($expression, $vars), $expression);
        }
        $this->assertNull($evaluator->evaluate('state.missing.price', $vars));
        $this->assertNull($evaluator->evaluate('state.empty.price', $vars));
        $guard = 'state.lookup_result_first != null and (state.lookup_result_first.price ?? 0) > 0';
        foreach ([[], ['lookup_result_first' => null], ['lookup_result_first' => ['price' => 0]]] as $state) {
            $this->assertFalse($evaluator->evaluateBoolean($guard, ['state' => $state]));
        }
        $this->assertTrue($evaluator->evaluateBoolean($guard, ['state' => ['lookup_result_first' => ['price' => 50]]]));
        $this->assertSame(0, $evaluator->evaluate('count(state)'));
        $this->assertTrue($evaluator->evaluateBoolean('is_empty(state)'));
    }

    /** INPUT: Túi dữ liệu thuần. OUTPUT: Thuộc tính, chỉ mục, count và iterator đồng nhất. */
    public function test_bag_supports_array_count_and_iteration(): void
    {
        $bag = new SafeExpressionBag();
        $bag->qty = 12;
        $bag['name'] = 'Tem';
        $this->assertSame(12, $bag['qty']);
        $this->assertTrue(isset($bag['name']));
        $this->assertNull($bag['missing']);
        $this->assertCount(2, $bag);
        $this->assertSame(['qty' => 12, 'name' => 'Tem'], $bag->toArray());
        $this->assertSame($bag->toArray(), iterator_to_array($bag));
        unset($bag['name']);
        $this->assertFalse(isset($bag->name));
        $this->assertCount(1, $bag);
    }

    /** INPUT: Cases không khớp/trùng/trống. OUTPUT: Nhánh false hoặc lỗi kiểm định chính xác. */
    public function test_condition_cases_fall_through_and_validate_keys(): void
    {
        $executor = app(ConditionNodeExecutor::class);
        $data = ['cases' => [['key' => 'large', 'expression' => 'slots.qty > 100']]];
        $this->assertSame([], $executor->validateData($data, true));
        $result = $executor->execute(['data' => $data], ['slots' => ['qty' => 1]], $this->input());
        $this->assertSame(WorkflowStepResultDto::STATUS_SUCCEEDED, $result->status);
        $this->assertSame('false', $result->nextHandle);
        $this->assertSame('large', $executor->execute(['data' => $data], ['slots' => ['qty' => 101]], $this->input())->nextHandle);
        $data['expression'] = 'true';
        $this->assertSame('true', $executor->execute(['data' => $data], [], $this->input())->nextHandle);
        $this->assertSame(WorkflowStepResultDto::STATUS_FAILED, $executor->execute(['data' => []], [], $this->input())->status);
        $data['cases'][] = ['key' => ' large ', 'expression' => 'false'];
        $data['cases'][] = ['key' => ' ', 'expression' => 'false'];
        foreach ([true, false] as $strict) {
            $codes = array_column($executor->validateData($data, $strict), 'code');
            $this->assertContains('duplicate_case_key', $codes);
            $this->assertContains('missing_case_key', $codes);
        }
    }

    /** INPUT: Router dùng fallback tùy chỉnh. OUTPUT: Publish hợp lệ và runtime dùng cùng cổng. */
    public function test_router_custom_fallback_is_publishable(): void
    {
        $data = ['branches' => [['key' => 'sale']], 'fallback_handle' => ' manual '];
        $graph = $this->graph(' ai_router ', $data);
        $graph['nodes'][] = ['id' => 'end', 'type' => 'handoff_escalate', 'data' => []];
        $graph['edges'][] = ['source' => 'step', 'target' => 'end', 'sourceHandle' => 'manual'];
        $this->assertSame([], app(WorkflowGraphValidator::class)->validateForPublish($graph));
        $result = app(AiRouterNodeExecutor::class)->execute(['data' => $data], [], $this->input());
        $this->assertSame('manual', $result->nextHandle);
    }

    /** INPUT: Approval/escalate và mode sai. OUTPUT: Cổng timeout hợp lệ, chỉ approval tạm dừng. */
    public function test_handoff_modes_and_timeout_handles(): void
    {
        $executor = app(HandoffEscalateNodeExecutor::class);
        $this->assertSame(['approved', 'rejected', 'timeout'], WorkflowNodeType::HandoffEscalate->defaultSourceHandles());
        $this->assertFalse($executor->pausesExecution());
        $this->assertFalse($executor->pausesExecution(['mode' => 'escalate']));
        $this->assertSame([], $executor->allowedSourceHandles(['mode' => 'escalate']));
        $this->assertTrue($executor->pausesExecution(['mode' => ' APPROVAL ']));
        $this->assertSame(['approved', 'rejected', 'timeout'], $executor->allowedSourceHandles(['mode' => 'approval']));
        $this->assertSame(WorkflowStepResultDto::STATUS_PAUSED, $executor->execute(['data' => ['mode' => ' APPROVAL ']], [], $this->input())->status);
        foreach ([true, false] as $strict) {
            $this->assertSame('invalid_handoff_mode', $executor->validateData(['mode' => 'bad'], $strict)[0]['code']);
        }
        $graph = $this->graph('handoff_escalate', ['mode' => 'approval']);
        $graph['nodes'][] = ['id' => 'end', 'type' => 'handoff_escalate', 'data' => ['mode' => 'escalate']];
        $graph['edges'][] = ['source' => 'step', 'target' => 'end', 'sourceHandle' => 'timeout'];
        $this->assertSame([], app(WorkflowGraphValidator::class)->validateForPublish($graph));
    }

    /** INPUT: Nguồn lịch ở node/schedule và loại node có khoảng trắng. OUTPUT: Không bỏ lọt pause hoặc vòng lặp tức thời. */
    public function test_schedule_detection_and_trimmed_node_types(): void
    {
        $validator = app(WorkflowGraphValidator::class);
        foreach ([['trigger_type' => 'schedule_cron'], ['schedule' => ['frequency' => 'daily', 'time' => '08:00']]] as $triggerData) {
            $graph = $this->graph(' handoff_escalate ', ['mode' => 'approval'], $triggerData);
            $this->assertContains('schedule_cannot_wait', array_column($validator->validateForPublish($graph), 'code'));
        }
        $graph = $this->graph(' handoff_escalate ', ['mode' => 'escalate'], ['schedule' => ['frequency' => 'daily', 'time' => '08:00']]);
        $this->assertSame([], $validator->validateForPublish($graph));
        $graph = $this->graph(' condition ', ['expression' => 'true']);
        $graph['edges'][] = ['source' => 'step', 'target' => 'step', 'sourceHandle' => 'true'];
        $this->assertContains('infinite_loop', array_column($validator->validateForPublish($graph), 'code'));
        $graph = $this->graph(' handoff_escalate ', ['mode' => 'approval']);
        $graph['edges'][] = ['source' => 'step', 'target' => 'step', 'sourceHandle' => 'approved'];
        $this->assertSame([], $validator->validateForPublish($graph));
    }

    /** INPUT: Registry nhận Trigger plugin. OUTPUT: Đọc đúng lịch dù type có khoảng trắng. */
    public function test_schedule_reader_accepts_registered_plugin_trigger(): void
    {
        $registry = Mockery::mock(WorkflowNodeRegistryContract::class);
        $registry->shouldReceive('isTriggerType')->once()->with('plugin.schedule')->andReturnTrue();
        $this->app->instance(WorkflowNodeRegistryContract::class, $registry);
        $config = app(WorkflowScheduleReader::class)->configFromGraph(['nodes' => [[
            'type' => ' plugin.schedule ', 'data' => ['schedule' => ['frequency' => 'daily', 'time' => '08:30']],
        ]]]);
        $this->assertNotNull($config);
        $this->assertSame(8, $config->hour);
        $this->assertSame(30, $config->minute);
    }

    /** INPUT: Model chạy theo lịch nhưng Trigger chưa ghi nguồn lịch. OUTPUT: Publish báo schedule_cannot_wait. */
    public function test_workflow_schedule_metadata_cannot_bypass_wait_guard(): void
    {
        $workflow = $this->workflow(['trigger_type' => 'schedule_cron', 'graph_json' => $this->graph('handoff_escalate', ['mode' => 'approval'])]);
        try {
            app(AiWorkflowService::class)->publish($workflow);
            $this->fail('Không được xuất bản workflow theo lịch có bước chờ.');
        } catch (ValidationException $e) {
            $this->assertContains('schedule_cannot_wait', array_column($e->errors()['validation_errors'], 'code'));
        }
    }

    /** INPUT: Node hiện tại bị xóa, còn tồn tại hoặc chưa bắt đầu. OUTPUT: Không khởi động lại phiên bị mất node. */
    public function test_navigator_does_not_restart_a_deleted_current_node(): void
    {
        $navigator = app(WorkflowGraphNavigator::class);
        [$nodes, $outgoing] = $navigator->indexGraph($this->graph(' handoff_escalate ', ['mode' => 'approval']));
        $this->assertSame('trigger', $nodes['start']['type']);
        $this->assertSame('handoff_escalate', $nodes['step']['type']);
        $resuming = false;
        $run = new AiWorkflowRun(['current_node_id' => 'deleted']);
        $this->assertNull($navigator->resolveEntryNodeId($run, $nodes, $outgoing, $this->input(), $resuming));
        $this->assertFalse($resuming);
        $run->current_node_id = 'step';
        $this->assertSame('step', $navigator->resolveEntryNodeId($run, $nodes, $outgoing, $this->input(), $resuming));
        $this->assertTrue($resuming);
        $run->current_node_id = 'start';
        $resuming = false;
        $this->assertSame('step', $navigator->resolveEntryNodeId($run, $nodes, $outgoing, $this->input(['force_edge_handle' => 'out']), $resuming));
        $this->assertFalse($resuming);
        foreach ([null, '  '] as $current) {
            $run->current_node_id = $current;
            $this->assertSame('start', $navigator->resolveEntryNodeId($run, $nodes, $outgoing, $this->input(), $resuming));
        }
    }

    /** INPUT: Gateway giả ném lỗi. OUTPUT: Mẫu/default dự phòng, vẫn neo chờ và giữ mode gửi. */
    public function test_followup_llm_failure_uses_template_or_default_and_keeps_waiting(): void
    {
        $gateway = Mockery::mock(CoreAiGatewayContract::class);
        $gateway->shouldReceive('executeStructured')->times(3)->andThrow(new RuntimeException('LLM unavailable'));
        $executor = new FollowupWaitNodeExecutor(app(WorkflowStateInterpolator::class), $gateway);
        foreach (['Nhắc {{ slots.qty }} tem, thiếu {{ missing_slots_text }}', ''] as $template) {
            $result = $executor->execute(['data' => [
                'use_llm' => true, 'message_template' => $template, 'delivery_mode' => 'draft_for_approval', 'max_reminders' => 2,
            ]], ['slots' => ['qty' => 12]], $this->input(['timeout_origin_node' => 'collect', 'timeout_missing_slots' => ['size']]));
            $this->assertSame(WorkflowStepResultDto::STATUS_PAUSED, $result->status);
            $this->assertSame('collect', $result->parkAtNodeId);
            $this->assertSame('draft', $result->deliveryMode);
            $this->assertSame(1, $result->reminderCount);
            $this->assertTrue($result->output['llm_fallback']);
            $this->assertNull($result->aiExecutionId);
            if ($template !== '') {
                $this->assertSame('Nhắc 12 tem, thiếu size', $result->replyText);
            } else {
                $this->assertStringContainsString('size', $result->replyText);
            }
        }
        $routed = $executor->execute(['data' => ['use_llm' => true, 'message_template' => 'Nhắc khách']], [], $this->input(), ['reminded_target' => 'next']);
        $this->assertSame('reminded', $routed->nextHandle);
        $this->assertTrue($routed->output['llm_fallback']);
    }

    /** INPUT: Các mode gửi hợp lệ và dữ liệu sai. OUTPUT: Validator hoạt động cả draft và publish. */
    public function test_followup_delivery_modes_are_validated(): void
    {
        $executor = app(FollowupWaitNodeExecutor::class);
        foreach ([true, false] as $strict) {
            $this->assertSame([], $executor->validateData([], $strict));
            foreach (['auto', 'auto_send', 'draft_for_approval'] as $mode) {
                $this->assertSame([], $executor->validateData(['delivery_mode' => $mode], $strict));
            }
            foreach (['bad', null, ['auto']] as $mode) {
                $this->assertSame('invalid_delivery_mode', $executor->validateData(['delivery_mode' => $mode], $strict)[0]['code']);
            }
        }
    }

    /** INPUT: Mảng thay cho chuỗi, null NOT NULL và version chữ. OUTPUT: 200/422/404, không có 500. */
    public function test_api_rejects_invalid_input_without_server_errors(): void
    {
        $this->login();
        $workflow = $this->workflow();
        $url = self::API . '/' . $workflow->id;
        $run = AiWorkflowRun::query()->create([
            'workflow_id' => $workflow->id, 'workflow_version' => 1, 'correlation_type' => 'manual',
            'status' => WorkflowRunStatus::WaitingInput->value, 'is_sandbox' => false,
        ]);
        $this->getJson(self::API . '?search[]=x')->assertOk();
        $this->getJson($url . '/runs?status[]=x')->assertOk();
        foreach (['cancel', 'escalate'] as $action) {
            foreach ([['bad'], str_repeat('x', 501)] as $reason) {
                $this->postJson($url . '/runs/' . $run->id . '/' . $action, ['reason' => $reason])->assertUnprocessable()->assertJsonValidationErrors('reason');
            }
        }
        $this->assertSame(WorkflowRunStatus::WaitingInput->value, $run->fresh()->status);
        $this->postJson($url . '/versions/abc/rollback')->assertNotFound();
        foreach (['trigger_type', 'module_scope'] as $field) {
            $this->putJson($url, [$field => null])->assertUnprocessable()->assertJsonValidationErrors($field);
        }
    }

    /** INPUT: Ghi chú quá dài/mảng và graph hợp lệ. OUTPUT: 422 khi sai; validator chỉ gọi một lần khi xuất bản. */
    public function test_publish_validates_note_and_graph_once(): void
    {
        $this->login();
        $validator = Mockery::mock(WorkflowGraphValidator::class);
        $validator->shouldReceive('validateForPublish')->once()->andReturn([]);
        $this->app->instance(WorkflowGraphValidator::class, $validator);
        $this->app->forgetInstance(AiWorkflowService::class);
        $workflow = $this->workflow();
        $url = self::API . '/' . $workflow->id . '/publish';
        foreach ([['bad'], str_repeat('x', 256)] as $note) {
            $this->postJson($url, ['change_note' => $note])->assertUnprocessable()->assertJsonValidationErrors('change_note');
        }
        $this->postJson($url, ['change_note' => str_repeat('x', 255)])->assertOk();
    }

    /** INPUT: Giá trị null/rỗng trực tiếp ở service và tên Unicode 191 ký tự. OUTPUT: Giữ cột bắt buộc, bản sao đủ ngắn. */
    public function test_update_preserves_required_columns_and_duplicate_limits_unicode_name(): void
    {
        $service = app(AiWorkflowService::class);
        $workflow = $this->workflow(['name' => str_repeat('ế', 191)]);
        foreach ([null, '', '  '] as $value) {
            $workflow = $service->update($workflow, ['trigger_type' => $value, 'module_scope' => $value]);
            $this->assertSame('inbox_message', $workflow->trigger_type);
            $this->assertSame('general', $workflow->module_scope);
        }
        $this->login();
        $copy = $this->postJson(self::API . '/' . $workflow->id . '/duplicate')->assertCreated()->json('data');
        $this->assertSame(str_repeat('ế', 180) . ' (Bản sao)', $copy['name']);
        $this->assertLessThanOrEqual(191, mb_strlen($copy['name']));
    }

    /** INPUT: Workflow có phiên đang chạy rồi đã kết thúc. OUTPUT: Chặn xóa trước, xóa mềm sau. */
    public function test_delete_guard_and_soft_delete(): void
    {
        $this->login();
        $workflow = $this->workflow();
        $run = AiWorkflowRun::query()->create([
            'workflow_id' => $workflow->id, 'workflow_version' => 1, 'correlation_type' => 'manual',
            'status' => WorkflowRunStatus::WaitingInput->value, 'is_sandbox' => false,
        ]);
        $url = self::API . '/' . $workflow->id;
        $this->deleteJson($url)->assertUnprocessable()->assertJsonValidationErrors('workflow');
        $this->assertNotSoftDeleted($workflow);
        $run->update(['status' => WorkflowRunStatus::Completed->value]);
        $this->deleteJson($url)->assertNoContent();
        $this->assertSoftDeleted($workflow);
    }

    /** INPUT: Không có. OUTPUT: Phiên Sanctum của người dùng test đủ quyền; không tạo token thật. */
    private function login(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user = User::query()->create([
            'name' => 'Chủ kiểm thử audit', 'email' => 'workflow-audit@example.test', 'password' => 'fixture-only',
        ]);
        foreach (['workflow.view', 'workflow.create', 'workflow.update', 'workflow.publish', 'workflow.manage'] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'admin']);
            $user->givePermissionTo($permission);
        }
        Sanctum::actingAs($user, ['*']);
    }

    /** INPUT: Payload test. OUTPUT: DTO sự kiện không gọi dịch vụ bên ngoài. */
    private function input(array $payload = []): WorkflowDispatchInputDto
    {
        return new WorkflowDispatchInputDto(triggerType: 'manual', correlationType: 'manual', payload: $payload);
    }

    /** INPUT: Loại/cấu hình bước và Trigger. OUTPUT: Graph tối thiểu có đường nối hợp lệ. */
    private function graph(string $type, array $data = [], array $triggerData = []): array
    {
        return [
            'nodes' => [
                ['id' => 'start', 'type' => ' trigger ', 'data' => $triggerData],
                ['id' => 'step', 'type' => $type, 'data' => $data],
            ],
            'edges' => [['source' => 'start', 'target' => 'step', 'sourceHandle' => 'out']],
        ];
    }

    /** INPUT: Thuộc tính ghi đè. OUTPUT: Workflow test trong SQLite :memory:; SIDE EFFECT: tạo bản ghi. */
    private function workflow(array $attributes = []): AiWorkflow
    {
        return app(AiWorkflowService::class)->create(array_replace([
            'name' => 'Kiểm thử vá lỗi', 'graph_json' => $this->graph('handoff_escalate', ['mode' => 'escalate']),
        ], $attributes));
    }
}
