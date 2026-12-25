<?php

namespace Modules\AiWorkflow\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Registries\WorkflowChannelResponderRegistry;
use Modules\AiWorkflow\Services\AiWorkflowService;
use Modules\AiWorkflow\Services\Engine\WorkflowRunStateManager;
use Modules\AiWorkflow\Services\Nodes\FollowupWaitNodeExecutor;
use Modules\AiWorkflow\Services\Nodes\Support\BriefSlotGate;
use Modules\Core\Contracts\WorkflowChannelResponderContract;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Modules\CoreAi\DTOs\AiStructuredResponse;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử Task 3 —
 * 1. `BriefSlotGate` 0-token ép kiểu `number` (1k/1.5k/500 cái/min_value),
 *    `phone` VN, `enum`, và xác nhận slot `inferred` (`require_explicit_confirm`).
 * 2. `CollectBrief` hiểu ý định `defer_or_opt_out` (T08/T17): bật
 *    `followup_opted_out = true`, xóa `timeout_at`, rẽ `deferred` hoặc ngủ yên.
 * 3. `FollowupWait` tôn trọng tuyệt đối `followup_opted_out = true` (0 spam).
 * =====================================================================
 */
class AiWorkflowCollectBriefAndOptOutTest extends TestCase
{
    use RefreshDatabase;

    public function test_brief_slot_gate_coerces_vietnamese_numbers_phones_enums_and_inferred_confirm(): void
    {
        $gate = app(BriefSlotGate::class);
        $specs = $gate->normalizeSlotSpecs([
            ['key' => 'qty', 'label' => 'Số lượng', 'type' => 'number', 'required' => true, 'min_value' => 100],
            ['key' => 'phone', 'label' => 'Số điện thoại', 'type' => 'phone', 'required' => true],
            ['key' => 'shape', 'label' => 'Hình dáng', 'type' => 'enum', 'enum' => ['Tròn', 'Vuông', 'Chữ nhật'], 'required' => true, 'require_explicit_confirm' => true],
        ]);

        // 1. Từ chối rác / số dưới min_value / SĐT sai / enum sai
        [$mergedBad, $appliedBad] = $gate->mergeExtractedSlots($specs, [], [
            'qty'   => 'nhiều lắm',
            'phone' => '0909',
            'shape' => 'lục giác',
        ]);
        $this->assertSame([], $appliedBad);
        $this->assertSame(['qty', 'phone', 'shape'], $gate->computeMissingRequiredKeys($specs, $mergedBad));

        [$mergedBelowMin] = $gate->mergeExtractedSlots($specs, [], ['qty' => 50]);
        $this->assertArrayNotHasKey('qty', $mergedBelowMin);

        // 2. Chấp nhận số viết tắt VN ("1.5k"), SĐT có "+84", enum không phân biệt hoa thường
        [$mergedOk, $appliedOk] = $gate->mergeExtractedSlots($specs, [], [
            'qty'   => '1.5k',
            'phone' => '+84 909-123-456',
            'shape' => 'tròn',
        ]);
        $this->assertSame(1500, $appliedOk['qty']);
        $this->assertSame('0909123456', $appliedOk['phone']);
        $this->assertSame('Tròn', $appliedOk['shape']);

        // 3. Nếu `shape` bật `require_explicit_confirm` nhưng mới là `inferred` -> vẫn giữ trong danh sách thiếu để xác nhận lại!
        $inferredMeta = ['shape' => ['status' => WorkflowRunStateManager::SLOT_STATUS_INFERRED]];
        $this->assertSame(['shape'], $gate->computeMissingRequiredKeys($specs, $mergedOk, $inferredMeta));
        $this->assertSame(['shape'], $gate->computeUnconfirmedInferredKeys($specs, $mergedOk, $inferredMeta));

        $confirmedMeta = ['shape' => ['status' => WorkflowRunStateManager::SLOT_STATUS_CONFIRMED]];
        $this->assertSame([], $gate->computeMissingRequiredKeys($specs, $mergedOk, $confirmedMeta));
    }

    public function test_collect_brief_handles_defer_opt_out_silences_followup_and_resumes_when_customer_returns(): void
    {
        $sentLog = [];
        app(WorkflowChannelResponderRegistry::class)->register(new class($sentLog) implements WorkflowChannelResponderContract
        {
            public function __construct(private array &$sentLog) {}

            public function channelType(): string { return 'inbox_conversation'; }

            public function sendReply(int $correlationId, string $text, array $attachments = [], array $meta = []): array
            {
                $this->sentLog[] = compact('correlationId', 'text');

                return ['ok' => true, 'status' => 'auto_sent'];
            }

            public function saveDraftForApproval(int $correlationId, string $text, array $attachments = [], array $meta = []): array
            {
                return ['ok' => true, 'status' => 'draft_saved'];
            }

            public function escalate(int $correlationId, string $reason, array $meta = []): void {}

            public function isPausedForHuman(int $correlationId): bool { return false; }
        });

        $turn = 0;
        $gatewayMock = Mockery::mock(CoreAiGatewayContract::class);
        $gatewayMock->shouldReceive('executeStructured')
            ->times(3)
            ->andReturnUsing(function (AiStructuredRequest $req) use (&$turn): AiStructuredResponse {
                $turn++;
                if ($turn === 1) {
                    $payload = [
                        'extracted_slots' => ['qty' => '1k'],
                        'inferred_slots'  => [],
                        'intent'          => 'provide_info',
                        'reply_text'      => 'Dạ chị muốn làm kích thước mấy cm ạ?',
                    ];
                } elseif ($turn === 2) {
                    // T17: Dù LLM trả nhầm provide_info khi khách nhắn "Đừng nhắn nữa", PHP Gate vẫn bắt cứng defer_or_opt_out!
                    $payload = [
                        'extracted_slots' => [],
                        'inferred_slots'  => [],
                        'intent'          => 'provide_info',
                        'reply_text'      => 'Dạ vâng, em không làm phiền chị nữa ạ.',
                    ];
                } else {
                    $payload = [
                        'extracted_slots' => ['size' => '6cm'],
                        'inferred_slots'  => [],
                        'intent'          => 'provide_info',
                        'reply_text'      => '',
                    ];
                }

                return new AiStructuredResponse((string) json_encode($payload, JSON_UNESCAPED_UNICODE), $payload);
            });
        $this->app->instance(CoreAiGatewayContract::class, $gatewayMock);

        /** @var AiWorkflowService $service */
        $service = app(AiWorkflowService::class);
        $wf = $service->create([
            'code'         => 'wf_task3_opt_out_test',
            'name'         => 'Test CollectBrief Opt-out',
            'module_scope' => 'omni_inbox',
            'trigger_type' => 'inbox_message',
            'graph_json'   => [
                'nodes' => [
                    ['id' => 't1', 'type' => 'trigger', 'data' => []],
                    [
                        'id'   => 'c1',
                        'type' => 'collect_brief',
                        'data' => [
                            'timeout_seconds' => 7200,
                            'slots'           => [
                                ['key' => 'qty', 'label' => 'Số lượng', 'type' => 'number', 'required' => true, 'min_value' => 100],
                                ['key' => 'size', 'label' => 'Kích thước', 'type' => 'string', 'required' => true],
                            ],
                        ],
                    ],
                    [
                        'id'   => 'f1',
                        'type' => 'followup_wait',
                        'data' => ['max_reminders' => 2, 'use_llm' => false],
                    ],
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 't1', 'sourceHandle' => 'out', 'target' => 'c1'],
                    ['id' => 'e2', 'source' => 'c1', 'sourceHandle' => 'timeout', 'target' => 'f1'],
                ],
            ],
        ]);
        $service->publish($wf);

        /** @var WorkflowDispatcherContract $dispatcher */
        $dispatcher = app(WorkflowDispatcherContract::class);

        // Lượt 1: khách báo "1k tem" -> ép số thành 1000, neo chờ size với timeout_at != null
        $r1 = $dispatcher->dispatch(new WorkflowDispatchInputDto('inbox_message', 'inbox_conversation', 801, $wf->id, messageText: 'Báo giá 1k tem nhé'));
        $run = AiWorkflowRun::query()->findOrFail((int) $r1['run_id']);
        $this->assertSame(1000, $run->state_json['slots']['qty']);
        $this->assertNotNull($run->timeout_at);
        $this->assertFalse($run->state_json['followup_opted_out']);

        // Lượt 2: khách nhắn "Đừng nhắn nữa nha em" -> followup_opted_out = true, timeout_at bị xóa sạch = null!
        $r2 = $dispatcher->dispatch(new WorkflowDispatchInputDto('inbox_message', 'inbox_conversation', 801, $wf->id, messageText: 'Đừng nhắn nữa nha em, khi nào cần chị tự nhắn'));
        $run->refresh();
        $this->assertSame(WorkflowRunStatus::WaitingInput->value, $r2['status']);
        $this->assertTrue($run->state_json['followup_opted_out']);
        $this->assertNull($run->timeout_at);

        // Kiểm chứng FollowupWaitNodeExecutor trực tiếp: nếu bị kích hoạt nhầm trên state opted-out -> KHÔNG gửi tin nhắc!
        /** @var FollowupWaitNodeExecutor $followupExec */
        $followupExec = app(FollowupWaitNodeExecutor::class);
        $followupRes = $followupExec->execute(
            node: ['id' => 'f1', 'type' => 'followup_wait', 'data' => ['max_reminders' => 2]],
            state: $run->state_json,
            input: new WorkflowDispatchInputDto('timeout', 'inbox_conversation', 801, $wf->id),
            context: ['origin_node_id' => 'c1', 'reminder_count' => 0],
        );
        $this->assertSame('skipped_followup_opted_out', $followupRes->output['action']);
        $this->assertNull($followupRes->replyText);
        $this->assertNull($followupRes->timeoutSeconds);

        // Lượt 3: Hôm sau khách chủ động nhắn lại "Chị làm size 6cm nhé" -> tự gỡ followup_opted_out = false & hoàn thành!
        $r3 = $dispatcher->dispatch(new WorkflowDispatchInputDto('inbox_message', 'inbox_conversation', 801, $wf->id, messageText: 'Chị làm size 6cm nhé'));
        $this->assertSame(WorkflowRunStatus::Completed->value, $r3['status']);
        $this->assertFalse($r3['state']['followup_opted_out']);
        $this->assertSame(['qty' => 1000, 'size' => '6cm'], $r3['state']['slots']);
    }

    public function test_collect_brief_routes_to_deferred_handle_when_wired(): void
    {
        $gatewayMock = Mockery::mock(CoreAiGatewayContract::class);
        $gatewayMock->shouldReceive('executeStructured')
            ->once()
            ->andReturn(new AiStructuredResponse(
                '{}',
                [
                    'extracted_slots' => [],
                    'inferred_slots'  => [],
                    'intent'          => 'defer_or_opt_out',
                    'reply_text'      => 'Dạ chị cứ trao đổi với sếp rồi báo em nhé!',
                ],
            ));
        $this->app->instance(CoreAiGatewayContract::class, $gatewayMock);

        /** @var AiWorkflowService $service */
        $service = app(AiWorkflowService::class);
        $wf = $service->create([
            'code'         => 'wf_task3_deferred_handle',
            'name'         => 'Test cổng deferred',
            'module_scope' => 'omni_inbox',
            'trigger_type' => 'inbox_message',
            'graph_json'   => [
                'nodes' => [
                    ['id' => 't1', 'type' => 'trigger', 'data' => []],
                    [
                        'id'   => 'c1',
                        'type' => 'collect_brief',
                        'data' => [
                            'slots' => [['key' => 'qty', 'label' => 'Số lượng', 'type' => 'number', 'required' => true]],
                        ],
                    ],
                    [
                        'id'   => 'h_defer',
                        'type' => 'handoff_escalate',
                        'data' => ['mode' => 'escalate', 'reason' => 'Khách xin suy nghĩ thêm'],
                    ],
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 't1', 'sourceHandle' => 'out', 'target' => 'c1'],
                    ['id' => 'e2', 'source' => 'c1', 'sourceHandle' => 'deferred', 'target' => 'h_defer'],
                ],
            ],
        ]);
        $service->publish($wf);

        $res = app(WorkflowDispatcherContract::class)->dispatch(new WorkflowDispatchInputDto(
            triggerType: 'inbox_message',
            correlationType: 'inbox_conversation',
            correlationId: 802,
            workflowId: $wf->id,
            messageText: 'Để chị hỏi lại sếp đã nha',
        ));

        $this->assertSame(WorkflowRunStatus::Escalated->value, $res['status']);
        $this->assertSame('h_defer', $res['current_node_id']);
        $this->assertTrue($res['state']['followup_opted_out']);
    }
}
