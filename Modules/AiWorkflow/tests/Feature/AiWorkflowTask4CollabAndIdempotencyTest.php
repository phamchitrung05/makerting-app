<?php

namespace Modules\AiWorkflow\Tests\Feature;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Ai\Contracts\Tool as SdkTool;
use Laravel\Ai\Tools\Request as SdkToolRequest;
use Mockery;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\DTOs\AgentRunResultDto;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Registries\WorkflowChannelResponderRegistry;
use Modules\AiWorkflow\Services\AiWorkflowService;
use Modules\AiWorkflow\Services\Engine\WorkflowRunStateManager;
use Modules\AiWorkflow\Services\Nodes\ToolActionNodeExecutor;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\Contracts\WorkflowChannelResponderContract;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Modules\CoreAi\DTOs\AiStructuredResponse;
use Modules\Identity\Models\User;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử toàn diện Task 4 —
 * 1. Phối hợp đa Agent (Agent Thiết kế hậu trường -> bàn giao ảnh sang Agent kênh Hoa).
 * 2. Bắt khách đổi thông số giữa chừng (`watched_slots` -> tăng `brief_version`,
 *    hủy kết quả cũ `invalidate_state_keys`, rẽ cổng `slot_changed`).
 * 3. Khóa ngữ cảnh chữ "Ok" (`confirmation_context` + 0-token fast-path).
 * 4. Chống chạy trùng `ToolAction` (`idempotency_mode: per_brief_version` & `queue_attachments_for_channel`).
 * =====================================================================
 */
class AiWorkflowTask4CollabAndIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(): User
    {
        return User::query()->create([
            'name'     => 'Task4 Owner',
            'email'    => 'task4-' . uniqid() . '@example.test',
            'password' => Hash::make('secret123'),
        ]);
    }

    private function seedAgents(): array
    {
        $hoa = AiAgent::query()->create([
            'code'          => 'omni_inbox.hoa_consultant',
            'name'          => 'Agent Hoa Tư Vấn',
            'module_scope'  => 'omni_inbox',
            'system_prompt' => 'Em là Hoa tư vấn bán hàng.',
            'is_active'     => true,
        ]);

        $designer = AiAgent::query()->create([
            'code'          => 'visual_style.designer_specialist',
            'name'          => 'Agent Thiết Kế Hậu Trường',
            'module_scope'  => 'visual_style',
            'system_prompt' => 'Bạn là chuyên gia thiết kế mockup.',
            'is_active'     => true,
        ]);

        return [$hoa, $designer];
    }

    public function test_background_designer_hands_off_generated_attachments_to_channel_agent_and_clears_tray(): void
    {
        $owner = $this->makeUser();
        [$hoa, $designer] = $this->seedAgents();

        $sentLog = [];
        app(WorkflowChannelResponderRegistry::class)->register(new class($sentLog) implements WorkflowChannelResponderContract
        {
            public function __construct(private array &$sentLog) {}

            public function channelType(): string { return 'inbox_conversation'; }

            public function sendReply(int $correlationId, string $text, array $attachments = [], array $meta = []): array
            {
                $this->sentLog[] = compact('correlationId', 'text', 'attachments');

                return ['ok' => true, 'status' => 'auto_sent'];
            }

            public function saveDraftForApproval(int $correlationId, string $text, array $attachments = [], array $meta = []): array
            {
                return ['ok' => true, 'status' => 'draft_saved'];
            }

            public function escalate(int $correlationId, string $reason, array $meta = []): void {}

            public function isPausedForHuman(int $correlationId): bool { return false; }
        });

        // Mock AgentStudioRunner:
        // - Lượt 1 (Agent Thiết kế hậu trường): trả toolTrace có ảnh mockup #888.
        // - Lượt 2 (Agent Hoa tiếp khách): chỉ viết lời nhắn thân thiện, KHÔNG gọi tool tạo ảnh.
        $runnerMock = Mockery::mock(AgentStudioRunner::class);
        $runnerMock->shouldReceive('resolveAgent')->with('visual_style.designer_specialist')->andReturn($designer);
        $runnerMock->shouldReceive('resolveAgent')->with('omni_inbox.hoa_consultant')->andReturn($hoa);
        $runnerMock->shouldReceive('executePrepared')
            ->twice()
            ->andReturnUsing(function ($execution, AgentRunInputDto $runInput) use ($hoa, $designer): AgentRunResultDto {
                if ($runInput->agentCodeOrId === 'visual_style.designer_specialist') {
                    return new AgentRunResultDto(
                        executionId: (string) $execution->id,
                        agentId: (int) $designer->id,
                        agentCode: $designer->code,
                        conversationId: null,
                        text: 'Đã hoàn thành mockup tem trà xanh 5cm.',
                        toolTraces: [[
                            'tool_key'    => 'media.generate_image',
                            'status'      => 'ok',
                            'result_data' => [
                                'ok'             => true,
                                'media_asset_id' => 888,
                                'url'            => 'https://cdn.malibu.test/mockup-v1.png',
                                'mime_type'      => 'image/png',
                                'name'           => 'mockup-v1.png',
                            ],
                        ]],
                    );
                }

                return new AgentRunResultDto(
                    executionId: (string) $execution->id,
                    agentId: (int) $hoa->id,
                    agentCode: $hoa->code,
                    conversationId: null,
                    text: 'Dạ chị ơi, em Hoa gửi mình xem thử mẫu tem trà xanh bên em vừa thiết kế nha!',
                    toolTraces: [],
                );
            });
        $this->app->instance(AgentStudioRunner::class, $runnerMock);

        /** @var AiWorkflowService $service */
        $service = app(AiWorkflowService::class);
        $wf = $service->create([
            'code'         => 'wf_task4_designer_handoff',
            'name'         => 'Hoa phối hợp Thiết kế gửi ảnh',
            'module_scope' => 'omni_inbox',
            'trigger_type' => 'inbox_message',
            'graph_json'   => [
                'nodes' => [
                    ['id' => 't1', 'type' => 'trigger', 'data' => ['trigger_type' => 'inbox_message']],
                    [
                        'id'   => 'n_design',
                        'type' => 'agent_step',
                        'data' => [
                            'agent_source'       => 'fixed',
                            'agent_code'         => 'visual_style.designer_specialist',
                            'collaboration_mode' => 'background_return',
                            'output_key'         => 'design_result',
                            'prompt_template'    => 'Vẽ mockup theo yêu cầu: {{ message }}',
                        ],
                    ],
                    [
                        'id'   => 'n_hoa_send',
                        'type' => 'agent_step',
                        'data' => [
                            'agent_source'                => 'channel',
                            'fallback_agent_code'         => 'omni_inbox.hoa_consultant',
                            'collaboration_mode'          => 'reply_customer',
                            'consume_pending_attachments' => true,
                            'wait_for_reply'              => true,
                            'confirmation_context'        => 'Xác nhận duyệt file mẫu thiết kế',
                            'prompt_template'             => 'Gửi mẫu thiết kế tới khách: {{ state.design_result.text }}',
                        ],
                    ],
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 't1', 'sourceHandle' => 'out', 'target' => 'n_design'],
                    ['id' => 'e2', 'source' => 'n_design', 'sourceHandle' => 'next', 'target' => 'n_hoa_send'],
                ],
            ],
        ], $owner->id);
        $service->publish($wf, $owner->id);

        /** @var WorkflowDispatcherContract $dispatcher */
        $dispatcher = app(WorkflowDispatcherContract::class);
        $res = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: 'inbox_message',
            correlationType: 'inbox_conversation',
            correlationId: 701,
            workflowId: $wf->id,
            messageText: 'Thiết kế giúp chị tem trà xanh 5cm nhé',
            payload: [
                'channel_agent_code' => 'omni_inbox.hoa_consultant',
                'ai_persona_name'    => 'Hoa',
            ],
        ));

        $this->assertSame(WorkflowRunStatus::WaitingInput->value, $res['status']);
        $this->assertSame('n_hoa_send', $res['current_node_id']);

        // CHỈ CÓ ĐÚNG 1 tin nhắn được gửi ra Zalo (từ Agent Hoa), và KÈM THEO đúng ảnh #888 của Agent Thiết kế!
        $this->assertCount(1, $sentLog);
        $this->assertStringContainsString('em Hoa gửi mình xem thử mẫu', $sentLog[0]['text']);
        $this->assertCount(1, $sentLog[0]['attachments']);
        $this->assertSame(888, $sentLog[0]['attachments'][0]['media_asset_id']);

        // Khay bàn giao `_pending_specialist_attachments` phải được dọn rỗng sau khi Hoa gửi xong
        $run = AiWorkflowRun::query()->findOrFail((int) $res['run_id']);
        $this->assertSame([], $run->state_json[WorkflowRunStateManager::KEY_PENDING_ATTACHMENTS]);
        $this->assertCount(1, $run->state_json['design_result']['attachments']);
    }

    public function test_agent_step_detects_slot_change_invalidates_stale_state_and_tool_action_enforces_idempotency(): void
    {
        $owner = $this->makeUser();
        [$hoa] = $this->seedAgents();

        // Đăng ký 1 PHP Tool đếm số lần thực thi để kiểm chứng Idempotency `per_brief_version`
        $toolCounter = (object) ['calls' => 0, 'lastQty' => null];
        app(AgentToolRegistryContract::class)->register(new class($toolCounter) implements StudioToolContract
        {
            public function __construct(private object $counter) {}

            public function key(): string { return 'test.create_draft_order'; }

            public function label(): string { return 'Tạo đơn nháp Test'; }

            public function description(): string { return 'Tool kiểm thử idempotency'; }

            public function module(): string { return 'aiworkflow'; }

            public function requiredPermission(): ?string { return null; }

            public function toSdkTool(AgentExecutionContextContract $context): SdkTool
            {
                $counter = $this->counter;

                return new class($counter) implements SdkTool
                {
                    public function __construct(private object $counter) {}

                    public function description(): string { return 'Tool test'; }

                    public function handle(SdkToolRequest $request): string
                    {
                        $this->counter->calls++;
                        $qty = (int) ($request['qty'] ?? 0);
                        $this->counter->lastQty = $qty;

                        return (string) json_encode([
                            'ok'       => true,
                            'order_no' => 'ORD-' . $this->counter->calls,
                            'qty'      => $qty,
                            'total'    => $qty * 700,
                        ]);
                    }

                    public function schema(JsonSchema $schema): array { return []; }
                };
            }
        });

        // Mock AgentStudioRunner cho bước báo giá `n_quote_reply`
        $runnerMock = Mockery::mock(AgentStudioRunner::class);
        $runnerMock->shouldReceive('resolveAgent')->with('omni_inbox.hoa_consultant')->andReturn($hoa);
        $runnerMock->shouldReceive('executePrepared')->andReturnUsing(function ($execution, AgentRunInputDto $runInput) use ($hoa): AgentRunResultDto {
            return new AgentRunResultDto(
                executionId: (string) $execution->id,
                agentId: (int) $hoa->id,
                agentCode: $hoa->code,
                conversationId: null,
                text: 'Báo giá mới nhất: ' . $runInput->prompt,
            );
        });
        $this->app->instance(AgentStudioRunner::class, $runnerMock);

        // Mock CoreAiGatewayContract: khi khách nhắn "Đổi giúp anh lên 1000 cái, size 7cm" -> trả has_slot_change = true
        $gatewayMock = Mockery::mock(CoreAiGatewayContract::class);
        $gatewayMock->shouldReceive('executeStructured')
            ->once()
            ->withArgs(fn (AiStructuredRequest $req): bool => $req->operation === 'workflow.agent_step_resume')
            ->andReturn(new AiStructuredResponse(
                text: '{}',
                data: [
                    'has_slot_change' => true,
                    'updated_slots'   => ['qty' => 1000, 'size' => '7cm'],
                    'revision_note'   => 'Khách tăng lên 1000 cái và đổi size 7cm',
                    'branch'          => 'confirm',
                    'confidence'      => 0.96,
                    'reason'          => 'Khách đổi số lượng và kích thước.',
                ],
            ));
        $this->app->instance(CoreAiGatewayContract::class, $gatewayMock);

        /** @var AiWorkflowService $service */
        $service = app(AiWorkflowService::class);
        $wf = $service->create([
            'code'         => 'wf_task4_slot_change_and_idempotency',
            'name'         => 'Báo giá -> Đổi ý -> Tạo đơn Idempotent',
            'module_scope' => 'omni_inbox',
            'trigger_type' => 'inbox_message',
            'graph_json'   => [
                'nodes' => [
                    ['id' => 't1', 'type' => 'trigger', 'data' => ['trigger_type' => 'inbox_message']],
                    [
                        'id'   => 'n_calc_quote',
                        'type' => 'tool_action',
                        'data' => [
                            'tool_key'         => 'test.create_draft_order',
                            'output_key'       => 'quote_result',
                            'idempotency_mode' => ToolActionNodeExecutor::IDEMPOTENCY_PER_BRIEF_VERSION,
                            'arguments'        => ['qty' => '{{ slots.qty }}'],
                        ],
                    ],
                    [
                        'id'   => 'n_quote_reply',
                        'type' => 'agent_step',
                        'data' => [
                            'agent_source'          => 'channel',
                            'fallback_agent_code'   => 'omni_inbox.hoa_consultant',
                            'wait_for_reply'        => true,
                            'confirmation_context'  => 'Xác nhận báo giá in tem',
                            'watched_slots'         => ['qty', 'size'],
                            'invalidate_state_keys' => ['quote_result', 'stale_preview'],
                            'prompt_template'       => 'SL {{ slots.qty }} tổng {{ state.quote_result.total }}đ',
                            'response_routes'       => [
                                ['key' => 'confirm', 'label' => 'Chốt đơn', 'keywords' => ['ok', 'chốt']],
                            ],
                        ],
                    ],
                    [
                        'id'   => 'n_create_order',
                        'type' => 'tool_action',
                        'data' => [
                            'tool_key'         => 'test.create_draft_order',
                            'output_key'       => 'order_result',
                            'idempotency_mode' => ToolActionNodeExecutor::IDEMPOTENCY_PER_BRIEF_VERSION,
                            'arguments'        => ['qty' => '{{ slots.qty }}'],
                        ],
                    ],
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 't1', 'sourceHandle' => 'out', 'target' => 'n_calc_quote'],
                    ['id' => 'e2', 'source' => 'n_calc_quote', 'sourceHandle' => 'success', 'target' => 'n_quote_reply'],
                    // Vòng lặp khi khách đổi thông số -> quay lại n_calc_quote tính lại giá!
                    ['id' => 'e3', 'source' => 'n_quote_reply', 'sourceHandle' => 'slot_changed', 'target' => 'n_calc_quote'],
                    ['id' => 'e4', 'source' => 'n_quote_reply', 'sourceHandle' => 'confirm', 'target' => 'n_create_order'],
                ],
            ],
        ], $owner->id);
        $service->publish($wf, $owner->id);

        /** @var WorkflowDispatcherContract $dispatcher */
        $dispatcher = app(WorkflowDispatcherContract::class);

        // Lượt 1: Khởi tạo với qty = 500, size = 5cm -> tính giá v1 (350.000đ) và neo chờ xác nhận
        $turn1 = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: 'inbox_message',
            correlationType: 'inbox_conversation',
            correlationId: 702,
            workflowId: $wf->id,
            messageText: 'Báo giá 500 tem 5cm',
            payload: [
                'channel_agent_code' => 'omni_inbox.hoa_consultant',
                'initial_slots'      => ['qty' => 500, 'size' => '5cm'],
            ],
        ));

        $this->assertSame(WorkflowRunStatus::WaitingInput->value, $turn1['status']);
        $this->assertSame(1, $toolCounter->calls);
        $this->assertSame(350000, $turn1['state']['quote_result']['total']);
        $this->assertSame(1, $turn1['state']['brief_version']);

        // Gắn thêm 1 biến stale_preview để xác minh invalidate_state_keys xóa sạch khi đổi ý
        $run = AiWorkflowRun::query()->findOrFail((int) $turn1['run_id']);
        $st = $run->state_json;
        $st['stale_preview'] = 'old-preview-v1';
        $run->update(['state_json' => $st]);

        // Lượt 2: Khách đổi ý "Đổi giúp anh lên 1000 cái, size 7cm" -> brief_version = 2, xóa stale_preview, vòng lại n_calc_quote tính giá mới 700.000đ!
        $turn2 = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: 'inbox_message',
            correlationType: 'inbox_conversation',
            correlationId: 702,
            workflowId: $wf->id,
            messageText: 'Đổi giúp anh lên 1000 cái, size 7cm nhé',
            payload: ['channel_agent_code' => 'omni_inbox.hoa_consultant'],
        ));

        $this->assertSame(WorkflowRunStatus::WaitingInput->value, $turn2['status']);
        $this->assertSame('n_quote_reply', $turn2['current_node_id']);
        $this->assertSame(2, $turn2['state']['brief_version']);
        $this->assertSame(1000, $turn2['state']['slots']['qty']);
        $this->assertSame('7cm', $turn2['state']['slots']['size']);
        $this->assertArrayNotHasKey('stale_preview', $turn2['state']);
        $this->assertSame(700000, $turn2['state']['quote_result']['total']);
        $this->assertSame(2, $toolCounter->calls);

        // Lượt 3: Khách nhắn cụt lủn "Ok chốt" -> 0-token keyword fast-path khớp `confirm`, chạy n_create_order (call #3) và Completed!
        $turn3 = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: 'inbox_message',
            correlationType: 'inbox_conversation',
            correlationId: 702,
            workflowId: $wf->id,
            messageText: 'Ok chốt',
            payload: ['channel_agent_code' => 'omni_inbox.hoa_consultant'],
        ));

        $this->assertSame(WorkflowRunStatus::Completed->value, $turn3['status']);
        $this->assertSame(3, $toolCounter->calls);
        $this->assertSame(700000, $turn3['state']['order_result']['total']);

        // Kiểm chứng trực tiếp Idempotency hit: gọi lại ToolActionNodeExecutor ở đúng brief_version = 2 -> KHÔNG tăng $toolCounter->calls!
        /** @var ToolActionNodeExecutor $toolExecutor */
        $toolExecutor = app(ToolActionNodeExecutor::class);
        $repeatResult = $toolExecutor->execute(
            node: [
                'id'   => 'n_create_order',
                'type' => 'tool_action',
                'data' => [
                    'tool_key'         => 'test.create_draft_order',
                    'output_key'       => 'order_result',
                    'idempotency_mode' => ToolActionNodeExecutor::IDEMPOTENCY_PER_BRIEF_VERSION,
                    'arguments'        => ['qty' => '{{ slots.qty }}'],
                ],
            ],
            state: $turn3['state'],
            input: new WorkflowDispatchInputDto('manual', 'inbox_conversation', 702),
        );

        $this->assertTrue((bool) ($repeatResult->output['idempotent_hit'] ?? false));
        $this->assertSame(3, $toolCounter->calls, 'Idempotency phải chặn thực thi trùng ở cùng brief_version!');
    }
}
