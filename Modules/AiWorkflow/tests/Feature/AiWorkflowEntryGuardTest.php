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
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Modules\CoreAi\DTOs\AiStructuredResponse;
use Modules\Identity\Models\User;
use RuntimeException;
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

    public function test_confirmed_order_blocks_old_order_questions_and_attachments_but_allows_additional_order_and_owner_summon(): void
    {
        $wf = $this->makePublishedWorkflowWithTrigger('wf_entry_confirmed_order', [
            'entry_mode'             => WorkflowEntryGuardEvaluator::ENTRY_MODE_BUYING_SIGNAL,
            'allow_attachment_entry' => true,
            'ai_entry_fallback'      => false,
        ]);

        /** @var WorkflowDispatcherContract $dispatcher */
        $dispatcher = app(WorkflowDispatcherContract::class);

        $declinedTurns = [
            ['text' => 'decal của mình xong chưa em', 'payload' => ['has_confirmed_order' => true]],
            ['text' => 'cho mình xin lại file thiết kế', 'payload' => ['has_confirmed_order' => true]],
            ['text' => 'Em gửi ảnh chuyển khoản nhé', 'payload' => ['has_confirmed_order' => true, 'has_customer_attachments' => true]],
            ['text' => '', 'payload' => ['has_confirmed_order' => true, 'has_customer_attachments' => true]],
            ['text' => 'chị không đặt thêm đâu nha em', 'payload' => ['has_confirmed_order' => true]],
        ];

        foreach ($declinedTurns as $idx => $turn) {
            $res = $dispatcher->dispatch(new WorkflowDispatchInputDto(
                triggerType: WorkflowDispatchInputDto::TRIGGER_INBOX_MESSAGE,
                correlationType: 'inbox_conversation',
                correlationId: 700 + $idx,
                workflowId: $wf->id,
                messageText: $turn['text'],
                payload: $turn['payload'],
            ));

            $this->assertSame('declined_entry_guard', $res['status'], "Phải từ chối ở lượt #{$idx}: {$turn['text']}");
            $this->assertNull($res['run_id']);
        }
        $this->assertDatabaseCount('ai_workflow_runs', 0);

        // Khách nói rõ muốn đặt thêm đơn -> mở phiên mới (và không lưu has_confirmed_order vào trigger_payload)
        $additionalRes = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: WorkflowDispatchInputDto::TRIGGER_INBOX_MESSAGE,
            correlationType: 'inbox_conversation',
            correlationId: 710,
            workflowId: $wf->id,
            messageText: 'chị muốn đặt thêm 500 tem decal',
            payload: ['has_confirmed_order' => true],
        ));

        $this->assertSame(WorkflowRunStatus::WaitingApproval->value, $additionalRes['status']);
        $this->assertNotNull($additionalRes['run_id']);
        $createdRun = AiWorkflowRun::query()->findOrFail($additionalRes['run_id']);
        $this->assertArrayNotHasKey('has_confirmed_order', $createdRun->state_json['trigger_payload'] ?? []);

        // Cùng câu "decal của mình xong chưa em" nhưng không có cờ has_confirmed_order -> vẫn mở như cũ
        $withoutFlagRes = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: WorkflowDispatchInputDto::TRIGGER_INBOX_MESSAGE,
            correlationType: 'inbox_conversation',
            correlationId: 711,
            workflowId: $wf->id,
            messageText: 'decal của mình xong chưa em',
        ));

        $this->assertSame(WorkflowRunStatus::WaitingApproval->value, $withoutFlagRes['status']);
        $this->assertNotNull($withoutFlagRes['run_id']);

        // Cùng câu "decal của mình xong chưa em" khi có has_confirmed_order nhưng là chủ shop gọi (is_owner_summon) -> vẫn mở như cũ
        $ownerSummonRes = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: WorkflowDispatchInputDto::TRIGGER_INBOX_MESSAGE,
            correlationType: 'inbox_conversation',
            correlationId: 712,
            workflowId: $wf->id,
            messageText: 'decal của mình xong chưa em',
            payload: [
                'has_confirmed_order' => true,
                'is_owner_summon'     => true,
            ],
        ));

        $this->assertSame(WorkflowRunStatus::WaitingApproval->value, $ownerSummonRes['status']);
        $this->assertNotNull($ownerSummonRes['run_id']);
    }

    public function test_confirmed_order_ai_entry_fallback_passes_history_and_fails_safe_on_error(): void
    {
        /** @var ?AiStructuredRequest $capturedRequest */
        $capturedRequest = null;

        $gatewayMock = Mockery::mock(CoreAiGatewayContract::class);
        $gatewayMock->shouldReceive('executeStructured')
            ->once()
            ->withArgs(function (AiStructuredRequest $request) use (&$capturedRequest): bool {
                $capturedRequest = $request;

                return true;
            })
            ->andReturn(new AiStructuredResponse(
                text: '{"should_enter_workflow":true,"reason":"Khách hỏi giá cho sản phẩm hộp giấy mới"}',
                data: ['should_enter_workflow' => true, 'reason' => 'Khách hỏi giá cho sản phẩm hộp giấy mới'],
            ));
        $gatewayMock->shouldReceive('executeStructured')
            ->once()
            ->andThrow(new RuntimeException('AI gateway unavailable'));

        $this->app->instance(CoreAiGatewayContract::class, $gatewayMock);
        $this->app->forgetInstance(WorkflowEntryGuardEvaluator::class);
        $this->app->forgetInstance(WorkflowDispatcherContract::class);

        $wf = $this->makePublishedWorkflowWithTrigger('wf_entry_confirmed_llm', [
            'entry_mode'             => WorkflowEntryGuardEvaluator::ENTRY_MODE_BUYING_SIGNAL,
            'allow_attachment_entry' => true,
            'ai_entry_fallback'      => true,
        ]);

        /** @var WorkflowDispatcherContract $dispatcher */
        $dispatcher = app(WorkflowDispatcherContract::class);

        $historyCompact = "[Khách]: Chốt in 1000 tem decal sữa nhé\n[Shop]: Dạ đơn DH-2026-88 của chị đã được xác nhận ạ.";
        $latestMessage = 'Bên em có làm hộp giấy đựng bánh trung thu số lượng 300 hộp không?';

        // 1. Gateway giả trả true -> mở phiên và prompt có chứa đoạn lịch sử tham khảo đặt trước tin mới nhất
        $allowRes = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: WorkflowDispatchInputDto::TRIGGER_INBOX_MESSAGE,
            correlationType: 'inbox_conversation',
            correlationId: 720,
            workflowId: $wf->id,
            messageText: $latestMessage,
            payload: [
                'has_confirmed_order'          => true,
                'conversation_history_compact' => $historyCompact,
            ],
        ));

        $this->assertSame(WorkflowRunStatus::WaitingApproval->value, $allowRes['status']);
        $this->assertNotNull($allowRes['run_id']);
        $this->assertNotNull($capturedRequest);
        $this->assertSame('workflow.entry_guard', $capturedRequest->operation);

        $userPrompt = (string) ($capturedRequest->messages[1]['content'] ?? '');
        $this->assertStringContainsString('DH-2026-88', $userPrompt);
        $this->assertStringContainsString($latestMessage, $userPrompt);
        $this->assertLessThan(
            strpos($userPrompt, $latestMessage),
            strpos($userPrompt, 'DH-2026-88'),
        );

        // 2. Gateway ném lỗi -> từ chối an toàn
        $errorRes = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: WorkflowDispatchInputDto::TRIGGER_INBOX_MESSAGE,
            correlationType: 'inbox_conversation',
            correlationId: 721,
            workflowId: $wf->id,
            messageText: 'Bên em còn nhận làm túi giấy kraft kích thước lớn không shop?',
            payload: [
                'has_confirmed_order'          => true,
                'conversation_history_compact' => $historyCompact,
            ],
        ));

        $this->assertSame('declined_entry_guard', $errorRes['status']);
        $this->assertNull($errorRes['run_id']);
        $this->assertSame(1, AiWorkflowRun::query()->count());
    }
}
