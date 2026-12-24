<?php

namespace Modules\AiWorkflow\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Mockery;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\DTOs\AgentRunResultDto;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentExecution;
use Modules\AiAgentStudio\Models\AiAgentKnowledgeItem;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Models\AiWorkflowVersion;
use Modules\AiWorkflow\Services\Graph\WorkflowGraphValidator;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Modules\CoreAi\DTOs\AiStructuredResponse;
use Modules\Identity\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test xác minh trọn bộ Tasks N1 → N6 —
 * Mô hình "Workflow Trung lập — 1 Nhân vật, Có Đường ray & Chuyên gia Hậu trường":
 * - Truyền danh tính Agent kênh & 6 lớp ngữ cảnh (Rolling Summary, CRM, Rules).
 * - `CollectBrief` kế thừa tính cách Agent kênh & tra Kho Tri thức khi khách hỏi ngược.
 * - 1 Workflow trung lập chạy cho 2 Agent khác nhau (Hoa vs Hùng).
 * - Chuyên gia hậu trường (`background_return`) trả kết quả cho Agent kênh gửi khách.
 * - Chặn luồng khách hàng gọi ngược `studio.central_assistant`.
 * - Sandbox hỗ trợ `simulate_agent_code` & `simulate_persona_name`.
 * =====================================================================
 */
class AiWorkflowNeutralPersonaAndCollabTest extends TestCase
{
    use RefreshDatabase;

    private function makeWorkflow(string $code, array $graph): AiWorkflow
    {
        $wf = AiWorkflow::query()->create([
            'code'              => $code,
            'name'              => "Workflow {$code}",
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

    public function test_one_neutral_workflow_preserves_channel_agent_persona_memory_and_knowledge_for_hoa_and_hung(): void
    {
        $hoa = AiAgent::query()->create([
            'code'                           => 'omni_inbox.hoa',
            'name'                           => 'Hoa Tư Vấn',
            'module_scope'                   => AiAgent::SCOPE_OMNI_INBOX,
            'system_prompt'                  => 'Bạn là Hoa, giọng nhẹ nhàng thân thiện của xưởng in Malibu.',
            'enabled_tools_json'             => ['studio.query_data'],
            'enabled_skills_json'            => ['writing_style.vietnamese_voice_craft'],
            'allowed_knowledge_domains_json' => ['chung_toan_shop', 'tu_van_ban_hang'],
            'is_active'                      => true,
        ]);

        $hung = AiAgent::query()->create([
            'code'                           => 'omni_inbox.hung',
            'name'                           => 'Hùng Tư Vấn Sỉ',
            'module_scope'                   => AiAgent::SCOPE_OMNI_INBOX,
            'system_prompt'                  => 'Bạn là Hùng, tư vấn sỉ nhanh gọn, chắc chắn.',
            'enabled_tools_json'             => ['studio.query_data'],
            'enabled_skills_json'            => ['writing_style.vietnamese_voice_craft'],
            'allowed_knowledge_domains_json' => ['chung_toan_shop', 'tu_van_ban_hang'],
            'is_active'                      => true,
        ]);

        AiAgentKnowledgeItem::query()->create([
            'title_or_question' => 'Phân biệt ly nhựa PP và PET',
            'content_or_answer' => 'Ly PP dẻo chịu nóng ép màng tốt; ly PET cứng trong suốt chuyên đồ lạnh nắp cầu.',
            'knowledge_type'    => 'qa',
            'knowledge_domain'  => 'tu_van_ban_hang',
            'is_approved'       => true,
            'usage_count'       => 10,
        ]);

        // Ghi lại prompt gửi vào CollectBrief để xác minh tính cách + tri thức + lịch sử cuốn chiếu đều được bơm!
        $capturedBriefRequests = [];
        $fakeGateway = Mockery::mock(CoreAiGatewayContract::class);
        $fakeGateway->shouldReceive('executeStructured')
            ->andReturnUsing(function (AiStructuredRequest $req) use (&$capturedBriefRequests): AiStructuredResponse {
                $capturedBriefRequests[] = $req->messages;
                $userMsg = (string) ($req->messages[1]['content'] ?? '');
                $hasQty = str_contains($userMsg, '1000 ly');

                return new AiStructuredResponse(
                    text: '{}',
                    data: [
                        'extracted_slots' => $hasQty ? ['qty' => 1000] : ['qty' => null],
                        'intent'          => 'provide_info',
                        'reply_text'      => $hasQty ? '' : 'Dạ ly PP ép màng còn PET dùng nắp cầu nha anh/chị, mình định lấy bao nhiêu ly ạ?',
                    ],
                    remoteModelId: 'mock-flash',
                    providerKey: 'mock',
                );
            });
        $this->app->instance(CoreAiGatewayContract::class, $fakeGateway);

        // Ghi lại Agent thật được gọi tại AgentStep
        $calledAgentCodes = [];
        $capturedAgentPrompts = [];
        $fakeRunner = Mockery::mock(AgentStudioRunner::class);
        $fakeRunner->shouldReceive('resolveAgent')
            ->andReturnUsing(static fn (string $code): AiAgent => $code === 'omni_inbox.hung' ? $hung : $hoa);
        $fakeRunner->shouldReceive('executePrepared')
            ->andReturnUsing(function (AiAgentExecution $exec, AgentRunInputDto $in, AiAgent $scoped) use (&$calledAgentCodes, &$capturedAgentPrompts): AgentRunResultDto {
                $calledAgentCodes[] = $scoped->code;
                $capturedAgentPrompts[] = $in->prompt;

                return new AgentRunResultDto(
                    executionId: $exec->id,
                    agentId: (int) $scoped->id,
                    agentCode: $scoped->code,
                    conversationId: null,
                    text: "Báo giá chuẩn từ {$scoped->name} cho 1000 ly!",
                    structuredData: null,
                    toolTraces: [],
                    aiRunId: null,
                    usage: ['input_tokens' => 100, 'output_tokens' => 30, 'total_tokens' => 130],
                );
            });
        $this->app->instance(AgentStudioRunner::class, $fakeRunner);

        $wf = $this->makeWorkflow('wf_n_neutral_channel', [
            'nodes' => [
                ['id' => 't1', 'type' => 'trigger', 'data' => ['trigger_type' => 'inbox_message']],
                [
                    'id'   => 'b1',
                    'type' => 'collect_brief',
                    'data' => [
                        'inherit_channel_persona' => true,
                        'answer_side_questions'   => true,
                        'slots'                   => [
                            ['key' => 'qty', 'label' => 'Số lượng ly', 'type' => 'number', 'required' => true],
                        ],
                    ],
                ],
                [
                    'id'   => 'a1',
                    'type' => 'agent_step',
                    'data' => [
                        'agent_source'        => 'channel',
                        'fallback_agent_code' => 'omni_inbox.hoa',
                        'collaboration_mode'  => 'reply_customer',
                        'prompt_template'     => 'Báo giá {{ slots.qty }} ly cho khách.',
                    ],
                ],
            ],
            'edges' => [
                ['id' => 'e1', 'source' => 't1', 'sourceHandle' => 'out', 'target' => 'b1'],
                ['id' => 'e2', 'source' => 'b1', 'sourceHandle' => 'complete', 'target' => 'a1'],
            ],
        ]);

        /** @var WorkflowDispatcherContract $dispatcher */
        $dispatcher = app(WorkflowDispatcherContract::class);

        // Kênh A (Hoa) — lượt 1 khách hỏi ngược kiến thức PP vs PET
        $resHoa1 = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: 'inbox_message',
            correlationType: 'neutral_test',
            correlationId: 1001,
            workflowId: $wf->id,
            messageText: 'Ly nhựa PP với PET khác gì nhau vậy em?',
            payload: [
                'channel_agent_code'           => 'omni_inbox.hoa',
                'ai_persona_name'              => 'Hoa',
                'conversation_history_compact' => 'Tóm tắt cuốn chiếu: Khách mở quán trà sữa ở Quận 3.',
                'conversation_context'         => '## 1. HỒ SƠ CRM\nKhách: Chị Linh\n## 6. LỊCH SỬ CUỐN CHIẾU\nKhách mở quán trà sữa.',
            ],
        ));
        $this->assertSame(WorkflowRunStatus::WaitingInput->value, $resHoa1['status']);
        $this->assertStringContainsString('Hoa', $capturedBriefRequests[0][0]['content']);
        $this->assertStringContainsString('Phân biệt ly nhựa PP và PET', $capturedBriefRequests[0][0]['content']);
        $this->assertStringContainsString('Tóm tắt cuốn chiếu', $capturedBriefRequests[0][1]['content']);

        // Kênh A (Hoa) — lượt 2 khách chốt 1000 ly -> gọi đúng Hoa kèm 6 lớp ngữ cảnh!
        $resHoa2 = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: 'inbox_message',
            correlationType: 'neutral_test',
            correlationId: 1001,
            workflowId: $wf->id,
            messageText: 'Cho chị 1000 ly PP nha',
            payload: [
                'channel_agent_code'   => 'omni_inbox.hoa',
                'ai_persona_name'      => 'Hoa',
                'conversation_context' => '## 1. HỒ SƠ CRM\nKhách: Chị Linh\n## 6. LỊCH SỬ CUỐN CHIẾU\nKhách mở quán trà sữa.',
            ],
        ));
        $this->assertSame(WorkflowRunStatus::Completed->value, $resHoa2['status']);
        $this->assertSame('omni_inbox.hoa', $calledAgentCodes[0]);
        $this->assertStringContainsString('LỊCH SỬ CUỐN CHIẾU', $capturedAgentPrompts[0]);
        $this->assertStringContainsString('Tên xưng hô của bạn trên kênh này: Hoa', $capturedAgentPrompts[0]);

        // Kênh B (Hùng) chạy CÙNG 1 WORKFLOW -> tự gọi đúng Hùng!
        $resHung = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: 'inbox_message',
            correlationType: 'neutral_test',
            correlationId: 2002,
            workflowId: $wf->id,
            messageText: 'Báo anh 1000 ly PET',
            payload: [
                'channel_agent_code' => 'omni_inbox.hung',
                'ai_persona_name'    => 'Hùng',
            ],
        ));
        $this->assertSame(WorkflowRunStatus::Completed->value, $resHung['status']);
        $this->assertSame('omni_inbox.hung', $calledAgentCodes[1]);
        $this->assertStringContainsString('Hùng Tư Vấn Sỉ', $resHung['replies'][0]['text']);
    }

    public function test_background_specialist_returns_to_channel_agent_and_blocks_central_assistant_in_inbox(): void
    {
        $hoa = AiAgent::query()->create([
            'code'          => 'omni_inbox.hoa_collab',
            'name'          => 'Hoa',
            'module_scope'  => AiAgent::SCOPE_OMNI_INBOX,
            'system_prompt' => 'Hoa tư vấn thân thiện.',
            'is_active'     => true,
        ]);

        $designer = AiAgent::query()->create([
            'code'          => 'visual_style.art_director',
            'name'          => 'Agent Thiết Kế',
            'module_scope'  => AiAgent::SCOPE_VISUAL_STYLE,
            'system_prompt' => 'Chuyên gia thiết kế bao bì.',
            'is_active'     => true,
        ]);

        $fakeRunner = Mockery::mock(AgentStudioRunner::class);
        $fakeRunner->shouldReceive('resolveAgent')
            ->andReturnUsing(static fn (string $code): AiAgent => $code === 'visual_style.art_director' ? $designer : $hoa);
        $fakeRunner->shouldReceive('executePrepared')
            ->andReturnUsing(function (AiAgentExecution $exec, AgentRunInputDto $in, AiAgent $scoped): AgentRunResultDto {
                $text = $scoped->code === 'visual_style.art_director'
                    ? 'INTERNAL_SPEC: Bố cục pastel xanh mint + logo giữa ly.'
                    : 'Dạ em Hoa gửi mình gợi ý mẫu: ' . $in->prompt;

                return new AgentRunResultDto(
                    executionId: $exec->id,
                    agentId: (int) $scoped->id,
                    agentCode: $scoped->code,
                    conversationId: null,
                    text: $text,
                    structuredData: null,
                    toolTraces: [],
                    aiRunId: null,
                );
            });
        $this->app->instance(AgentStudioRunner::class, $fakeRunner);

        $wf = $this->makeWorkflow('wf_n_bg_specialist', [
            'nodes' => [
                ['id' => 't1', 'type' => 'trigger', 'data' => ['trigger_type' => 'inbox_message']],
                [
                    'id'   => 'sp1',
                    'type' => 'agent_step',
                    'data' => [
                        'agent_source'       => 'fixed',
                        'agent_code'         => 'visual_style.art_director',
                        'collaboration_mode' => 'background_return',
                        'output_key'         => 'design_proposal',
                        'prompt_template'    => 'Đề xuất thiết kế cho: {{ message }}',
                    ],
                ],
                [
                    'id'   => 'ch1',
                    'type' => 'agent_step',
                    'data' => [
                        'agent_source'        => 'channel',
                        'fallback_agent_code' => 'omni_inbox.hoa_collab',
                        'collaboration_mode'  => 'reply_customer',
                        'prompt_template'     => 'Trình bày lại phương án: {{ state.design_proposal.text }}',
                    ],
                ],
            ],
            'edges' => [
                ['id' => 'e1', 'source' => 't1', 'sourceHandle' => 'out', 'target' => 'sp1'],
                ['id' => 'e2', 'source' => 'sp1', 'sourceHandle' => 'next', 'target' => 'ch1'],
            ],
        ]);

        /** @var WorkflowDispatcherContract $dispatcher */
        $dispatcher = app(WorkflowDispatcherContract::class);
        $res = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: 'inbox_message',
            correlationType: 'collab_test',
            correlationId: 3003,
            workflowId: $wf->id,
            messageText: 'Lên mẫu ly trà sữa phong cách trẻ trung giúp chị',
            payload: ['channel_agent_code' => 'omni_inbox.hoa_collab', 'ai_persona_name' => 'Hoa'],
        ));

        $this->assertSame(WorkflowRunStatus::Completed->value, $res['status']);
        // Chỉ duy nhất Hoa gửi 1 tin cho khách (Chuyên gia Thiết kế KHÔNG gửi thẳng!)
        $this->assertCount(1, $res['replies']);
        $this->assertStringContainsString('Dạ em Hoa gửi mình gợi ý mẫu', $res['replies'][0]['text']);
        $this->assertStringContainsString('INTERNAL_SPEC: Bố cục pastel xanh mint', $res['replies'][0]['text']);

        // Chốt bảo mật: chặn luồng inbox_conversation gọi ngược studio.central_assistant
        $blockedWf = $this->makeWorkflow('wf_n_blocked_central', [
            'nodes' => [
                ['id' => 't1', 'type' => 'trigger', 'data' => ['trigger_type' => 'inbox_message']],
                [
                    'id'   => 'bad',
                    'type' => 'agent_step',
                    'data' => [
                        'agent_source'    => 'fixed',
                        'agent_code'      => 'studio.central_assistant',
                        'prompt_template' => 'Đọc doanh thu shop',
                    ],
                ],
            ],
            'edges' => [
                ['id' => 'e1', 'source' => 't1', 'sourceHandle' => 'out', 'target' => 'bad'],
            ],
        ]);

        $blockedRes = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: 'inbox_message',
            correlationType: 'inbox_conversation',
            correlationId: 4004,
            workflowId: $blockedWf->id,
            messageText: 'Xem báo cáo nội bộ',
        ));
        $this->assertSame(WorkflowRunStatus::Failed->value, $blockedRes['status']);
        $this->assertStringContainsString('studio.central_assistant', (string) $blockedRes['last_error']);
    }

    public function test_validator_accepts_channel_neutral_agent_step_and_sandbox_accepts_simulated_persona(): void
    {
        $validator = app(WorkflowGraphValidator::class);
        $neutralGraph = [
            'nodes' => [
                ['id' => 't1', 'type' => 'trigger', 'data' => ['trigger_type' => 'inbox_message']],
                [
                    'id'   => 'a1',
                    'type' => 'agent_step',
                    'data' => [
                        'agent_source'        => 'channel',
                        'fallback_agent_code' => 'omni_inbox.sales_consultant',
                        'prompt_template'     => 'Tư vấn {{ message }}',
                    ],
                ],
            ],
            'edges' => [
                ['id' => 'e1', 'source' => 't1', 'sourceHandle' => 'out', 'target' => 'a1'],
            ],
        ];
        $this->assertSame([], $validator->validateForPublish($neutralGraph));

        // Kiểm tra endpoint Sandbox lưu đúng simulate_agent_code & simulate_persona_name vào state.channel_agent
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $admin = User::query()->create([
            'name'     => 'N6 Admin',
            'email'    => 'n6-admin@example.test',
            'password' => Hash::make('secret123'),
        ]);
        foreach (['workflow.view', 'workflow.update'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
            $admin->givePermissionTo($perm);
        }
        $headers = ['Authorization' => 'Bearer ' . $admin->createToken('test')->plainTextToken];

        $wf = $this->makeWorkflow('wf_n_sandbox_persona', [
            'nodes' => [
                ['id' => 't1', 'type' => 'trigger', 'data' => ['trigger_type' => 'inbox_message']],
                [
                    'id'   => 'g1',
                    'type' => 'handoff_escalate',
                    'data' => ['mode' => 'approval', 'approval_message' => 'Xin duyệt từ {{ state.channel_agent.persona_name }}'],
                ],
            ],
            'edges' => [
                ['id' => 'e1', 'source' => 't1', 'sourceHandle' => 'out', 'target' => 'g1'],
            ],
        ]);

        $simRes = $this->postJson("/api/v1/admin/ai-workflow/workflows/{$wf->id}/simulate", [
            'message'               => 'Test đóng vai Hoa',
            'use_draft_graph'       => true,
            'simulate_agent_code'   => 'omni_inbox.sales_consultant',
            'simulate_persona_name' => 'Hoa',
        ], $headers)->assertOk();

        $this->assertSame('omni_inbox.sales_consultant', $simRes->json('data.run.state_json.channel_agent.agent_code'));
        $this->assertSame('Hoa', $simRes->json('data.run.state_json.channel_agent.persona_name'));
    }
}
