<?php

namespace Modules\AiWorkflow\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Mockery;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Services\AiWorkflowService;
use Modules\AiWorkflow\Services\Engine\WorkflowEntryGuardEvaluator;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredResponse;
use Modules\Identity\Models\User;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử Cổng lọc tín hiệu `Entry Guard` trên Trigger
 * Node (Task 2 — T01/T19: chào xã giao không ép mở Run, có tín hiệu mới vào).
 * =====================================================================
 */
class AiWorkflowEntryGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function makePublisher(): User
    {
        return User::query()->create([
            'name'     => 'Entry Guard Tester',
            'email'    => 'entry-guard-' . uniqid() . '@example.test',
            'password' => Hash::make('secret123'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $triggerData
     */
    protected function makePublishedWorkflowWithTrigger(string $code, array $triggerData): \Modules\AiWorkflow\Models\AiWorkflow
    {
        $user = $this->makePublisher();
        /** @var AiWorkflowService $service */
        $service = app(AiWorkflowService::class);

        $wf = $service->create([
            'code'         => $code,
            'name'         => 'Workflow Cổng vào ' . $code,
            'module_scope' => 'omni_inbox',
            'trigger_type' => 'inbox_message',
            'graph_json'   => [
                'nodes' => [
                    [
                        'id'   => 't1',
                        'type' => 'trigger',
                        'data' => array_merge(['trigger_type' => 'inbox_message'], $triggerData),
                    ],
                    [
                        'id'   => 'a1',
                        'type' => 'handoff_escalate',
                        'data' => [
                            'mode'             => 'approval',
                            'approval_message' => 'Đã tiếp nhận yêu cầu: {{ message }}',
                        ],
                    ],
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 't1', 'sourceHandle' => 'out', 'target' => 'a1'],
                ],
            ],
        ], $user->id);

        $service->publish($wf, $user->id);

        return $wf->fresh();
    }

    public function test_buying_signal_declines_greetings_with_zero_runs_and_enters_on_keywords_or_attachments(): void
    {
        $wf = $this->makePublishedWorkflowWithTrigger('wf_entry_buying_signal', [
            'entry_mode'             => WorkflowEntryGuardEvaluator::ENTRY_MODE_BUYING_SIGNAL,
            'allow_attachment_entry' => true,
            'ai_entry_fallback'      => false,
        ]);

        /** @var WorkflowDispatcherContract $dispatcher */
        $dispatcher = app(WorkflowDispatcherContract::class);

        // 1. Chào hỏi xã giao & hỏi giờ mở cửa -> từ chối mở Run (0 token, 0 bản ghi DB)
        foreach (['Alo em', 'Shop ơi', 'Shop mở cửa tới mấy giờ vậy ạ?', 'Dạ ok'] as $smalltalk) {
            $res = $dispatcher->dispatch(new WorkflowDispatchInputDto(
                triggerType: WorkflowDispatchInputDto::TRIGGER_INBOX_MESSAGE,
                correlationType: 'inbox_conversation',
                correlationId: 501,
                workflowId: $wf->id,
                messageText: $smalltalk,
            ));

            $this->assertSame('declined_entry_guard', $res['status'], "Phải từ chối mở Run với câu: {$smalltalk}");
            $this->assertNull($res['run_id']);
        }
        $this->assertDatabaseCount('ai_workflow_runs', 0);

        // 2. Khách gửi ảnh mẫu dù text ngắn -> mở Run ngay (attachment_fast_path)
        $imgRes = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: WorkflowDispatchInputDto::TRIGGER_INBOX_MESSAGE,
            correlationType: 'inbox_conversation',
            correlationId: 502,
            workflowId: $wf->id,
            messageText: 'Xem giúp chị',
            payload: ['has_customer_attachments' => true],
        ));

        $this->assertSame(WorkflowRunStatus::WaitingApproval->value, $imgRes['status']);
        $this->assertNotNull($imgRes['run_id']);

        // 3. Khách hỏi báo giá -> mở Run ngay (keyword_fast_path)
        $kwRes = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: WorkflowDispatchInputDto::TRIGGER_INBOX_MESSAGE,
            correlationType: 'inbox_conversation',
            correlationId: 501,
            workflowId: $wf->id,
            messageText: 'Báo giá giúp chị 500 tem tròn 5cm nhé',
        ));

        $this->assertSame(WorkflowRunStatus::WaitingApproval->value, $kwRes['status']);
        $this->assertNotNull($kwRes['run_id']);
        $this->assertSame(2, AiWorkflowRun::query()->count());

        // 4. Khi đã có phiên active, tin nhắn ngắn "Ok" vẫn resume phiên hiện tại (không bị Entry Guard chặn)
        $resumeRes = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: WorkflowDispatchInputDto::TRIGGER_INBOX_MESSAGE,
            correlationType: 'inbox_conversation',
            correlationId: 501,
            workflowId: $wf->id,
            messageText: 'Alo em',
            payload: ['approval_decision' => 'approved'],
        ));

        $this->assertSame(WorkflowRunStatus::Completed->value, $resumeRes['status']);
        $this->assertSame($kwRes['run_id'], $resumeRes['run_id']);
    }

    public function test_custom_buying_keywords_and_llm_fallback_work_as_configured(): void
    {
        $wf = $this->makePublishedWorkflowWithTrigger('wf_entry_llm_fallback', [
            'entry_mode'        => WorkflowEntryGuardEvaluator::ENTRY_MODE_BUYING_SIGNAL,
            'buying_keywords'   => ['hộp cứng', 'ép kim'],
            'ai_entry_fallback' => true,
        ]);

        // Mock CoreAiGatewayContract cho câu dài mơ hồ không khớp keyword
        $gatewayMock = Mockery::mock(CoreAiGatewayContract::class);
        $gatewayMock->shouldReceive('executeStructured')
            ->once()
            ->andReturn(new AiStructuredResponse(
                text: '{"should_enter_workflow":true,"reason":"Khách muốn làm bao bì ra mắt dòng trà mới"}',
                data: ['should_enter_workflow' => true, 'reason' => 'Khách muốn làm bao bì ra mắt dòng trà mới'],
            ));

        $evaluator = new WorkflowEntryGuardEvaluator(
            app(\Modules\Core\Contracts\WorkflowNodeRegistryContract::class),
            app(\Modules\AiWorkflow\Services\AiWorkflowVersionService::class),
            $gatewayMock,
        );

        // Khớp custom keyword -> 0 token (không gọi mock LLM)
        $kwDecision = $evaluator->evaluate($wf, 1, new WorkflowDispatchInputDto(
            triggerType: WorkflowDispatchInputDto::TRIGGER_INBOX_MESSAGE,
            correlationType: 'inbox_conversation',
            correlationId: 601,
            workflowId: $wf->id,
            messageText: 'Bên mình có làm hộp cứng cao cấp không?',
        ));
        $this->assertTrue($kwDecision['allow']);
        $this->assertSame('keyword_fast_path', $kwDecision['mode']);

        // Câu dài mơ hồ không chứa keyword -> gọi LLM fallback
        $llmDecision = $evaluator->evaluate($wf, 1, new WorkflowDispatchInputDto(
            triggerType: WorkflowDispatchInputDto::TRIGGER_INBOX_MESSAGE,
            correlationType: 'inbox_conversation',
            correlationId: 602,
            workflowId: $wf->id,
            messageText: 'Bên chị chuẩn bị ra mắt dòng trà thảo mộc mới nên cần tư vấn phương án đóng gói phù hợp',
        ));
        $this->assertTrue($llmDecision['allow']);
        $this->assertSame('llm_structured', $llmDecision['mode']);
    }
}
