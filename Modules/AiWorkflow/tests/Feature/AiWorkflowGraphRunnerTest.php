<?php

namespace Modules\AiWorkflow\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Models\AiWorkflowRunStep;
use Modules\AiWorkflow\Registries\WorkflowChannelResponderRegistry;
use Modules\AiWorkflow\Services\AiWorkflowService;
use Modules\AiWorkflow\Services\Engine\WorkflowStateInterpolator;
use Modules\Core\Contracts\WorkflowChannelResponderContract;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Identity\Models\User;
use Modules\Product\Models\Product;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AiWorkflowGraphRunnerTest extends TestCase
{
    use RefreshDatabase;

    public function test_state_interpolator_preserves_native_types_and_formats_strings(): void
    {
        $interpolator = app(WorkflowStateInterpolator::class);
        $vars = [
            'slots'   => ['qty' => 500, 'tags' => ['tron', 'nhua']],
            'state'   => ['lookup_first' => ['price' => 350000]],
            'message' => 'In 500 tem tròn',
        ];

        $this->assertSame(500, $interpolator->interpolate('{{ slots.qty }}', $vars));
        $this->assertSame(['tron', 'nhua'], $interpolator->interpolate('{{ slots.tags }}', $vars));
        $this->assertSame('Đặt 500 tem giá 350000đ', $interpolator->interpolate('Đặt {{ slots.qty }} tem giá {{ state.lookup_first.price }}đ', $vars));
    }

    public function test_deterministic_chain_trigger_tool_condition_approval_pause_and_resume_with_zero_llm(): void
    {
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::firstOrCreate(['name' => 'product.view', 'guard_name' => 'admin']);
        $publisher = User::query()->create([
            'name'     => 'Workflow Publisher',
            'email'    => 'wf-publisher@example.test',
            'password' => Hash::make('secret123'),
        ]);
        $publisher->givePermissionTo('product.view');

        Product::query()->create([
            'name'   => 'Combo 500 tem tròn 6x6',
            'sku'    => 'CB-TEM-500-6X6',
            'price'  => 350000,
            'unit'   => 'combo',
            'status' => 'active',
        ]);
        Product::query()->create([
            'name'   => 'Decal dán tính theo tờ A3',
            'sku'    => 'DC-A3',
            'price'  => 0,
            'unit'   => 'tờ',
            'status' => 'active',
        ]);

        $sentLog = [];
        $draftLog = [];
        $escalateLog = [];

        app(WorkflowChannelResponderRegistry::class)->register(new class($sentLog, $draftLog, $escalateLog) implements WorkflowChannelResponderContract
        {
            public function __construct(
                private array &$sentLog,
                private array &$draftLog,
                private array &$escalateLog,
            ) {}

            public function channelType(): string
            {
                return 'inbox_conversation';
            }

            public function sendReply(int $correlationId, string $text, array $attachments = [], array $meta = []): array
            {
                $this->sentLog[] = compact('correlationId', 'text');

                return ['ok' => true];
            }

            public function saveDraftForApproval(int $correlationId, string $text, array $attachments = [], array $meta = []): array
            {
                $this->draftLog[] = compact('correlationId', 'text');

                return ['ok' => true];
            }

            public function escalate(int $correlationId, string $reason, array $meta = []): void
            {
                $this->escalateLog[] = compact('correlationId', 'reason');
            }

            public function isPausedForHuman(int $correlationId): bool
            {
                return false;
            }
        });

        /** @var AiWorkflowService $service */
        $service = app(AiWorkflowService::class);
        $workflow = $service->create([
            'code'         => 'wf_sticker_price_gate',
            'name'         => 'Luồng kiểm tra giá tem 0 token',
            'module_scope' => 'omni_inbox',
            'trigger_type' => 'inbox_message',
            'graph_json'   => [
                'nodes' => [
                    ['id' => 'n1_trigger', 'type' => 'trigger', 'data' => []],
                    [
                        'id'   => 'n2_lookup',
                        'type' => 'tool_action',
                        'data' => [
                            'tool_key'           => 'studio.query_data',
                            'output_key'         => 'lookup',
                            'extract_first_item' => true,
                            'arguments'          => [
                                'entity'  => 'product',
                                'keyword' => '{{ slots.sku }}',
                                'fields'  => ['id', 'sku', 'name', 'price'],
                            ],
                        ],
                    ],
                    [
                        'id'   => 'n3_price_check',
                        'type' => 'condition',
                        'data' => [
                            'expression' => 'state.lookup_first != null and state.lookup_first.price > 0',
                        ],
                    ],
                    [
                        'id'   => 'n4_approval_gate',
                        'type' => 'handoff_escalate',
                        'data' => [
                            'mode'             => 'approval',
                            'approval_message' => 'Đề xuất báo giá {{ state.lookup_first.price }}đ cho {{ state.lookup_first.sku }}',
                        ],
                    ],
                    [
                        'id'   => 'n5_escalate_zero',
                        'type' => 'handoff_escalate',
                        'data' => [
                            'mode'       => 'escalate',
                            'reason'     => 'Giá 0đ cho mã {{ slots.sku }} — chuyển nhân viên tính giá khổ A3',
                            'reply_text' => 'Dạ em báo bạn phụ trách tính giá tờ A3 cho mình ngay nhé.',
                        ],
                    ],
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 'n1_trigger', 'sourceHandle' => 'out', 'target' => 'n2_lookup'],
                    ['id' => 'e2', 'source' => 'n2_lookup', 'sourceHandle' => 'success', 'target' => 'n3_price_check'],
                    ['id' => 'e3', 'source' => 'n3_price_check', 'sourceHandle' => 'true', 'target' => 'n4_approval_gate'],
                    ['id' => 'e4', 'source' => 'n3_price_check', 'sourceHandle' => 'false', 'target' => 'n5_escalate_zero'],
                ],
            ],
        ], $publisher->id);
        $service->publish($workflow, $publisher->id);

        /** @var WorkflowDispatcherContract $dispatcher */
        $dispatcher = app(WorkflowDispatcherContract::class);

        // --- KỊCH BẢN A: Giá 350.000đ (> 0) -> Đi tới cổng chờ duyệt `n4_approval_gate` (4 bước). ---
        $resA1 = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: 'inbox_message',
            correlationType: 'inbox_conversation',
            correlationId: 31,
            workflowId: $workflow->id,
            messageText: 'Báo giá CB-TEM-500-6X6',
            payload: ['initial_slots' => ['sku' => 'CB-TEM-500-6X6']],
        ));

        $this->assertSame(WorkflowRunStatus::WaitingApproval->value, $resA1['status']);
        $this->assertSame('n4_approval_gate', $resA1['current_node_id']);
        $this->assertSame(4, $resA1['steps_executed']);
        $this->assertCount(1, $draftLog);
        $this->assertStringContainsString('350000', $draftLog[0]['text']);

        // Sửa bản nháp workflow trong lúc khách #31 đang neo chờ -> phiên chạy #31 vẫn ghim v1!
        $service->update($workflow, ['graph_json' => ['nodes' => [], 'edges' => []]]);

        // Chủ shop duyệt (`approved`) -> resume đúng tại `n4_approval_gate` (chỉ chạy thêm 1 bước thứ 5 rồi hoàn thành).
        $resA2 = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: 'manual',
            correlationType: 'inbox_conversation',
            correlationId: 31,
            workflowId: $workflow->id,
            payload: ['approval_decision' => 'approved'],
        ));

        $this->assertSame(WorkflowRunStatus::Completed->value, $resA2['status']);
        $this->assertSame($resA1['run_id'], $resA2['run_id']);
        $this->assertSame(1, $resA2['steps_executed']);
        $this->assertSame(5, AiWorkflowRunStep::query()->where('run_id', $resA1['run_id'])->count());

        // --- KỊCH BẢN B: Giá 0đ (`DC-A3`) -> Rẽ nhánh `false` sang `n5_escalate_zero` (4 bước, 0 LLM). ---
        $resB = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: 'inbox_message',
            correlationType: 'inbox_conversation',
            correlationId: 32,
            workflowId: $workflow->id,
            messageText: 'Báo giá DC-A3',
            payload: ['initial_slots' => ['sku' => 'DC-A3']],
        ));

        $this->assertSame(WorkflowRunStatus::Escalated->value, $resB['status']);
        $this->assertSame('n5_escalate_zero', $resB['current_node_id']);
        $this->assertSame(4, $resB['steps_executed']);
        $this->assertCount(1, $escalateLog);
        $this->assertStringContainsString('DC-A3', $escalateLog[0]['reason']);
        $this->assertCount(1, $sentLog);

        // Xác nhận toàn bộ bước chạy đều không sinh bất kỳ `ai_execution_id` (0 token LLM).
        $this->assertSame(0, AiWorkflowRunStep::query()->whereNotNull('ai_execution_id')->count());
    }

    public function test_max_steps_circuit_breaker_stops_runaway_graph_safely(): void
    {
        /** @var AiWorkflowService $service */
        $service = app(AiWorkflowService::class);

        // Chạy sandbox trực tiếp trên draft có vòng lặp 2 node condition và max_steps_per_tick = 4.
        $workflow = $service->create([
            'code'          => 'wf_loop_breaker',
            'name'          => 'Test cầu chì max steps',
            'settings_json' => ['max_steps_per_tick' => 4],
            'graph_json'    => [
                'nodes' => [
                    ['id' => 't1', 'type' => 'trigger', 'data' => []],
                    ['id' => 'c1', 'type' => 'condition', 'data' => ['expression' => '1 == 1']],
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 't1', 'sourceHandle' => 'out', 'target' => 'c1'],
                    ['id' => 'e2', 'source' => 'c1', 'sourceHandle' => 'true', 'target' => 'c1'],
                ],
            ],
        ]);

        /** @var WorkflowDispatcherContract $dispatcher */
        $dispatcher = app(WorkflowDispatcherContract::class);
        $res = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: 'manual',
            correlationType: 'sandbox',
            correlationId: 500,
            workflowId: $workflow->id,
            payload: ['use_draft_graph' => true],
            isSandbox: true,
        ));

        $this->assertSame(WorkflowRunStatus::Failed->value, $res['status']);
        $this->assertSame(4, $res['steps_executed']);
        $this->assertStringContainsString('4 bước', (string) $res['last_error']);
        $this->assertInstanceOf(AiWorkflowRun::class, AiWorkflowRun::query()->find($res['run_id']));
    }

    public function test_non_sandbox_failed_run_marks_task_center_entry_as_failed(): void
    {
        $service = app(AiWorkflowService::class);
        $workflow = $service->create([
            'code'          => 'wf_live_fail_taskcenter',
            'name'          => 'Test ghi TaskCenter failed',
            'settings_json' => ['max_steps_per_tick' => 3],
            'graph_json'    => [
                'nodes' => [
                    ['id' => 't1', 'type' => 'trigger', 'data' => []],
                    ['id' => 'c1', 'type' => 'condition', 'data' => ['expression' => '1 == 1']],
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 't1', 'sourceHandle' => 'out', 'target' => 'c1'],
                    ['id' => 'e2', 'source' => 'c1', 'sourceHandle' => 'true', 'target' => 'c1'],
                ],
            ],
        ]);

        \Modules\AiWorkflow\Models\AiWorkflowVersion::query()->create([
            'workflow_id'  => $workflow->id,
            'version'      => 1,
            'name'         => $workflow->name,
            'graph_json'   => $workflow->graph_json,
            'checksum'     => hash('sha256', (string) json_encode($workflow->graph_json)),
            'published_at' => now(),
        ]);
        $workflow->update([
            'status'            => 'published',
            'is_active'         => true,
            'published_version' => 1,
        ]);

        /** @var WorkflowDispatcherContract $dispatcher */
        $dispatcher = app(WorkflowDispatcherContract::class);
        $res = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: 'manual',
            correlationType: 'inbox_conversation',
            correlationId: 901,
            workflowId: $workflow->id,
            isSandbox: false,
        ));

        $this->assertSame(WorkflowRunStatus::Failed->value, $res['status']);

        $task = \Modules\TaskCenter\Models\SystemTaskRun::query()
            ->where('module', 'aiworkflow')
            ->where('task_type', 'workflow.run_failed')
            ->where('taskable_id', (string) $res['run_id'])
            ->first();

        $this->assertNotNull($task);
        $this->assertSame(\Modules\TaskCenter\Models\SystemTaskRun::STATUS_FAILED, $task->status);
        $this->assertSame('workflow_run_failed', $task->error_code);
        $this->assertStringContainsString('3 bước', (string) $task->error_message);
        $this->assertNotNull($task->completed_at);
    }
}
