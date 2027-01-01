<?php

namespace Modules\AiWorkflow\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Services\AiWorkflowService;
use Modules\AiWorkflow\Services\AiWorkflowVersionService;
use Modules\AiWorkflow\Services\Engine\WorkflowEntryGuardEvaluator;
use Modules\AiWorkflow\Services\Engine\WorkflowRunStateManager;
use Modules\AiWorkflow\Services\Engine\WorkflowStateInterpolator;
use Modules\AiWorkflow\Services\Intent\TechnicalNoiseFilter;
use Modules\AiWorkflow\Services\Intent\WorkflowIntentClassifierService;
use Modules\AiWorkflow\Services\Nodes\AgentStepNodeExecutor;
use Modules\AiWorkflow\Services\Nodes\AiRouterNodeExecutor;
use Modules\AiWorkflow\Services\Nodes\Support\AgentStepResumeClassifier;
use Modules\AiWorkflow\Services\Nodes\TriggerNodeExecutor;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\Core\Contracts\WorkflowNodeRegistryContract;
use Modules\Core\Contracts\WorkflowTurnClassifierContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Modules\CoreAi\DTOs\AiStructuredResponse;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\Identity\Models\User;
use Modules\OmniInbox\Ai\Memory\AgentMemoryAssembler;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\ConversationAiOrchestrator;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Modules\OmniInbox\Services\Orchestrator\TypingIndicatorCoordinator;
use Modules\OmniInbox\Services\Orchestrator\WorkflowDispatchBridge;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử ý định, phủ định, cổng vào và phản hồi chờ AgentStep.
 * CÁC HÀM/METHOD TRONG FILE:
 * - setUp(), directives(), test_owner_directives_preserve_or_cancel_real_runs(): AI/fallback và DB.
 * - test_pause_stops_orchestrator_before_channel_agent(): dừng êm toàn luồng.
 * - test_shadow_takeover_does_not_cancel_live_run(): bảo vệ Shadow.
 * - test_noise_and_default_entry_fallback_use_zero_or_one_ai_call(): lọc rác/cảm xúc.
 * - test_disabled_fallback_and_invalid_ai_response_fail_safe(): cấu hình cũ và lỗi AI.
 * - replies(), test_agent_step_resumes_with_confirmation_or_slot_revision(): nhánh/state/brief.
 * - test_slot_check_propagates_failure_instead_of_accepting_revision(): lỗi AI không tự chấp thuận.
 * - test_classifier_binding_and_empty_staff_turn(): DI và constructor cũ.
 * - workflow(), conversationRun(), bundle(), bridge(): dựng fixture tích hợp.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): SQLite :memory:, AI giả → assertion; chặn HTTP thật.
 * =====================================================================
 */
class WorkflowIntentClassifierTest extends TestCase
{
    use RefreshDatabase;

    /** INPUT: Không có. OUTPUT: Môi trường giả lập queue, HTTP và cấu hình model. */
    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        config(['aiworkflow.intent_classifier' => ['provider_key' => '', 'model_id' => '', 'timeout' => 12]]);
    }

    /** INPUT: Không có. OUTPUT: Chỉ thị và quyết định độc lập để kiểm cả AI/fallback. */
    public static function directives(): array
    {
        return [
            ['@Hoa khoan lên đơn, hỏi thêm màu khách thích', 'continue_workflow'],
            ['@Hoa chưa chốt đơn vội, tư vấn hộp quà ấm áp trước', 'continue_workflow'],
            ['@Hoa đừng tạo đơn nháp vội, hỏi khách chốt size chưa', 'continue_workflow'],
            ['@Hoa đừng tạo đơn để anh xem lại thông số', 'continue_workflow'],
            ['@Hoa khoan em giúp anh lên đơn', 'continue_workflow'],
            ['@Hoa dung tao don nhap voi; hoi them gu khach', 'continue_workflow'],
            ['@Hoa decal nhựa 7x5cm 500 tem nhé', 'continue_workflow'],
            ['@Hoa chốt tạo đơn nháp 1000 tem 5cm giá 350k và xuất phiếu gửi anh Tuấn luôn', 'direct_agent_takeover'],
            ['@Hoa lên đơn nháp 22 tờ decal nhựa giá 18k/tờ rồi gửi báo giá giúp anh nhé', 'direct_agent_takeover'],
            ['@Hoa - Malibu Print gởi đơn đặt hàng cho khách luôn em', 'direct_agent_takeover'],
            ['@Hoa tạm dừng để anh tự chat với khách này', 'pause_for_human'],
            ['@Hoa đừng tạm dừng, hỏi thêm gu khách nhé', 'continue_workflow'],
            ['@Hoa chưa lên đơn, nhưng gửi phiếu báo giá cho anh ngay', 'direct_agent_takeover'],
        ];
    }

    /** INPUT: Chỉ thị/decision. OUTPUT: Run thật chỉ bị hủy khi tiếp quản hoặc nhường người. */
    #[DataProvider('directives')]
    public function test_owner_directives_preserve_or_cancel_real_runs(string $text, string $expected): void
    {
        foreach (['no_gateway', 'structured', 'error'] as $mode) {
            [$workflow, $channel, $conversation, $run] = $this->conversationRun();
            $gateway = $mode === 'no_gateway' ? null : Mockery::mock(CoreAiGatewayContract::class);
            if ($gateway !== null) {
                $expectation = $gateway->shouldReceive('executeStructured')->once()->withArgs(function (AiStructuredRequest $request) use ($workflow): bool {
                    $this->assertSame('workflow.owner_directive_classifier', $request->operation);
                    $this->assertSame('aiworkflow', $request->module);
                    $this->assertNull($request->providerKey);
                    $this->assertNull($request->modelId);
                    $this->assertSame(140, $request->options['max_tokens']);
                    $this->assertSame(0.0, $request->options['temperature']);
                    $this->assertStringContainsString($workflow->name, $request->messages[1]['content']);
                    $this->assertStringContainsString('"has_active_run":true', $request->messages[1]['content']);
                    return true;
                });
                $mode === 'error' ? $expectation->andThrow(new RuntimeException('Không có provider'))
                    : $expectation->andReturn(new AiStructuredResponse('{}', ['decision' => $expected, 'reason' => 'Phân loại giả']));
            }
            $bridge = $this->bridge(new WorkflowIntentClassifierService($gateway));
            $bundle = $this->bundle($text);
            $this->assertSame($expected, $bridge->classifyOwnerSummonTurn($bundle, $workflow->id, $conversation)['decision']);
            $target = $bridge->resolveTargetWorkflowId($channel, $conversation, $bundle, false, false, null, true);
            $this->assertSame($expected === 'direct_agent_takeover' ? null : $workflow->id, $target);
            if ($expected === 'pause_for_human') {
                $result = $bridge->dispatchLive($workflow->id, $channel, $conversation, null, $bundle,
                    null, null, null, false, null, false, true, null, hasPendingOwnerSummon: true);
                $this->assertSame('skipped', $result['status']);
                $this->assertSame('owner_requested_human_pause', $result['reason']);
                $this->assertTrue($conversation->fresh()->ai_paused_until->isFuture());
            }
            $run->refresh();
            $this->assertSame($expected === 'continue_workflow' ? 'waiting_approval' : 'cancelled', $run->status);
            if ($expected === 'continue_workflow') {
                $this->assertNotNull($run->timeout_at);
            } else {
                $this->assertNull($run->timeout_at);
                $this->assertNull($run->timeout_handle);
                if ($expected === 'direct_agent_takeover') {
                    $this->assertStringContainsString('tiếp quản lên đơn', $run->last_error);
                }
            }
        }
    }

    /** INPUT: Lệnh tạm dừng qua Orchestrator thật. OUTPUT: Không gọi Agent tự do, không gửi tin. */
    public function test_pause_stops_orchestrator_before_channel_agent(): void
    {
        [, , $conversation, $run] = $this->conversationRun();
        InboxMessage::query()->create(['conversation_id' => $conversation->id, 'direction' => 'outbound',
            'sender_type' => 'staff', 'message_type' => 'text', 'content' => '@Hoa tạm dừng để anh tự chat với khách này',
            'platform_payload_json' => ['sender_role' => 'owner'], 'sent_at' => now()]);
        $this->app->instance(WorkflowTurnClassifierContract::class, new WorkflowIntentClassifierService());
        $runner = Mockery::mock(AgentStudioRunner::class);
        $runner->shouldNotReceive('runSync', 'executePrepared');
        $this->app->instance(AgentStudioRunner::class, $runner);
        $result = app(ConversationAiOrchestrator::class)->handleConversation($conversation->id);
        $this->assertSame('owner_requested_human_pause', $result['reason']);
        $this->assertSame('cancelled', $run->fresh()->status);
        $this->assertTrue($conversation->fresh()->ai_paused_until->isFuture());
        $this->assertSame('ai_paused', app(ConversationAiOrchestrator::class)->handleConversation($conversation->id)['reason']);
        $this->assertSame(1, $conversation->messages()->count());
    }

    /** INPUT: Lệnh tiếp quản ở Shadow. OUTPUT: Không hủy run live và không sửa thời gian nghỉ. */
    public function test_shadow_takeover_does_not_cancel_live_run(): void
    {
        [, $channel, $conversation, $run] = $this->conversationRun();
        $channel->update(['settings_json' => $channel->settings_json + ['ai_workflow_mode' => 'shadow']]);
        $bridge = $this->bridge(new WorkflowIntentClassifierService());
        $this->assertNull($bridge->resolveTargetWorkflowId($channel, $conversation, $this->bundle('@Hoa lên đơn nháp ngay'), false, false, null, true));
        $this->assertSame('waiting_approval', $run->fresh()->status);
        $this->assertNotNull($run->fresh()->timeout_at);
        $this->assertNull($conversation->fresh()->ai_paused_until);
    }

    /** INPUT: Rác kỹ thuật, ảnh, keyword và lời mở đầu cảm xúc. OUTPUT: 0/1 lượt AI và Run đúng Workflow. */
    public function test_noise_and_default_entry_fallback_use_zero_or_one_ai_call(): void
    {
        $message = 'Sắp tới chị ra dòng trà thảo mộc cho mẹ bầu, muốn tìm phong cách bao bì mộc mạc an yên';
        $gateway = Mockery::mock(CoreAiGatewayContract::class);
        $gateway->shouldReceive('executeStructured')->once()->withArgs(function (AiStructuredRequest $request): bool {
            $this->assertSame('workflow.entry_guard', $request->operation);
            $this->assertStringContainsString('Bao bì trà', $request->messages[0]['content']);
            $this->assertStringContainsString('Cảm xúc thương hiệu', $request->messages[0]['content']);
            $this->assertStringContainsString('Ưu tiên câu chuyện', $request->messages[0]['content']);
            return true;
        })->andReturn(new AiStructuredResponse('{}', ['should_enter_workflow' => true, 'reason' => 'Nhu cầu bao bì']));
        $this->app->instance(CoreAiGatewayContract::class, $gateway);
        $workflow = $this->workflow(['entry_mode' => 'buying_signal', 'entry_instruction' => 'Ưu tiên câu chuyện']);
        $filter = new TechnicalNoiseFilter();
        foreach (['', '  ', '🎉❤️', '!!!', 'Alo shop', 'Cảm ơn em', 'Dạ ok', 'Shop mở cửa tới mấy giờ vậy ạ?'] as $noise) {
            $this->assertNotNull($filter->isStandaloneGreetingOrFaq($noise));
            $result = app(WorkflowDispatcherContract::class)->dispatch(new WorkflowDispatchInputDto('inbox_message', 'phase4', 1,
                workflowId: $workflow->id, messageText: $noise));
            $this->assertSame('declined_entry_guard', $result['status']);
        }
        $this->assertDatabaseCount('ai_workflow_runs', 0);
        foreach (['tư vấn hộp trà', 'cần làm nhãn mác', 'An', 'xanh', '500'] as $signal) {
            $this->assertNull($filter->isStandaloneGreetingOrFaq($signal));
        }
        $this->assertFalse($filter->isEmptyOrEmojiOnly('[Ảnh khách gửi: mẫu trà]'));
        $this->assertTrue(app(TriggerNodeExecutor::class)->defaultData()['ai_entry_fallback']);
        $bridge = $this->bridge(new WorkflowIntentClassifierService($gateway));
        $sticker = ['all' => collect([(object) ['direction' => 'inbound', 'sender_type' => 'customer', 'message_type' => 'sticker', 'content' => '', 'attachments_json' => []]])];
        $this->assertTrue($bridge->isStickerOnlyCustomerTurn($sticker));
        $this->assertFalse($bridge->hasCustomerInboundAttachments($sticker));
        foreach ([[$message, []], ['', ['has_customer_attachments' => true]], ['Báo giá 500 tem', []]] as $i => [$text, $payload]) {
            $result = app(WorkflowDispatcherContract::class)->dispatch(new WorkflowDispatchInputDto('inbox_message', 'phase4', $i + 2,
                workflowId: $workflow->id, messageText: $text, payload: $payload));
            $this->assertSame('waiting_approval', $result['status']);
            $this->assertSame($workflow->id, AiWorkflowRun::findOrFail($result['run_id'])->workflow_id);
        }
    }

    /** INPUT: Cờ tắt cũ, JSON sai, lỗi gateway và đơn cũ. OUTPUT: Không mở nhầm; cấu hình model/history được truyền. */
    public function test_disabled_fallback_and_invalid_ai_response_fail_safe(): void
    {
        $gateway = Mockery::mock(CoreAiGatewayContract::class);
        $gateway->shouldReceive('executeStructured')->once()->andReturn(new AiStructuredResponse('{}', ['should_enter_workflow' => 'false', 'reason' => 'Sai kiểu']));
        $gateway->shouldReceive('executeStructured')->once()->andThrow(new RuntimeException('Gateway lỗi'));
        $workflow = $this->workflow(['entry_mode' => 'buying_signal', 'ai_entry_fallback' => false]);
        $evaluator = new WorkflowEntryGuardEvaluator(app(WorkflowNodeRegistryContract::class), app(AiWorkflowVersionService::class), $gateway);
        $input = new WorkflowDispatchInputDto('inbox_message', 'phase4', messageText: 'Muốn tìm phong cách bao bì an yên');
        $this->assertSame('no_buying_signal', $evaluator->evaluate($workflow, 1, $input)['mode']);
        $classifier = new WorkflowIntentClassifierService($gateway);
        foreach ([[], ['has_confirmed_order' => true]] as $options) {
            $result = $classifier->classifyEntryIntent($workflow, $input->messageText, $options);
            $this->assertFalse($result['allow']);
            $this->assertSame('llm_error_fail_safe', $result['mode']);
        }
        config(['aiworkflow.intent_classifier' => ['provider_key' => 'test-provider', 'model_id' => 'test-model', 'timeout' => 7]]);
        $gateway->shouldReceive('executeStructured')->once()->withArgs(function (AiStructuredRequest $request): bool {
            $this->assertSame('test-provider', $request->providerKey);
            $this->assertSame('test-model', $request->modelId);
            $this->assertSame(7, $request->options['timeout']);
            $this->assertStringContainsString('ĐÃ có đơn', $request->messages[0]['content']);
            $this->assertStringContainsString('Đơn cũ DH-01', $request->messages[1]['content']);
            return true;
        })->andReturn(new AiStructuredResponse('{}', ['should_enter_workflow' => false, 'reason' => 'Hỏi đơn cũ']));
        $workflow = $this->workflow(['entry_mode' => 'buying_signal']);
        $result = $evaluator->evaluate($workflow, 1, new WorkflowDispatchInputDto('inbox_message', 'phase4', messageText: 'Đơn cũ của chị tới đâu rồi em',
            payload: ['has_confirmed_order' => true, 'conversation_history_compact' => 'Đơn cũ DH-01']));
        $this->assertFalse($result['allow']);
        $this->assertSame('llm_structured', $result['mode']);
    }

    /** INPUT: Không có. OUTPUT: Xác nhận thuần và thay đổi số/mô tả không chứa đổi/sửa. */
    public static function replies(): array
    {
        return [['Ok em', []], ['Chốt nhé', []], ['Duyệt mẫu này', []], ['Dạ đúng rồi em', []],
            ['500 cái thôi em', ['qty' => 500]], ['Cho nền trầm ấm sang hơn xíu', ['tone' => 'trầm ấm sang']],
            ['Cho nền trầm ấm hơn', ['tone' => 'trầm ấm']], ['Làm chữ thanh mảnh sang hơn xíu', ['tone' => 'thanh mảnh sang']]];
    }

    /** INPUT: Phản hồi và slot mới. OUTPUT: Node rẽ đúng cổng, merge slot và tăng brief đúng một lần. */
    #[DataProvider('replies')]
    public function test_agent_step_resumes_with_confirmation_or_slot_revision(string $message, array $changed): void
    {
        $gateway = Mockery::mock(CoreAiGatewayContract::class);
        $this->assertSame($changed === [], (new TechnicalNoiseFilter())->isPureShortConfirmation($message));
        if ($changed === []) {
            $gateway->shouldNotReceive('executeStructured');
        } else {
            $gateway->shouldReceive('executeStructured')->once()->withArgs(function (AiStructuredRequest $request): bool {
                $this->assertSame('workflow.agent_step_resume', $request->operation);
                $this->assertStringContainsString('thẩm mỹ/cảm xúc', $request->messages[0]['content']);
                return true;
            })->andReturn(new AiStructuredResponse('{}', ['has_slot_change' => true, 'updated_slots' => $changed,
                'revision_note' => 'Yêu cầu mới', 'branch' => 'confirm', 'confidence' => 0.99, 'reason' => 'Thay thông số']));
        }
        $interpolator = app(WorkflowStateInterpolator::class);
        $router = new AiRouterNodeExecutor($gateway, $interpolator);
        $runner = Mockery::mock(AgentStudioRunner::class);
        $runner->shouldNotReceive('runSync', 'resolveAgent', 'executePrepared');
        $executor = new AgentStepNodeExecutor($runner, $router, $interpolator,
            resumeClassifier: new AgentStepResumeClassifier($router, $gateway));
        $data = ['agent_source' => 'fixed', 'agent_code' => 'test.agent', 'wait_for_reply' => true,
            'watched_slots' => ['qty', 'tone'], 'invalidate_state_keys' => ['preview'], 'confirmation_context' => 'Duyệt mẫu',
            'response_routes' => [['key' => 'confirm', 'label' => 'Duyệt', 'keywords' => ['ok', 'chốt', 'duyệt', 'đúng']]]];
        $state = ['slots' => ['qty' => 1000, 'tone' => 'tươi sáng'], 'brief_version' => 1, 'preview' => 'cũ'];
        $result = $executor->execute(['id' => 'wait', 'data' => $data], $state, new WorkflowDispatchInputDto('inbox_message', 'phase4', messageText: $message),
            ['is_resuming_current_node' => true, 'wired_handles' => ['confirm', 'slot_changed']]);
        $this->assertSame($changed === [] ? 'confirm' : 'slot_changed', $result->nextHandle);
        $merged = app(WorkflowRunStateManager::class)->mergePatch($state, $result->statePatch);
        $this->assertSame(array_merge($state['slots'], $changed), $merged['slots']);
        $this->assertSame($changed === [] ? 1 : 2, $merged['brief_version']);
        if ($changed !== []) {
            $this->assertArrayNotHasKey('preview', $merged);
        }
    }

    /** INPUT: Container và constructor ba tham số cũ. OUTPUT: Singleton dùng chung, bỏ qua lượt không staff. */
    public function test_classifier_binding_and_empty_staff_turn(): void
    {
        $this->assertSame(app(WorkflowIntentClassifierService::class), app(WorkflowTurnClassifierContract::class));
        $bridge = $this->bridge();
        $this->assertSame('no_staff_directive', $bridge->classifyOwnerSummonTurn(['all' => collect()])['reason']);
        $this->assertFalse($bridge->isDirectOwnerOrderCommand(['all' => collect()]));
        $this->assertSame('continue_workflow', (new WorkflowIntentClassifierService())->classifyOwnerSummonDirective(' ')['decision']);
        $contract = Mockery::mock(WorkflowTurnClassifierContract::class);
        $contract->shouldReceive('classifyOwnerSummonDirective')->once()->andReturn(['decision' => 'direct_agent_takeover', 'reason' => 'Test DI']);
        $this->app->instance(WorkflowTurnClassifierContract::class, $contract);
        $this->assertTrue($bridge->isDirectOwnerOrderCommand($this->bundle('@Hoa lên đơn nháp ngay')));
        $gateway = Mockery::mock(CoreAiGatewayContract::class);
        $gateway->shouldReceive('executeStructured')->once()->andReturn(new AiStructuredResponse('{}', ['decision' => 'unknown', 'reason' => 'Sai enum']));
        $this->assertSame('continue_workflow', (new WorkflowIntentClassifierService($gateway))->classifyOwnerSummonDirective('@Hoa khoan lên đơn')['decision']);
    }

    /** INPUT: Mô tả mới và gateway lỗi mạng. OUTPUT: Lỗi được ném lại, không rẽ nhánh chấp thuận. */
    public function test_slot_check_propagates_failure_instead_of_accepting_revision(): void
    {
        $gateway = Mockery::mock(CoreAiGatewayContract::class);
        $error = AiGatewayException::network('Tạm mất mạng');
        $gateway->shouldReceive('executeStructured')->once()->andThrow($error);
        $router = new AiRouterNodeExecutor($gateway, app(WorkflowStateInterpolator::class));
        $classifier = new AgentStepResumeClassifier($router, $gateway);
        $this->expectExceptionObject($error);
        $classifier->classify('Nền trầm hơn', ['watched_slots' => ['tone']], ['slots' => ['tone' => 'tươi']], ['slot_changed']);
    }

    /** INPUT: Cấu hình Trigger. OUTPUT: Workflow đã publish; SIDE EFFECT: ghi SQLite test. */
    private function workflow(array $trigger = []): AiWorkflow
    {
        $owner = User::query()->create(['name' => 'Chủ test', 'email' => uniqid('intent_') . '@example.test', 'password' => 'fixture-only']);
        $service = app(AiWorkflowService::class);
        $workflow = $service->create(['code' => uniqid('intent_'), 'name' => 'Bao bì trà', 'description' => 'Cảm xúc thương hiệu',
            'module_scope' => 'omni_inbox', 'trigger_type' => 'inbox_message', 'graph_json' => ['nodes' => [
                ['id' => 'trigger', 'type' => 'trigger', 'data' => $trigger + ['trigger_type' => 'inbox_message']],
                ['id' => 'wait', 'type' => 'handoff_escalate', 'data' => ['mode' => 'approval', 'approval_message' => 'Đã nhận', 'timeout_seconds' => 3600]],
            ], 'edges' => [['id' => 'edge', 'source' => 'trigger', 'sourceHandle' => 'out', 'target' => 'wait']]]], $owner->id);
        $service->publish($workflow, $owner->id);
        return $workflow->fresh();
    }

    /** INPUT: Không có. OUTPUT: Workflow/kênh/hội thoại/run chờ có đồng hồ; SIDE EFFECT: ghi SQLite. */
    private function conversationRun(): array
    {
        $workflow = $this->workflow();
        $channel = InboxChannel::query()->create(['code' => uniqid('intent_'), 'platform' => 'zalo_personal', 'auth_type' => 'qr_session',
            'name' => 'Kênh test', 'status' => 'active', 'created_by' => $workflow->created_by, 'settings_json' => [
                'ai_workflow_id' => $workflow->id, 'ai_persona_name' => 'Hoa', 'group_reply_mode' => 'always', 'human_pause_minutes' => 30]]);
        $contact = InboxContact::query()->create(['inbox_channel_id' => $channel->id, 'platform' => 'zalo_personal', 'external_user_id' => uniqid('test_'), 'display_name' => 'Khách giả']);
        $conversation = InboxConversation::query()->create(['inbox_channel_id' => $channel->id, 'inbox_contact_id' => $contact->id,
            'thread_type' => 'group', 'status' => 'open', 'ai_mode' => 'ai_auto']);
        $run = AiWorkflowRun::query()->create(['workflow_id' => $workflow->id, 'workflow_version' => 1,
            'correlation_type' => 'inbox_conversation', 'correlation_id' => $conversation->id, 'status' => 'waiting_approval',
            'current_node_id' => 'wait', 'state_json' => [], 'timeout_at' => now()->addHour(), 'timeout_handle' => 'timeout', 'is_shadow' => false, 'is_sandbox' => false]);
        return [$workflow, $channel, $conversation, $run];
    }

    /** INPUT: Chỉ thị. OUTPUT: Cụm tin chứa staff và một tin khách không được phân loại thành lệnh. */
    private function bundle(string $text): array
    {
        return ['all' => collect([(object) ['id' => 1, 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'lên đơn ngay'],
            (object) ['id' => 2, 'direction' => 'outbound', 'sender_type' => 'staff', 'content' => $text, 'platform_payload_json' => ['sender_role' => 'owner']]])];
    }

    /** INPUT: Classifier tùy chọn. OUTPUT: Bridge dùng config thật, không gọi memory/typing ở các nhánh test. */
    private function bridge(?WorkflowTurnClassifierContract $classifier = null): WorkflowDispatchBridge
    {
        return new WorkflowDispatchBridge(app(OmniInboxConfigService::class), Mockery::mock(AgentMemoryAssembler::class),
            Mockery::mock(TypingIndicatorCoordinator::class), $classifier);
    }
}
