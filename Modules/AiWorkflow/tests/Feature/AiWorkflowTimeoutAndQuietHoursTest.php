<?php

namespace Modules\AiWorkflow\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Mockery;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Registries\WorkflowChannelResponderRegistry;
use Modules\AiWorkflow\Services\AiWorkflowService;
use Modules\Core\Contracts\WorkflowChannelResponderContract;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Core\Services\QuietHoursCalculator;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Modules\CoreAi\DTOs\AiStructuredResponse;
use Tests\TestCase;

class AiWorkflowTimeoutAndQuietHoursTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_quiet_hours_calculator_shifts_night_and_early_morning_to_0805_and_preserves_daytime(): void
    {
        $calc = app(QuietHoursCalculator::class);
        $opts = [
            'enabled'      => true,
            'start'        => '22:00',
            'end'          => '08:00',
            'resume_after' => '08:05',
            'timezone'     => 'Asia/Ho_Chi_Minh',
        ];

        // Ban ngày 14:00 ICT + 2h = 16:00 ICT -> giữ nguyên.
        $dayUtc = Carbon::parse('2026-12-24 14:00:00', 'Asia/Ho_Chi_Minh')->utc();
        $resDay = $calc->scheduleAfterDelay($dayUtc, 7200, $opts);
        $this->assertSame('UTC', $resDay->timezoneName);
        $this->assertSame('2026-12-24 16:00:00', $resDay->copy()->setTimezone('Asia/Ho_Chi_Minh')->format('Y-m-d H:i:s'));

        // Đêm 21:30 ICT + 2h = 23:30 ICT -> dời sang 08:05 sáng hôm sau (25/12).
        $nightUtc = Carbon::parse('2026-12-24 21:30:00', 'Asia/Ho_Chi_Minh')->utc();
        $resNight = $calc->scheduleAfterDelay($nightUtc, 7200, $opts);
        $this->assertSame('2026-12-25 08:05:00', $resNight->copy()->setTimezone('Asia/Ho_Chi_Minh')->format('Y-m-d H:i:s'));

        // Rạng sáng 02:45 ICT -> dời sang 08:05 cùng ngày.
        $dawnUtc = Carbon::parse('2026-12-25 02:45:00', 'Asia/Ho_Chi_Minh')->utc();
        $resDawn = $calc->adjust($dawnUtc, $opts);
        $this->assertSame('2026-12-25 08:05:00', $resDawn->copy()->setTimezone('Asia/Ho_Chi_Minh')->format('Y-m-d H:i:s'));
    }

    public function test_timeout_followup_reminds_once_reparks_at_collect_brief_and_resumes_when_customer_replies(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-24 13:00:00', 'Asia/Ho_Chi_Minh')->utc());

        $sentLog = [];
        app(WorkflowChannelResponderRegistry::class)->register(new class($sentLog) implements WorkflowChannelResponderContract
        {
            public function __construct(private array &$sentLog) {}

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
                return ['ok' => true];
            }

            public function escalate(int $correlationId, string $reason, array $meta = []): void {}

            public function isPausedForHuman(int $correlationId): bool
            {
                return false;
            }
        });

        $gatewayMock = Mockery::mock(CoreAiGatewayContract::class);
        $turn = 0;
        $gatewayMock->shouldReceive('executeStructured')
            ->twice()
            ->andReturnUsing(function (AiStructuredRequest $req) use (&$turn): AiStructuredResponse {
                $turn++;
                if ($turn === 1) {
                    $payload = [
                        'extracted_slots' => ['qty' => 500],
                        'intent'          => 'provide_info',
                        'reply_text'      => 'Dạ anh/chị dán lên đâu và cỡ mấy cm ạ?',
                    ];
                } else {
                    $payload = [
                        'extracted_slots' => ['surface' => 'ly trà sữa', 'size' => '6x6cm'],
                        'intent'          => 'provide_info',
                        'reply_text'      => '',
                    ];
                }

                return new AiStructuredResponse(json_encode($payload, JSON_UNESCAPED_UNICODE), $payload);
            });
        $this->app->instance(CoreAiGatewayContract::class, $gatewayMock);

        /** @var AiWorkflowService $service */
        $service = app(AiWorkflowService::class);
        $workflow = $service->create([
            'code'         => 'wf_timeout_once_test',
            'name'         => 'Test nhắc khách 1 lần khi thiếu thông số',
            'module_scope' => 'omni_inbox',
            'trigger_type' => 'inbox_message',
            'graph_json'   => [
                'nodes' => [
                    ['id' => 'n1_trigger', 'type' => 'trigger', 'data' => []],
                    [
                        'id'   => 'n2_collect',
                        'type' => 'collect_brief',
                        'data' => [
                            'timeout_seconds' => 7200,
                            'slots'           => [
                                ['key' => 'surface', 'label' => 'Bề mặt dán', 'required' => true],
                                ['key' => 'size', 'label' => 'Kích thước', 'required' => true],
                                ['key' => 'qty', 'label' => 'Số lượng', 'type' => 'integer', 'required' => true],
                            ],
                        ],
                    ],
                    [
                        'id'   => 'n3_followup',
                        'type' => 'followup_wait',
                        'data' => [
                            'max_reminders' => 1,
                            'delivery_mode' => 'auto_send',
                            'use_llm'       => false,
                        ],
                    ],
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 'n1_trigger', 'sourceHandle' => 'out', 'target' => 'n2_collect'],
                    ['id' => 'e2', 'source' => 'n2_collect', 'sourceHandle' => 'timeout', 'target' => 'n3_followup'],
                ],
            ],
        ]);
        $service->publish($workflow);

        /** @var WorkflowDispatcherContract $dispatcher */
        $dispatcher = app(WorkflowDispatcherContract::class);

        // 13:00 ICT: Khách nhắn "In 500 tem" -> dừng ở `n2_collect`, hẹn timeout 15:00 ICT.
        $res1 = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: 'inbox_message',
            correlationType: 'inbox_conversation',
            correlationId: 701,
            workflowId: $workflow->id,
            messageText: 'In 500 tem giá sao shop?',
        ));
        $this->assertSame('n2_collect', $res1['current_node_id']);
        $this->assertCount(1, $sentLog);

        // 15:01 ICT (quá 2 tiếng): Cron quét và nhắc đúng 1 lần theo nhãn trường thiếu, neo trả về `n2_collect`!
        Carbon::setTestNow(Carbon::parse('2026-12-24 15:01:00', 'Asia/Ho_Chi_Minh')->utc());
        Artisan::call('ai-workflow:process-timeouts', ['--sync' => true]);

        $this->assertCount(2, $sentLog);
        $this->assertStringContainsString('bề mặt dán và kích thước', $sentLog[1]['text']);

        $runAfterRemind = AiWorkflowRun::query()->findOrFail($res1['run_id']);
        $this->assertSame(WorkflowRunStatus::WaitingInput->value, $runAfterRemind->status);
        $this->assertSame('n2_collect', $runAfterRemind->current_node_id);
        $this->assertSame(1, $runAfterRemind->reminder_count);
        $this->assertNull($runAfterRemind->timeout_at); // Đã đủ max_reminders=1 -> tắt hẹn giờ tiếp theo!

        // 17:30 ICT: Cron chạy tiếp -> KHÔNG spam lần 2.
        Carbon::setTestNow(Carbon::parse('2026-12-24 17:30:00', 'Asia/Ho_Chi_Minh')->utc());
        Artisan::call('ai-workflow:process-timeouts', ['--sync' => true]);
        $this->assertCount(2, $sentLog);

        // 17:40 ICT: Khách trả lời nốt "Dán ly trà sữa, cỡ 6x6cm" -> bắt tiếp từ `n2_collect` và hoàn thành!
        $res2 = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: 'inbox_message',
            correlationType: 'inbox_conversation',
            correlationId: 701,
            workflowId: $workflow->id,
            messageText: 'Dán ly trà sữa, cỡ 6x6cm nha em',
        ));
        $this->assertSame(WorkflowRunStatus::Completed->value, $res2['status']);
        $this->assertSame(['qty' => 500, 'surface' => 'ly trà sữa', 'size' => '6x6cm'], $res2['state']['slots']);
    }

    public function test_early_reply_cancels_timer_night_quiet_hours_defers_draft_and_human_pause_skips(): void
    {
        $draftLog = [];
        $pausedConversations = [];

        app(WorkflowChannelResponderRegistry::class)->register(new class($draftLog, $pausedConversations) implements WorkflowChannelResponderContract
        {
            public function __construct(
                private array &$draftLog,
                private array &$pausedConversations,
            ) {}

            public function channelType(): string
            {
                return 'inbox_conversation';
            }

            public function sendReply(int $correlationId, string $text, array $attachments = [], array $meta = []): array
            {
                return ['ok' => true];
            }

            public function saveDraftForApproval(int $correlationId, string $text, array $attachments = [], array $meta = []): array
            {
                $this->draftLog[] = compact('correlationId', 'text');

                return ['ok' => true];
            }

            public function escalate(int $correlationId, string $reason, array $meta = []): void {}

            public function isPausedForHuman(int $correlationId): bool
            {
                return in_array($correlationId, $this->pausedConversations, true);
            }
        });

        $gatewayMock = Mockery::mock(CoreAiGatewayContract::class);
        $gatewayMock->shouldReceive('executeStructured')->andReturnUsing(function (AiStructuredRequest $req): AiStructuredResponse {
            $userMsg = $req->messages[1]['content'] ?? '';
            if (str_contains($userMsg, '500 ly')) {
                $payload = ['extracted_slots' => ['qty' => 500], 'intent' => 'provide_info', 'reply_text' => 'ok'];
            } else {
                $payload = ['extracted_slots' => [], 'intent' => 'provide_info', 'reply_text' => 'Cho em xin số lượng ạ?'];
            }

            return new AiStructuredResponse(json_encode($payload, JSON_UNESCAPED_UNICODE), $payload);
        });
        $this->app->instance(CoreAiGatewayContract::class, $gatewayMock);

        /** @var AiWorkflowService $service */
        $service = app(AiWorkflowService::class);
        $workflow = $service->create([
            'code'         => 'wf_quiet_and_human_guard',
            'name'         => 'Test Quiet Hours & Human Guard',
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
                            'slots'           => [['key' => 'qty', 'label' => 'Số lượng', 'type' => 'integer', 'required' => true]],
                        ],
                    ],
                    [
                        'id'   => 'f1',
                        'type' => 'followup_wait',
                        'data' => [
                            'max_reminders' => 1,
                            'delivery_mode' => 'draft_for_approval',
                        ],
                    ],
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 't1', 'sourceHandle' => 'out', 'target' => 'c1'],
                    ['id' => 'e2', 'source' => 'c1', 'sourceHandle' => 'timeout', 'target' => 'f1'],
                ],
            ],
        ]);
        $service->publish($workflow);

        /** @var WorkflowDispatcherContract $dispatcher */
        $dispatcher = app(WorkflowDispatcherContract::class);

        // --- A. Khách trả lời sớm ở phút 50 -> Hủy đồng hồ hẹn giờ sạch sẽ ---
        Carbon::setTestNow(Carbon::parse('2026-12-24 10:00:00', 'Asia/Ho_Chi_Minh')->utc());
        $early = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: 'inbox_message',
            correlationType: 'inbox_conversation',
            correlationId: 801,
            workflowId: $workflow->id,
            messageText: 'Cho hỏi giá in ly',
        ));
        $this->assertNotNull(AiWorkflowRun::query()->findOrFail($early['run_id'])->timeout_at);

        Carbon::setTestNow(Carbon::parse('2026-12-24 10:50:00', 'Asia/Ho_Chi_Minh')->utc());
        $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: 'inbox_message',
            correlationType: 'inbox_conversation',
            correlationId: 801,
            workflowId: $workflow->id,
            messageText: 'Mình in 500 ly nhé',
        ));
        $this->assertNull(AiWorkflowRun::query()->findOrFail($early['run_id'])->timeout_at);

        // --- B. Khách hỏi lúc 21:30 tối (+2h = 23:30 đêm) -> Tự dời sang 08:05 sáng hôm sau & tạo bản nháp chờ duyệt ---
        Carbon::setTestNow(Carbon::parse('2026-12-24 21:30:00', 'Asia/Ho_Chi_Minh')->utc());
        $night = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: 'inbox_message',
            correlationType: 'inbox_conversation',
            correlationId: 802,
            workflowId: $workflow->id,
            messageText: 'Tư vấn in ly giúp chị',
        ));

        $nightRun = AiWorkflowRun::query()->findOrFail($night['run_id']);
        $this->assertSame(
            '2026-12-25 08:05:00',
            $nightRun->timeout_at->copy()->setTimezone('Asia/Ho_Chi_Minh')->format('Y-m-d H:i:s'),
        );

        // Lúc 23:45 đêm chạy Cron -> KHÔNG làm phiền khách!
        Carbon::setTestNow(Carbon::parse('2026-12-24 23:45:00', 'Asia/Ho_Chi_Minh')->utc());
        Artisan::call('ai-workflow:process-timeouts', ['--sync' => true]);
        $this->assertCount(0, $draftLog);

        // Sáng hôm sau 08:06 -> Kích hoạt lưu bản nháp `draft_for_approval`!
        Carbon::setTestNow(Carbon::parse('2026-12-25 08:06:00', 'Asia/Ho_Chi_Minh')->utc());
        Artisan::call('ai-workflow:process-timeouts', ['--sync' => true]);
        $this->assertCount(1, $draftLog);
        $this->assertSame(802, $draftLog[0]['correlationId']);

        // --- C. Nhân viên vào chat tay (`isPausedForHuman = true`) -> Không bắn nhắc chồng lên nhân viên ---
        Carbon::setTestNow(Carbon::parse('2026-12-25 10:00:00', 'Asia/Ho_Chi_Minh')->utc());
        $humanTakeover = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: 'inbox_message',
            correlationType: 'inbox_conversation',
            correlationId: 803,
            workflowId: $workflow->id,
            messageText: 'Alo shop',
        ));
        $pausedConversations[] = 803;

        Carbon::setTestNow(Carbon::parse('2026-12-25 12:05:00', 'Asia/Ho_Chi_Minh')->utc());
        Artisan::call('ai-workflow:process-timeouts', ['--sync' => true]);

        $this->assertCount(1, $draftLog); // Vẫn là 1 của conv #802, conv #803 không bị bắn nhắc!
        $this->assertNull(AiWorkflowRun::query()->findOrFail($humanTakeover['run_id'])->timeout_at);
    }
}
