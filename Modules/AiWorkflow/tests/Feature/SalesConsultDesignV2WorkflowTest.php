<?php

namespace Modules\AiWorkflow\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Mockery;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\DTOs\AgentRunResultDto;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Registries\AgentToolRegistry;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Registries\WorkflowChannelResponderRegistry;
use Modules\AiWorkflow\Services\AiWorkflowService;
use Modules\AiWorkflow\Services\Engine\WorkflowGraphRunner;
use Modules\AiWorkflow\Services\Engine\WorkflowRunStateManager;
use Modules\AiWorkflow\Services\Graph\WorkflowGraphValidator;
use Modules\AiWorkflow\Services\Nodes\Support\AgentStepResumeClassifier;
use Modules\AiWorkflow\Services\Templates\SalesConsultDesignV2GraphBuilder as Builder;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\Contracts\WorkflowCallableToolContract;
use Modules\Core\Contracts\WorkflowChannelResponderContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\Identity\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm định và chạy các nhánh thay đổi của WF #2 V2.
 * CÁC HÀM/METHOD TRONG FILE:
 * - beforeRefreshingDatabase(), setUp(): cô lập SQLite, AI, HTTP và kênh gửi.
 * - test_graph_publishes_with_real_tool_schemas(): kiểm định và xuất bản thật.
 * - test_structure_preserves_business_routes_and_unifies_prompts(): hợp đồng graph.
 * - test_slot_changed_goes_directly_to_quote_update(): chuyển và lặp báo giá.
 * - phoneCases(), test_phone_sync_never_breaks_order_flow(): bốn tình huống SĐT.
 * - test_design_image_is_handed_to_channel_and_can_be_revised(): tạo/gửi/sửa ảnh.
 * - test_image_failure_escalates_with_the_exact_brief(): bàn giao khi tool lỗi.
 * - workflow(), runAt(), tick(): tạo fixture và chạy graph nguyên vẹn.
 * - expectAgents(), fakeTool(), classifyAs(): giả lập biên ngoài, giữ executor thật.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): dữ liệu giả → assertions; chỉ ghi SQLite RAM.
 * Không phụ thuộc file baseline ngoài git, không gọi AI hoặc HTTP thật.
 * =====================================================================
 */
class SalesConsultDesignV2WorkflowTest extends TestCase
{
    use RefreshDatabase;

    private array $agents = [];
    private array $sent = [];
    private array $escalations = [];
    private AgentStudioRunner $agentRunner;
    private AgentStepResumeClassifier $resumeClassifier;

    /** INPUT: Không có. OUTPUT: Ép SQLite RAM trước khi RefreshDatabase tạo schema test. */
    protected function beforeRefreshingDatabase(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
    }

    /** INPUT: Không có. OUTPUT: Fixture/mocks; SIDE EFFECT: tạo hai Agent giả trong SQLite. */
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo(now()->setTime(12, 0));
        $this->app->instance(CoreAiGatewayContract::class, Mockery::mock(CoreAiGatewayContract::class));
        $this->agentRunner = Mockery::mock(AgentStudioRunner::class);
        $this->agentRunner->shouldNotReceive('runSync');
        $this->app->instance(AgentStudioRunner::class, $this->agentRunner);
        $this->resumeClassifier = Mockery::mock(AgentStepResumeClassifier::class);
        $this->app->instance(AgentStepResumeClassifier::class, $this->resumeClassifier);
        foreach (['omni_inbox.sales_consultant', 'visual_style.art_director'] as $code) {
            $this->agents[$code] = AiAgent::query()->create(['code' => $code, 'name' => 'Agent kiểm thử',
                'module_scope' => 'aiworkflow', 'system_prompt' => 'Chỉ dùng dữ liệu giả.', 'is_active' => true,
                'enabled_tools_json' => ['studio.query_data', 'media.generate_image']]);
        }
        $responder = Mockery::mock(WorkflowChannelResponderContract::class);
        $responder->shouldReceive('channelType')->andReturn('inbox_conversation');
        $responder->shouldReceive('sendReply')->andReturnUsing(function ($id, $text, $attachments): array {
            $this->sent[] = compact('text', 'attachments');
            return ['ok' => true, 'status' => 'auto_sent'];
        });
        $responder->shouldReceive('escalate')->andReturnUsing(function ($id, $reason): void {
            $this->escalations[] = $reason;
        });
        app(WorkflowChannelResponderRegistry::class)->register($responder);
    }

    /** INPUT: Graph và registry thật. OUTPUT: Không lỗi strict và snapshot xuất bản trên RAM. */
    public function test_graph_publishes_with_real_tool_schemas(): void
    {
        $graph = Builder::buildGraph();
        $this->assertSame([], app(WorkflowGraphValidator::class)->validateForPublish($graph));
        $workflow = $this->workflow();
        $this->assertSame('published', $workflow->status);
        $this->assertSame(1, $workflow->published_version);
        $this->assertSame($graph, $workflow->graph_json);
        $this->assertSame(Builder::buildSettings(), $workflow->settings_json);
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    /** INPUT: Graph V2. OUTPUT: Đủ nhánh nghiệp vụ, không còn prompt/cổng tham chiếu cũ. */
    public function test_structure_preserves_business_routes_and_unifies_prompts(): void
    {
        $graph = Builder::buildGraph();
        $nodes = array_column($graph['nodes'], null, 'id');
        // Đặc tả liệt kê 16 - 1 + 4 = 19 node; không bỏ nhánh nghiệp vụ để ép thành 18.
        $this->assertCount(19, $nodes);
        $this->assertCount(45, $graph['edges']);
        $this->assertArrayNotHasKey('a_quote_second', $nodes);
        $this->assertStringNotContainsString('quote_second', json_encode($graph));
        foreach (['a_quote_and_confirm', 'a_quote_update', 'a_side_consult'] as $id) {
            foreach (['prompt_template', 'followup_prompt_template'] as $field) {
                $prompt = $nodes[$id]['data'][$field];
                foreach (['9, 10', '9 hoặc 10', '20 thì 21', 'đã có file thiết kế chưa'] as $obsolete) {
                    $this->assertStringNotContainsString($obsolete, $prompt);
                }
                foreach (['3, 4 -> 5; 10 -> 11; 19, 20 -> 22; 30 -> 31; 39, 40 -> 41',
                    'Chị có mẫu chưa ạ?', '400.000đ', 'gap_mm = 2', 'offset_mm = 0',
                    'dimension_mode = "cut_size"', 'sheet_preset_code = "malibu_330x420"',
                    'chot_sale_tem_tet', 'chot_sale_name_card', 'Dạ chị'] as $required) {
                    $this->assertStringContainsString($required, $prompt);
                }
            }
        }
        $this->assertSame('quote_first', $nodes['a_quote_and_confirm']['data']['output_key']);
        $this->assertSame('quote_reply', $nodes['a_quote_update']['data']['output_key']);
        foreach (['t_sync_contact_phone' => ['tool_action', 'omni_inbox.update_contact_info', false, 'per_brief_version'],
            'ai_generate_design' => ['ai_tool_action', 'media.generate_image', true, 'none']] as $id => $expected) {
            $data = $nodes[$id]['data'];
            $this->assertSame($expected, [$nodes[$id]['type'], $data['tool_key'],
                $data['queue_attachments_for_channel'], $data['idempotency_mode']]);
        }
        $this->assertSame('handoff_escalate', $nodes['h_escalate_design']['type']);
        $this->assertSame(['studio.query_data'], $nodes['a_design_specialist']['data']['tool_keys']);
        $this->assertSame(['design_prompt', 'design_image'], $nodes['a_channel_send_design']['data']['invalidate_state_keys']);
        $outgoing = array_filter($graph['edges'], static fn ($edge) => $edge['source'] === 'a_channel_send_design');
        $this->assertSame(['duyet_mau' => 'a_create_draft_order', 'sua_mau' => 'a_design_specialist',
            'slot_changed' => 'a_quote_update', 'timeout' => 'f_followup', 'escalate' => 'h_escalate_staff'],
            array_column($outgoing, 'target', 'sourceHandle'));
        $positions = array_map(static fn ($node) => json_encode($node['position']), $graph['nodes']);
        $this->assertCount(19, array_unique($positions));
        $this->assertSame(['max_steps_per_tick' => 15, 'quiet_hours' => ['enabled' => true,
            'start' => '22:00', 'end' => '08:00', 'resume_after' => '08:05', 'timezone' => 'Asia/Ho_Chi_Minh']], Builder::buildSettings());
    }

    /** INPUT: Khách đổi cỡ hai lượt. OUTPUT: Đi thẳng sang cập nhật giá, rồi tự lặp đúng node. */
    public function test_slot_changed_goes_directly_to_quote_update(): void
    {
        $this->classifyAs('slot_changed', ['slots' => ['size' => 'Tròn 6cm']], 2);
        $this->expectAgents([
            ['omni_inbox.sales_consultant', 'Giá mới.', ['Tròn 6cm']],
            ['omni_inbox.sales_consultant', 'Giá mới.', ['Tròn 6cm']],
        ]);
        $run = $this->runAt('a_quote_and_confirm', ['slots' => ['size' => 'Tròn 5cm']]);
        foreach ([1, 2] as $turn) {
            $result = $this->tick($run->fresh(), 'Đổi sang tem tròn 6cm');
            $this->assertSame('waiting_input', $result['status']);
            $this->assertSame('a_quote_update', $result['current_node_id']);
        }
        $this->assertSame(['a_quote_and_confirm', 'a_quote_update', 'a_quote_update', 'a_quote_update'],
            $run->steps()->pluck('node_id')->all());
        $this->assertSame('slot_changed', $run->steps()->first()->edge_handle_taken);
    }

    /** INPUT: Không có. OUTPUT: SĐT có/rỗng/null và lỗi tool để kiểm đủ các cổng. */
    public static function phoneCases(): array
    {
        return ['có SĐT' => ['0909123456', true], 'rỗng' => ['', true],
            'null' => [null, true], 'lỗi CRM' => ['0909123456', false]];
    }

    /** INPUT: Slots đủ và kết quả tool giả. OUTPUT: PHP 0 token luôn đi tới nhánh thiết kế. */
    #[DataProvider('phoneCases')]
    public function test_phone_sync_never_breaks_order_flow(?string $phone, bool $ok): void
    {
        $workflow = $this->workflow();
        $hasPhone = $phone !== null && $phone !== '';
        $this->fakeTool('omni_inbox.update_contact_info', 'php', ['phone' => '0909123456'], ['ok' => $ok], $hasPhone ? 1 : 0);
        $this->expectAgents([['omni_inbox.sales_consultant', 'Dạ chị gửi thông tin cần in nha.', ['khai_thac_gu_khach']]]);
        $run = $this->runAt('a_quote_and_confirm', ['slots' => ['product_spec' => 'Tem nhãn',
            'size' => 'Tròn 5cm', 'need_design' => 'Cần thiết kế mới', 'customer_phone' => $phone]], $workflow);
        // Đi qua CollectBrief thật bằng fast-forward khi đã đủ slots, không cần AI trích xuất.
        $result = $this->tick($run, '', ['force_edge_handle' => 'chot_gia']);
        $this->assertSame('waiting_input', $result['status']);
        $this->assertSame('a_gu_brief', $result['current_node_id']);
        $expected = ['c_collect_order', 'k_has_phone'];
        if ($hasPhone) {
            $expected[] = 't_sync_contact_phone';
        }
        $this->assertSame([...$expected, 'k_need_design', 'a_gu_brief'], $run->steps()->pluck('node_id')->all());
        $steps = $run->steps()->get()->keyBy('node_id');
        $this->assertSame($hasPhone ? 'true' : 'false', $steps['k_has_phone']->edge_handle_taken);
        foreach (['k_has_phone', 'k_need_design', ...($hasPhone ? ['t_sync_contact_phone'] : [])] as $id) {
            $this->assertSame('php', $steps[$id]->execution_mode);
            $this->assertNull($steps[$id]->ai_execution_id);
        }
        if ($hasPhone) {
            $this->assertSame($ok ? 'success' : 'error', $steps['t_sync_contact_phone']->edge_handle_taken);
            $this->assertSame($ok, $run->fresh()->state_json['contact_sync']['ok']);
        }
    }

    /** INPUT: Art Director/ảnh giả và yêu cầu sửa. OUTPUT: Mỗi lượt gửi đúng ảnh, tiêu thụ khay. */
    public function test_design_image_is_handed_to_channel_and_can_be_revised(): void
    {
        $workflow = $this->workflow();
        $url = 'https://example.test/design.png';
        $prompt = 'Bố cục tròn, màu xanh. In: Tiệm Mộc – 0909123456';
        $this->fakeTool('media.generate_image', 'ai', ['prompt' => $prompt, 'aspect_ratio' => '1:1',
            'folder' => 'ai-generated', 'visibility' => 'public', 'title' => 'Mẫu thiết kế Tem nhãn'],
            ['ok' => true, 'url' => $url, 'mime' => 'image/png'], 2);
        $this->expectAgents([
            ['visual_style.art_director', $prompt, ['Tiệm Mộc – 0909123456', 'Bố cục tròn']],
            ['omni_inbox.sales_consultant', 'Dạ mình kiểm tra chính tả và số điện thoại giúp em nha!', [$prompt, $url]],
            ['visual_style.art_director', $prompt, [$prompt, 'Đổi màu nền sang xanh']],
            ['omni_inbox.sales_consultant', 'Dạ em gửi mẫu đã sửa ạ.', [$prompt, $url]],
        ]);
        $this->classifyAs('sua_mau');
        $run = $this->runAt('a_design_specialist', ['slots' => ['product_spec' => 'Tem nhãn',
            'design_brief' => 'Bố cục tròn', 'print_content' => 'Tiệm Mộc – 0909123456']], $workflow);
        foreach (['Lên mẫu giúp chị', 'Đổi màu nền sang xanh'] as $message) {
            $result = $this->tick($run->fresh(), $message);
            $this->assertSame('waiting_input', $result['status']);
            $this->assertSame('a_channel_send_design', $result['current_node_id']);
            $this->assertSame([], $run->fresh()->state_json[WorkflowRunStateManager::KEY_PENDING_ATTACHMENTS]);
        }
        $this->assertCount(2, $this->sent);
        foreach ($this->sent as $reply) {
            $this->assertCount(1, $reply['attachments']);
            $this->assertSame($url, $reply['attachments'][0]['url']);
        }
        $this->assertSame(['a_design_specialist', 'ai_generate_design', 'a_channel_send_design',
            'a_channel_send_design', 'a_design_specialist', 'ai_generate_design', 'a_channel_send_design'], $run->steps()->pluck('node_id')->all());
        $delivery = $run->steps()->where('node_id', 'a_channel_send_design')->where('status', 'paused')->get();
        foreach ($delivery as $step) {
            $this->assertSame(1, $step->output_json['forwarded_attachments_count']);
        }
    }

    /** INPUT: Tool sinh ảnh trả ok=false. OUTPUT: Chuyển NV, giữ nguyên brief và nội dung in. */
    public function test_image_failure_escalates_with_the_exact_brief(): void
    {
        $workflow = $this->workflow();
        $this->fakeTool('media.generate_image', 'ai', ['prompt' => 'Prompt mẫu', 'aspect_ratio' => '1:1',
            'folder' => 'ai-generated', 'visibility' => 'public', 'title' => 'Mẫu thiết kế Tem nhãn'],
            ['ok' => false, 'message' => 'Không tạo được ảnh.']);
        $this->expectAgents([['visual_style.art_director', 'Prompt mẫu', ['Nền kem', 'Tiệm Mộc – 0909123456']]]);
        $run = $this->runAt('a_design_specialist', ['slots' => ['product_spec' => 'Tem nhãn',
            'design_brief' => 'Nền kem', 'print_content' => 'Tiệm Mộc – 0909123456']], $workflow);
        $result = $this->tick($run, 'Lên mẫu giúp chị');
        $this->assertSame('escalated', $result['status']);
        $this->assertSame('h_escalate_design', $result['current_node_id']);
        $reason = 'Cần nhân viên thiết kế lên mẫu – Brief: Nền kem | Nội dung in: Tiệm Mộc – 0909123456';
        $this->assertSame($reason, $run->fresh()->state_json['escalate_reason']);
        $this->assertSame([$reason], $this->escalations);
        $this->assertCount(1, $this->sent);
        $this->assertSame('Dạ em đã chuyển đầy đủ thông tin và nội dung in cho bạn thiết kế lên mẫu cho mình rồi ạ, có mẫu bên em gửi mình xem ngay nha!', $this->sent[0]['text']);
        $this->assertSame([], $this->sent[0]['attachments']);
        $this->assertSame('error', $run->steps()->where('node_id', 'ai_generate_design')->first()->edge_handle_taken);
        $this->assertSame(['a_design_specialist', 'ai_generate_design', 'h_escalate_design'], $run->steps()->pluck('node_id')->all());
    }

    /** INPUT: Không có. OUTPUT: Workflow xuất bản; SIDE EFFECT: ghi fixture vào SQLite RAM. */
    private function workflow(): AiWorkflow
    {
        $owner = User::query()->create(['name' => 'Chủ test', 'email' => uniqid('wf2_') . '@example.test', 'password' => 'fixture-only']);
        $service = app(AiWorkflowService::class);
        $workflow = $service->create(Builder::buildMetadata() + ['trigger_type' => 'inbox_message',
            'graph_json' => Builder::buildGraph(), 'settings_json' => Builder::buildSettings()], $owner->id);
        $service->publish($workflow, $owner->id);
        return $workflow->fresh();
    }

    /** INPUT: Điểm neo, state, workflow tùy chọn. OUTPUT: Phiên live giả, graph nguyên vẹn. */
    private function runAt(string $node, array $state, ?AiWorkflow $workflow = null): AiWorkflowRun
    {
        $workflow ??= $this->workflow();
        return AiWorkflowRun::query()->create(['workflow_id' => $workflow->id, 'workflow_version' => $workflow->published_version,
            'correlation_type' => 'inbox_conversation', 'correlation_id' => 42, 'status' => 'waiting_input',
            'current_node_id' => $node, 'state_json' => $state, 'is_sandbox' => false, 'is_shadow' => false]);
    }

    /** INPUT: Phiên, tin khách và payload. OUTPUT: Summary; SIDE EFFECT: chạy executor/ghi steps thật. */
    private function tick(AiWorkflowRun $run, string $message, array $payload = []): array
    {
        return app(WorkflowGraphRunner::class)->run($run, new WorkflowDispatchInputDto(
            'inbox_message', 'inbox_conversation', 42, messageText: $message, payload: $payload));
    }

    /** INPUT: Chuỗi Agent/text/nội dung prompt mong đợi. OUTPUT: Mock kiểm thứ tự, prompt và quyền Tool. */
    private function expectAgents(array $calls): void
    {
        foreach ($this->agents as $code => $agent) {
            $this->agentRunner->shouldReceive('resolveAgent')->with($code)->andReturn($agent);
        }
        $this->agentRunner->shouldReceive('executePrepared')->times(count($calls))
            ->andReturnUsing(function ($execution, AgentRunInputDto $input, AiAgent $agent) use (&$calls): AgentRunResultDto {
                [$code, $text, $needles] = array_shift($calls);
                $this->assertSame($code, $input->agentCodeOrId);
                foreach ($needles as $needle) {
                    $this->assertStringContainsString($needle, $input->prompt);
                }
                if ($code === 'visual_style.art_director') {
                    $this->assertSame(['studio.query_data'], $agent->enabledTools());
                }
                return new AgentRunResultDto((string) $execution->id, $agent->id, $code, null, $text);
            });
    }

    /** INPUT: Tool, loại, tham số, kết quả và số lần. OUTPUT: Mock SDK kiểm nội suy; không gọi dịch vụ thật. */
    private function fakeTool(string $key, string $kind, array $arguments, array $result, int $times = 1): void
    {
        $tool = Mockery::mock(StudioToolContract::class . ', ' . WorkflowCallableToolContract::class);
        $tool->shouldReceive('key')->andReturn($key);
        $tool->shouldReceive('requiredPermission')->andReturn(null);
        $tool->shouldReceive('workflowExecutionKind')->andReturn($kind);
        $sdk = Mockery::mock(Tool::class);
        $tool->shouldReceive('toSdkTool')->times($times)->andReturn($sdk);
        $sdk->shouldReceive('handle')->times($times)->withArgs(function (Request $request) use ($arguments): bool {
            $this->assertSame($arguments, $request->all());
            return true;
        })->andReturn(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        // Registry thật cấm ghi đè key khác class: thay registry test, giữ các Tool còn lại.
        $registry = new AgentToolRegistry();
        foreach (app(AgentToolRegistryContract::class)->all() as $existingKey => $existingTool) {
            if ($existingKey !== $key) {
                $registry->register($existingTool);
            }
        }
        $registry->register($tool);
        $this->app->instance(AgentToolRegistryContract::class, $registry);
    }

    /** INPUT: Nhánh và patch giả. OUTPUT: Classifier giả để chỉ kiểm điều hướng sau phân loại. */
    private function classifyAs(string $branch, array $patch = [], int $times = 1): void
    {
        $this->resumeClassifier->shouldReceive('classify')->times($times)->andReturn(['branch' => $branch,
            'is_slot_changed' => $branch === 'slot_changed', 'state_patch' => $patch, 'ai_run_id' => null]);
    }
}
