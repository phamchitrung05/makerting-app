<?php

namespace Modules\AiWorkflow\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Mockery;
use Modules\AiAgentStudio\Agents\DynamicStudioAgent;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Models\AiWorkflowRunStep;
use Modules\AiWorkflow\Registries\WorkflowChannelResponderRegistry;
use Modules\AiWorkflow\Services\AiWorkflowService;
use Modules\Core\Contracts\WorkflowChannelResponderContract;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Core\Services\CredentialVault;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Modules\CoreAi\DTOs\AiStructuredResponse;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Models\AiProvider;
use Modules\Identity\Models\User;
use Modules\Product\Models\Product;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AiWorkflowAiNodesTest extends TestCase
{
    use RefreshDatabase;

    private function createPublisherAndCatalog(): array
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::firstOrCreate(['name' => 'product.view', 'guard_name' => 'admin']);

        $publisher = User::query()->create([
            'name'     => 'Workflow Owner',
            'email'    => 'wf-owner-w4@example.test',
            'password' => Hash::make('secret123'),
        ]);
        $publisher->givePermissionTo('product.view');

        $vault = app(CredentialVault::class);
        $provider = AiProvider::query()->create([
            'key'               => 'openai_w4_test',
            'name'              => 'OpenAI W4 Test',
            'driver'            => AiProvider::DRIVER_OPENAI,
            'base_url'          => 'https://api.openai.com/v1',
            'api_key_encrypted' => $vault->encrypt('sk-w4-test-key'),
            'is_active'         => true,
        ]);

        $model = AiModel::query()->create([
            'ai_provider_id'    => $provider->id,
            'remote_model_id'   => 'gpt-4o-mini',
            'label'             => 'GPT-4o Mini',
            'capabilities_json' => [
                AiModel::CAP_TEXT_GENERATION,
                AiModel::CAP_TOOL_CALLING,
                AiModel::CAP_STRUCTURED_OUTPUT,
            ],
            'pricing_json' => ['input_per_mtok' => 0.15, 'output_per_mtok' => 0.60],
            'is_enabled'   => true,
            'is_available' => true,
        ]);

        $agent = AiAgent::query()->create([
            'code'                       => 'omni_inbox.sales_consultant_hoa',
            'name'                       => 'Hoa - Nhân Viên Tư Vấn',
            'module_scope'               => 'omni_inbox',
            'system_prompt'              => 'Bạn là Hoa, nhân viên tư vấn in ấn Malibu Print.',
            'ai_provider_id'             => $provider->id,
            'ai_model_id'                => $model->id,
            'temperature'                => 0.3,
            'max_steps'                  => 4,
            'max_tokens'                 => 1024,
            'enabled_tools_json'         => ['studio.query_data', 'omni_inbox.escalate_to_staff'],
            'enabled_skills_json'        => ['omni_inbox.sales_consultation'],
            'allowed_query_entities_json' => ['product'],
            'is_active'                  => true,
        ]);

        Product::query()->create([
            'name'   => 'Combo 500 tem tròn / vuông 6x6cm',
            'sku'    => 'CB-TEM-500-6X6',
            'price'  => 350000,
            'unit'   => 'combo',
            'status' => 'active',
        ]);

        return [$publisher, $agent];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSalesGraph(): array
    {
        return [
            'nodes' => [
                ['id' => 'n1_trigger', 'type' => 'trigger', 'data' => []],
                [
                    'id'   => 'n2_router',
                    'type' => 'ai_router',
                    'data' => [
                        'branches' => [
                            ['key' => 'hoi_tem', 'label' => 'Hỏi tem nhãn', 'keywords' => ['tem', 'decal', 'sticker']],
                            ['key' => 'khieu_nai', 'label' => 'Khiếu nại', 'keywords' => ['lỗi', 'đền']],
                        ],
                    ],
                ],
                [
                    'id'   => 'n3_collect_brief',
                    'type' => 'collect_brief',
                    'data' => [
                        'max_questions_per_turn' => 2,
                        'timeout_seconds'        => 7200,
                        'slots'                  => [
                            ['key' => 'surface', 'label' => 'Bề mặt dán', 'type' => 'string', 'required' => true],
                            ['key' => 'size', 'label' => 'Kích thước', 'type' => 'string', 'required' => true],
                            ['key' => 'qty', 'label' => 'Số lượng', 'type' => 'integer', 'required' => true],
                        ],
                    ],
                ],
                [
                    'id'   => 'n4_lookup',
                    'type' => 'tool_action',
                    'data' => [
                        'tool_key'           => 'studio.query_data',
                        'output_key'         => 'lookup',
                        'extract_first_item' => true,
                        'arguments'          => [
                            'entity'  => 'product',
                            'keyword' => 'CB-TEM-{{ slots.qty }}-{{ slots.size }}',
                            'fields'  => ['id', 'sku', 'name', 'price'],
                        ],
                    ],
                ],
                [
                    'id'   => 'n5_price_check',
                    'type' => 'condition',
                    'data' => [
                        'expression' => 'state.lookup_first != null and state.lookup_first.price > 0',
                    ],
                ],
                [
                    'id'   => 'n6_quote_agent',
                    'type' => 'agent_step',
                    'data' => [
                        'agent_code'      => 'omni_inbox.sales_consultant_hoa',
                        'skill_codes'     => [],
                        'tool_keys'       => [],
                        'wait_for_reply'  => true,
                        'timeout_seconds' => 14400,
                        'prompt_template' => 'Tư vấn báo giá {{ state.lookup_first.name }} giá {{ state.lookup_first.price }}đ cho bề mặt {{ slots.surface }}.',
                        'response_routes' => [
                            ['key' => 'confirm', 'label' => 'Chốt đơn', 'keywords' => ['chốt', 'lên đơn']],
                            ['key' => 'ask_more', 'label' => 'Hỏi thêm', 'keywords' => ['ngâm nước', 'có bong'], 'stay_on_node' => true],
                        ],
                    ],
                ],
                [
                    'id'   => 'n7_escalate',
                    'type' => 'handoff_escalate',
                    'data' => [
                        'mode'       => 'escalate',
                        'reason'     => 'Chuyển nhân viên hỗ trợ',
                        'reply_text' => 'Dạ em chuyển nhân viên hỗ trợ mình ngay ạ.',
                    ],
                ],
            ],
            'edges' => [
                ['id' => 'e1', 'source' => 'n1_trigger', 'sourceHandle' => 'out', 'target' => 'n2_router'],
                ['id' => 'e2', 'source' => 'n2_router', 'sourceHandle' => 'hoi_tem', 'target' => 'n3_collect_brief'],
                ['id' => 'e3', 'source' => 'n2_router', 'sourceHandle' => 'khieu_nai', 'target' => 'n7_escalate'],
                ['id' => 'e4', 'source' => 'n2_router', 'sourceHandle' => 'fallback', 'target' => 'n7_escalate'],
                ['id' => 'e5', 'source' => 'n3_collect_brief', 'sourceHandle' => 'complete', 'target' => 'n4_lookup'],
                ['id' => 'e6', 'source' => 'n3_collect_brief', 'sourceHandle' => 'timeout', 'target' => 'n7_escalate'],
                ['id' => 'e7', 'source' => 'n3_collect_brief', 'sourceHandle' => 'escalate', 'target' => 'n7_escalate'],
                ['id' => 'e8', 'source' => 'n4_lookup', 'sourceHandle' => 'success', 'target' => 'n5_price_check'],
                ['id' => 'e9', 'source' => 'n5_price_check', 'sourceHandle' => 'true', 'target' => 'n6_quote_agent'],
                ['id' => 'e10', 'source' => 'n5_price_check', 'sourceHandle' => 'false', 'target' => 'n7_escalate'],
            ],
        ];
    }

    public function test_multi_turn_sales_flow_router_collect_brief_tool_condition_and_agent_step_with_pause_resume(): void
    {
        [$publisher, $agent] = $this->createPublisherAndCatalog();

        $sentReplies = [];
        app(WorkflowChannelResponderRegistry::class)->register(new class($sentReplies) implements WorkflowChannelResponderContract
        {
            public function __construct(private array &$sentReplies) {}

            public function channelType(): string
            {
                return 'inbox_conversation';
            }

            public function sendReply(int $correlationId, string $text, array $attachments = [], array $meta = []): array
            {
                $this->sentReplies[] = compact('correlationId', 'text');

                return ['ok' => true];
            }

            public function saveDraftForApproval(int $correlationId, string $text, array $attachments = [], array $meta = []): array
            {
                return ['ok' => true];
            }

            public function escalate(int $correlationId, string $reason, array $meta = []): void {}

            public function isPausedForHuman(int $correlationId): bool
            {
                return false;
            }
        });

        // Mock CoreAiGatewayContract cho 2 lượt gọi `collect_brief`.
        $gatewayMock = Mockery::mock(CoreAiGatewayContract::class);
        $callNo = 0;
        $gatewayMock->shouldReceive('executeStructured')
            ->twice()
            ->andReturnUsing(function (AiStructuredRequest $req) use (&$callNo): AiStructuredResponse {
                $callNo++;
                $this->assertSame('workflow.collect_brief', $req->operation);

                if ($callNo === 1) {
                    // Lượt 1: LLM cố điền "chưa rõ" vào surface -> PHP Gate phải chặn chuỗi rác này!
                    $data = [
                        'extracted_slots' => ['qty' => 500, 'surface' => 'chưa rõ', 'size' => null],
                        'intent'          => 'provide_info',
                        'reply_text'      => 'Dạ 500 tem bên em có nhận ạ. Anh/chị dán lên bề mặt gì và cỡ mấy cm ạ?',
                    ];
                } else {
                    // Lượt 2: Khách bổ sung đủ `ly đá` và `6X6` -> không cần reply_text ở bước gom.
                    $data = [
                        'extracted_slots' => ['surface' => 'ly đá', 'size' => '6X6'],
                        'intent'          => 'provide_info',
                        'reply_text'      => '',
                    ];
                }

                return new AiStructuredResponse(
                    text: json_encode($data, JSON_UNESCAPED_UNICODE),
                    data: $data,
                );
            });

        $this->app->instance(CoreAiGatewayContract::class, $gatewayMock);

        // Fake 2 câu trả lời của Agent Hoa cho lượt Báo giá (Turn 2) và lượt trả lời câu hỏi phụ (Turn 3a).
        DynamicStudioAgent::fake([
            'Dạ ly đá hay đọng nước nên em gợi ý decal nhựa sữa, combo 500 tem 6x6cm giá 350.000đ ạ. Anh/chị chốt đơn em lên phiếu nhé?',
            'Dạ decal nhựa sữa chống nước 100%, ngâm đá thoải mái không bong tróc ạ.',
        ]);

        /** @var AiWorkflowService $service */
        $service = app(AiWorkflowService::class);
        $workflow = $service->create([
            'code'         => 'wf_hoa_sticker_full',
            'name'         => 'Quy trình Hoa tư vấn tem nhãn đầy đủ',
            'module_scope' => 'omni_inbox',
            'trigger_type' => 'inbox_message',
            'graph_json'   => $this->buildSalesGraph(),
        ], $publisher->id);
        $service->publish($workflow, $publisher->id);

        /** @var WorkflowDispatcherContract $dispatcher */
        $dispatcher = app(WorkflowDispatcherContract::class);

        // --- LƯỢT 1: Khách nhắn "Em ơi in 500 tem giá sao?" ---
        $turn1 = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: 'inbox_message',
            correlationType: 'inbox_conversation',
            correlationId: 401,
            workflowId: $workflow->id,
            messageText: 'Em ơi in 500 tem giá sao?',
        ));

        $this->assertSame(WorkflowRunStatus::WaitingInput->value, $turn1['status']);
        $this->assertSame('n3_collect_brief', $turn1['current_node_id']);
        $this->assertSame(['surface', 'size'], $turn1['missing_slots']);
        $this->assertSame(500, $turn1['state']['slots']['qty']);
        $this->assertArrayNotHasKey('surface', $turn1['state']['slots']); // "chưa rõ" đã bị PHP Gate loại bỏ!
        $this->assertCount(1, $sentReplies);

        $runAfterTurn1 = AiWorkflowRun::query()->findOrFail($turn1['run_id']);
        $this->assertNotNull($runAfterTurn1->timeout_at);
        $this->assertSame('timeout', $runAfterTurn1->timeout_handle);

        // --- LƯỢT 2: Khách bổ sung "Dán ly đá, tròn 6x6cm" -> Trượt thẳng qua Tra kho -> Điều kiện -> Agent Hoa báo 350.000đ! ---
        $turn2 = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: 'inbox_message',
            correlationType: 'inbox_conversation',
            correlationId: 401,
            workflowId: $workflow->id,
            messageText: 'Dán ly đá, tròn 6x6cm',
        ));

        $this->assertSame($turn1['run_id'], $turn2['run_id']);
        $this->assertSame(WorkflowRunStatus::WaitingInput->value, $turn2['status']);
        $this->assertSame('n6_quote_agent', $turn2['current_node_id']);
        $this->assertSame(4, $turn2['steps_executed']); // n3_collect_brief -> n4_lookup -> n5_price_check -> n6_quote_agent
        $this->assertSame(350000.0, (float) $turn2['state']['lookup_first']['price']);
        $this->assertCount(2, $sentReplies);
        $this->assertStringContainsString('350.000đ', $sentReplies[1]['text']);

        // Bảo đảm clone in-memory ở `n6_quote_agent` không ghi đè cấu hình gốc của Agent Hoa trong DB.
        $this->assertSame(['studio.query_data', 'omni_inbox.escalate_to_staff'], $agent->fresh()->enabledTools());

        // Bước `n6_quote_agent` đã lưu đúng UUID `ai_execution_id` vào `ai_workflow_run_steps`.
        $agentStepLog = AiWorkflowRunStep::query()
            ->where('run_id', $turn1['run_id'])
            ->where('node_id', 'n6_quote_agent')
            ->firstOrFail();
        $this->assertNotEmpty($agentStepLog->ai_execution_id);

        // --- LƯỢT 3A: Khách hỏi câu phụ "Mực ngâm nước có bong không?" -> `stay_on_node = true`, trả lời & vẫn neo ở `n6_quote_agent` ---
        $turn3a = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: 'inbox_message',
            correlationType: 'inbox_conversation',
            correlationId: 401,
            workflowId: $workflow->id,
            messageText: 'Mực ngâm nước có bong không em?',
        ));

        $this->assertSame(WorkflowRunStatus::WaitingInput->value, $turn3a['status']);
        $this->assertSame('n6_quote_agent', $turn3a['current_node_id']);
        $this->assertCount(3, $sentReplies);
        $this->assertStringContainsString('chống nước', $sentReplies[2]['text']);

        // --- LƯỢT 3B: Khách chốt đơn -> Kết thúc luồng (`completed`) ---
        $turn3b = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: 'inbox_message',
            correlationType: 'inbox_conversation',
            correlationId: 401,
            workflowId: $workflow->id,
            messageText: 'Ok chốt đơn lên đơn cho anh nhé',
        ));

        $this->assertSame(WorkflowRunStatus::Completed->value, $turn3b['status']);
        $this->assertSame('confirm', $turn3b['state']['last_response_route']);
    }

    public function test_ai_router_uses_llm_when_ambiguous_and_collect_brief_escalates_on_human_request(): void
    {
        [$publisher] = $this->createPublisherAndCatalog();

        $gatewayMock = Mockery::mock(CoreAiGatewayContract::class);
        $gatewayMock->shouldReceive('executeStructured')
            ->twice()
            ->andReturnUsing(function (AiStructuredRequest $req): AiStructuredResponse {
                if ($req->operation === 'workflow.ai_router') {
                    return new AiStructuredResponse(
                        text: '{"branch":"hoi_tem","confidence":0.94,"reason":"Miếng dán hộp bánh là tem nhãn"}',
                        data: ['branch' => 'hoi_tem', 'confidence' => 0.94, 'reason' => 'Miếng dán hộp bánh là tem nhãn'],
                    );
                }

                return new AiStructuredResponse(
                    text: '{"extracted_slots":{},"intent":"escalate_human","reply_text":""}',
                    data: ['extracted_slots' => [], 'intent' => 'escalate_human', 'reply_text' => ''],
                );
            });

        $this->app->instance(CoreAiGatewayContract::class, $gatewayMock);

        /** @var AiWorkflowService $service */
        $service = app(AiWorkflowService::class);
        $workflow = $service->create([
            'code'         => 'wf_router_llm_escalate',
            'name'         => 'Test AI Router LLM & Escalate',
            'module_scope' => 'omni_inbox',
            'trigger_type' => 'inbox_message',
            'graph_json'   => $this->buildSalesGraph(),
        ], $publisher->id);
        $service->publish($workflow, $publisher->id);

        /** @var WorkflowDispatcherContract $dispatcher */
        $dispatcher = app(WorkflowDispatcherContract::class);

        // Tin nhắn không chứa từ khóa "tem/decal/sticker" nhưng đòi gặp quản lý -> Router gọi LLM chọn `hoi_tem`, CollectBrief bắt `escalate_human` -> `n7_escalate`!
        $res = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: 'inbox_message',
            correlationType: 'inbox_conversation',
            correlationId: 402,
            workflowId: $workflow->id,
            messageText: 'Bên mình làm miếng dán hộp bánh kiểu gì vậy, cho gặp quản lý báo giá sỉ 50 vạn cái ngay!',
        ));

        $this->assertSame(WorkflowRunStatus::Escalated->value, $res['status']);
        $this->assertSame('n7_escalate', $res['current_node_id']);
        $this->assertSame('hoi_tem', $res['state']['last_route']);
    }
}
