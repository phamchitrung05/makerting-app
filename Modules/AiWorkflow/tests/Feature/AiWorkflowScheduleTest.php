<?php

namespace Modules\AiWorkflow\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Modules\AiAgentStudio\Ai\Presets\CentralAssistantPreset;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\DTOs\AgentRunResultDto;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentExecution;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\AiWorkflow\Enums\WorkflowScheduleSlotStatus as Slot;
use Modules\AiWorkflow\Jobs\RunScheduledWorkflowJob;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Models\AiWorkflowScheduleSlot;
use Modules\AiWorkflow\Services\AiWorkflowService;
use Modules\AiWorkflow\Services\Nodes\Support\ReadOnlyToolPolicy;
use Modules\AiWorkflow\Services\Schedule\ScheduledWorkflowExecutor;
use Modules\AiWorkflow\Services\Schedule\WorkflowScheduleCalculator;
use Modules\AiWorkflow\Services\Schedule\WorkflowScheduleConfig;
use Modules\AiWorkflow\Services\Schedule\WorkflowScheduleDispatcher;
use Modules\Core\Contracts\OwnerRoomMessengerContract;
use Modules\Core\Contracts\SystemWorkflowRegistryContract;
use Modules\Core\Contracts\WorkflowChannelResponderRegistryContract;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\Identity\Models\User;
use Modules\OmniInbox\Services\Executive\ExecutiveRoomWorkflowResponder;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử quy trình chạy theo lịch: tính giờ, giữ chỗ lượt,
 * chạy bù, thử lại, báo lỗi và gửi vào phòng Điều hành.
 * =====================================================================
 */
class AiWorkflowScheduleTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{room: int, text: string}> Tin đã gửi vào phòng giả. */
    private array $roomMessages = [];

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** CHỨC NĂNG: Đặt đồng hồ theo giờ Việt Nam. */
    private function atVn(string $time): void
    {
        Carbon::setTestNow(Carbon::parse($time, 'Asia/Ho_Chi_Minh')->utc());
    }

    /**
     * CHỨC NĂNG: Tạo và xuất bản quy trình theo lịch.
     *
     * @param  array<string, mixed>  $schedule
     * @param  list<array<string, mixed>>  $extraNodes
     */
    private function makeWorkflow(array $schedule = ['frequency' => 'daily', 'time' => '10:00'], array $extraNodes = [], ?int $roomId = null, string $name = 'Báo nợ'): AiWorkflow
    {
        $nodes = [['id' => 'start', 'type' => 'trigger', 'data' => ['trigger_type' => 'schedule_cron', 'schedule' => $schedule, 'room_id' => $roomId]]];
        $edges = [];
        $previous = 'start';
        foreach ($extraNodes as $node) {
            $nodes[] = $node;
            $edges[] = ['id' => 'e_' . $node['id'], 'source' => $previous, 'target' => $node['id']];
            $previous = $node['id'];
        }

        $service = app(AiWorkflowService::class);
        $workflow = $service->create([
            'name'         => $name,
            'trigger_type' => 'schedule_cron',
            'graph_json'   => ['nodes' => $nodes, 'edges' => $edges],
        ]);
        $service->publish($workflow);

        return $workflow->fresh();
    }

    /**
     * CHỨC NĂNG: Gắn bộ gửi tin phòng Điều hành giả, ghi lại tin đã gửi.
     *
     * @param  list<array<string, mixed>>  $rooms
     */
    private function fakeRooms(array $rooms = [['id' => 25, 'label' => 'Báo cáo', 'channel_name' => 'Mai', 'admin_user_id' => 1]]): void
    {
        $mock = Mockery::mock(OwnerRoomMessengerContract::class);
        $mock->shouldReceive('listRooms')->andReturn($rooms);
        $mock->shouldReceive('sendToRoom')->andReturnUsing(function (int $room, string $text): array {
            $this->roomMessages[] = compact('room', 'text');

            return ['ok' => true, 'message_id' => 1, 'reason' => null, 'message' => null];
        });
        $this->app->instance(OwnerRoomMessengerContract::class, $mock);
        // Đầu ra phòng Điều hành được dựng lúc boot, phải nối lại với bộ gửi giả.
        $this->app->make(WorkflowChannelResponderRegistryContract::class)->register($this->app->make(ExecutiveRoomWorkflowResponder::class));
    }

    /** CHỨC NĂNG: Thay bộ điều phối quy trình bằng hàm trả kết quả tùy ý. */
    private function fakeDispatcher(callable $handler): void
    {
        $mock = Mockery::mock(WorkflowDispatcherContract::class);
        $mock->shouldReceive('dispatch')->andReturnUsing($handler);
        $this->app->instance(WorkflowDispatcherContract::class, $mock);
    }

    /** CHỨC NĂNG: Tạo sẵn một lượt đang chờ. */
    private function makeSlot(AiWorkflow $workflow, Slot $status = Slot::Pending): AiWorkflowScheduleSlot
    {
        return AiWorkflowScheduleSlot::query()->create(['workflow_id' => $workflow->id, 'slot_at' => now(), 'status' => $status]);
    }

    public function test_calculator_handles_daily_weekly_and_short_months(): void
    {
        $calc = new WorkflowScheduleCalculator();
        $vn = static fn (CarbonImmutable $at): string => $at->setTimezone('Asia/Ho_Chi_Minh')->format('Y-m-d H:i');
        $config = static fn (array $schedule): WorkflowScheduleConfig => WorkflowScheduleConfig::fromTriggerData(['schedule' => $schedule]);
        $at = static fn (string $time): CarbonImmutable => CarbonImmutable::parse($time, 'Asia/Ho_Chi_Minh')->utc();

        $daily = $config(['frequency' => 'daily', 'time' => '06:30']);
        $this->assertSame('2027-01-01 06:30', $vn($calc->latestDue($daily, $at('2027-01-01 06:30'))));
        $this->assertSame('2027-01-02 06:30', $vn($calc->next($daily, $at('2027-01-01 06:30'))));
        $this->assertSame('2026-12-31 06:30', $vn($calc->latestDue($daily, $at('2027-01-01 06:29'))));
        $this->assertSame('UTC', $calc->next($daily, $at('2027-01-01 06:30'))->tzName);

        // 01/01/2027 là Thứ 6.
        $weekly = $config(['frequency' => 'weekly', 'time' => '08:00', 'weekdays' => [5, 1, 5, 9]]);
        $this->assertSame([1, 5], $weekly->weekdays);
        $this->assertSame('Thứ 2, Thứ 6 lúc 08:00', $weekly->label());
        $this->assertSame('2027-01-01 08:00', $vn($calc->latestDue($weekly, $at('2027-01-03 12:00'))));
        $this->assertSame('2027-01-04 08:00', $vn($calc->next($weekly, $at('2027-01-01 09:00'))));

        $monthly = $config(['frequency' => 'monthly', 'time' => '09:00', 'month_day' => 31]);
        $this->assertSame('2027-02-28 09:00', $vn($calc->next($monthly, $at('2027-01-31 09:00'))));
        $this->assertSame('2027-01-31 09:00', $vn($calc->latestDue($monthly, $at('2027-02-28 08:59'))));
    }

    public function test_publish_requires_valid_schedule_and_rejects_waiting_steps(): void
    {
        $this->assertCount(2, WorkflowScheduleConfig::errors([]));
        $this->assertNotSame([], WorkflowScheduleConfig::errors(['schedule' => ['frequency' => 'daily', 'time' => '24:00']]));
        $this->assertNotSame([], WorkflowScheduleConfig::errors(['schedule' => ['frequency' => 'weekly', 'time' => '08:00', 'weekdays' => []]]));
        $this->assertNotSame([], WorkflowScheduleConfig::errors(['schedule' => ['frequency' => 'monthly', 'time' => '08:00', 'month_day' => 32]]));

        foreach ([
            fn () => $this->makeWorkflow(['frequency' => 'daily']),
            fn () => $this->makeWorkflow(extraNodes: [['id' => 'wait', 'type' => 'followup_wait', 'data' => []]]),
        ] as $publish) {
            try {
                $publish();
                $this->fail('Phải chặn xuất bản.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('graph_json', $e->errors());
            }
        }
    }

    public function test_due_workflow_is_queued_once_even_when_command_runs_again(): void
    {
        Queue::fake();
        $this->atVn('2026-12-31 15:00');
        $workflow = $this->makeWorkflow();

        // Lượt 10:00 hôm nay đã qua trước khi xuất bản: không chạy bù, không ghi gì.
        $this->artisan('ai-workflow:run-scheduled')->assertSuccessful();
        $this->assertSame(0, AiWorkflowScheduleSlot::query()->count());

        $this->atVn('2027-01-01 09:59:59');
        $this->artisan('ai-workflow:run-scheduled');
        Queue::assertNothingPushed();

        foreach (['10:00:02', '10:00:40', '10:01:01'] as $time) {
            $this->atVn('2027-01-01 ' . $time);
            $this->artisan('ai-workflow:run-scheduled');
        }

        Queue::assertPushed(RunScheduledWorkflowJob::class, 1);
        $slot = AiWorkflowScheduleSlot::query()->sole();
        $this->assertSame($workflow->id, $slot->workflow_id);
        $this->assertSame('2027-01-01 03:00:00', $slot->slot_at->toDateTimeString());
    }

    public function test_late_slot_is_caught_up_within_an_hour_and_marked_missed_after(): void
    {
        Queue::fake();
        $this->atVn('2026-12-31 15:00');
        $this->makeWorkflow();
        $dispatcher = app(WorkflowScheduleDispatcher::class);

        $this->atVn('2027-01-01 10:30');
        $this->assertSame(1, $dispatcher->dispatchDue());

        // Job bị mất: đưa lại trong giờ chạy bù, quá giờ thì bỏ lượt.
        $this->atVn('2027-01-01 10:36');
        $this->assertSame(1, $dispatcher->dispatchDue());
        $this->atVn('2027-01-01 11:01');
        $this->assertSame(0, $dispatcher->dispatchDue());
        $this->assertSame(Slot::Missed, AiWorkflowScheduleSlot::query()->sole()->status);

        $this->atVn('2027-01-02 13:00');
        $this->assertSame(0, $dispatcher->dispatchDue());
        $this->assertSame([Slot::Missed, Slot::Missed], AiWorkflowScheduleSlot::query()->orderBy('id')->get()->pluck('status')->all());
    }

    public function test_disabled_workflow_is_recorded_as_skipped_and_does_not_run_when_enabled_later(): void
    {
        Queue::fake();
        $this->atVn('2026-12-31 15:00');
        $workflow = $this->makeWorkflow();
        $workflow->update(['is_active' => false]);

        $this->atVn('2027-01-01 10:00');
        app(WorkflowScheduleDispatcher::class)->dispatchDue();
        $this->assertSame(Slot::Skipped, AiWorkflowScheduleSlot::query()->sole()->status);

        $workflow->update(['is_active' => true]);
        $this->atVn('2027-01-01 10:20');
        app(WorkflowScheduleDispatcher::class)->dispatchDue();
        Queue::assertNothingPushed();
    }

    public function test_draft_edit_does_not_change_running_schedule_until_published(): void
    {
        Queue::fake();
        $this->atVn('2026-12-31 15:00');
        $workflow = $this->makeWorkflow();
        $graph = $workflow->graph_json;
        $graph['nodes'][0]['data']['schedule']['time'] = '08:00';
        $workflow->update(['graph_json' => $graph]);

        $this->atVn('2027-01-01 08:01');
        $this->assertSame(0, app(WorkflowScheduleDispatcher::class)->dispatchDue());

        app(AiWorkflowService::class)->publish($workflow->fresh());
        $this->atVn('2027-01-02 08:00');
        $this->assertSame(1, app(WorkflowScheduleDispatcher::class)->dispatchDue());
    }

    public function test_executor_runs_with_selected_room_and_marks_completed_once(): void
    {
        $this->fakeRooms([
            ['id' => 30, 'label' => 'Mới', 'channel_name' => null, 'admin_user_id' => 1],
            ['id' => 25, 'label' => 'Báo cáo', 'channel_name' => 'Mai', 'admin_user_id' => 7],
        ]);
        $inputs = [];
        $this->fakeDispatcher(static function (WorkflowDispatchInputDto $input) use (&$inputs): array {
            $inputs[] = $input;

            return ['run_id' => 99, 'status' => 'completed', 'replies' => []];
        });
        $slot = $this->makeSlot($this->makeWorkflow(roomId: 25));

        $executor = app(ScheduledWorkflowExecutor::class);
        $executor->run($slot->id);
        $executor->run($slot->id);

        $this->assertCount(1, $inputs);
        $this->assertSame(['schedule_cron', 'executive_room', 25, 7], [$inputs[0]->triggerType, $inputs[0]->correlationType, $inputs[0]->correlationId, $inputs[0]->userId]);
        $this->assertTrue($inputs[0]->payload['read_only_tools']);
        $this->assertSame(25, $inputs[0]->payload['context_variables']['executive_room_id']);
        $this->assertSame([Slot::Completed, 99], [$slot->fresh()->status, $slot->fresh()->run_id]);
        $this->assertSame([], $this->roomMessages);
    }

    public function test_selected_room_gone_fails_without_using_another_room(): void
    {
        $this->fakeRooms();
        $this->fakeDispatcher(fn () => $this->fail('Không được chạy.'));
        $slot = $this->makeSlot($this->makeWorkflow(roomId: 999));

        app(ScheduledWorkflowExecutor::class)->run($slot->id);

        $this->assertSame(Slot::Failed, $slot->fresh()->status);
        $this->assertSame([], $this->roomMessages);
    }

    public function test_agent_step_needs_room_admin_account(): void
    {
        $this->fakeRooms([['id' => 25, 'label' => 'Báo cáo', 'channel_name' => null, 'admin_user_id' => null]]);
        $this->fakeDispatcher(fn () => $this->fail('Không được chạy.'));
        $slot = $this->makeSlot($this->makeWorkflow(extraNodes: [
            ['id' => 'report', 'type' => 'agent_step', 'data' => ['agent_source' => 'channel', 'fallback_agent_code' => '', 'prompt_template' => 'Báo cáo']],
        ]));

        app(ScheduledWorkflowExecutor::class)->run($slot->id);

        $this->assertStringContainsString('tài khoản Admin', (string) $slot->fresh()->error);
        $this->assertCount(1, $this->roomMessages);
    }

    public function test_transient_error_is_retried_then_reported_exactly_once(): void
    {
        $this->fakeRooms();
        $calls = 0;
        $this->fakeDispatcher(static function () use (&$calls): array {
            $calls++;
            throw $calls === 1 ? new LockTimeoutException('bận') : new AiGatewayException('quá tải', 'provider_error');
        });
        $slot = $this->makeSlot($this->makeWorkflow());
        $job = new RunScheduledWorkflowJob($slot->id);

        foreach ([1, 2] as $attempt) {
            try {
                $job->handle(app(ScheduledWorkflowExecutor::class));
                $this->fail('Lỗi tạm thời phải được ném lại để thử lại.');
            } catch (LockTimeoutException|AiGatewayException) {
                $this->assertSame(Slot::Retrying, $slot->fresh()->status);
                $this->assertSame([], $this->roomMessages);
            }
        }

        $job->failed(new RuntimeException('hết lượt thử'));
        $job->failed(new RuntimeException('hết lượt thử'));

        $this->assertSame(Slot::Failed, $slot->fresh()->status);
        $this->assertCount(1, $this->roomMessages);
        $this->assertStringContainsString('"Báo nợ"', $this->roomMessages[0]['text']);
    }

    public function test_unexpected_error_failed_run_and_interrupted_run_are_not_retried(): void
    {
        $this->fakeRooms();
        $results = [
            static fn () => throw new RuntimeException('hỏng'),
            static fn () => ['run_id' => 5, 'status' => 'failed', 'last_error' => 'Node lỗi'],
            static fn () => ['run_id' => 6, 'status' => 'completed', 'replies' => [['mode' => 'skipped', 'reason' => 'reply_window_closed']]],
        ];
        $this->fakeDispatcher(static function () use (&$results): array {
            return array_shift($results)();
        });
        $workflow = $this->makeWorkflow();

        foreach (['hỏng', 'Node lỗi', 'reply_window_closed'] as $index => $expected) {
            Carbon::setTestNow(now()->addDay());
            $slot = $this->makeSlot($workflow);
            app(ScheduledWorkflowExecutor::class)->run($slot->id);
            $this->assertSame(Slot::Failed, $slot->fresh()->status);
            $this->assertStringContainsString($expected, (string) $slot->fresh()->error);
            $this->assertCount($index + 1, $this->roomMessages);
        }

        Carbon::setTestNow(now()->addDay());
        $interrupted = $this->makeSlot($workflow, Slot::Running);
        app(ScheduledWorkflowExecutor::class)->run($interrupted->id);
        $this->assertSame(Slot::Failed, $interrupted->fresh()->status);
    }

    public function test_real_engine_runs_scheduled_graph_end_to_end(): void
    {
        $this->fakeRooms([['id' => 25, 'label' => 'Báo cáo', 'channel_name' => null, 'admin_user_id' => null]]);
        $this->atVn('2026-12-31 15:00');
        $this->makeWorkflow();
        $this->atVn('2027-01-01 10:00');

        $this->artisan('ai-workflow:run-scheduled')->assertSuccessful();

        $slot = AiWorkflowScheduleSlot::query()->sole();
        $this->assertSame(Slot::Completed, $slot->status, (string) $slot->error);
        $run = AiWorkflowRun::query()->sole();
        $this->assertSame([$run->id, 'executive_room', 25], [$slot->run_id, $run->correlation_type, (int) $run->correlation_id]);
    }

    public function test_center_agent_report_uses_admin_account_read_only_tools_and_reports_ai_failure_once(): void
    {
        $admin = User::query()->create(['name' => 'Chủ shop', 'email' => 'owner@example.test', 'password' => Hash::make('secret123'), 'is_active' => true]);
        $this->fakeRooms([['id' => 25, 'label' => 'Báo cáo', 'channel_name' => null, 'admin_user_id' => $admin->id]]);
        AiAgent::query()->updateOrCreate(['code' => 'studio.central_assistant'], (new CentralAssistantPreset())->definition());
        $agent = AiAgent::query()->where('code', 'studio.central_assistant')->sole();

        $seen = [];
        $fail = false;
        $runner = Mockery::mock(AgentStudioRunner::class);
        $runner->shouldReceive('resolveAgent')->andReturn($agent);
        $runner->shouldReceive('executePrepared')->andReturnUsing(static function (AiAgentExecution $execution, AgentRunInputDto $input, AiAgent $scoped) use (&$seen, &$fail): AgentRunResultDto {
            if ($fail) {
                throw new AiGatewayException('quá tải', 'provider_error');
            }
            $seen[] = [$input->context->userId(), $scoped->enabledTools(), $input->prompt];

            return new AgentRunResultDto(executionId: $execution->id, agentId: (int) $scoped->id, agentCode: $scoped->code, conversationId: null, text: 'Hôm nay có 3 đơn cần giao.');
        });
        $this->app->instance(AgentStudioRunner::class, $runner);

        $workflow = $this->makeWorkflow(extraNodes: [['id' => 'report', 'type' => 'agent_step', 'data' => [
            'agent_code' => 'studio.central_assistant', 'send_reply' => true, 'prompt_template' => 'Tóm tắt đầu ngày',
        ]]], name: 'Tóm tắt đầu ngày');

        $slot = $this->makeSlot($workflow);
        app(ScheduledWorkflowExecutor::class)->run($slot->id);

        $this->assertSame(Slot::Completed, $slot->fresh()->status, (string) $slot->fresh()->error);
        $this->assertSame([['room' => 25, 'text' => 'Hôm nay có 3 đơn cần giao.']], $this->roomMessages);
        [$userId, $tools, $prompt] = $seen[0];
        $this->assertSame($admin->id, $userId);
        $this->assertContains('order.list_due_debts', $tools);
        $this->assertContains('studio.query_data', $tools);
        $this->assertSame([], array_intersect($tools, [
            'studio.save_knowledge', 'studio.delegate_agent', 'omni_inbox.archive_message_media', 'workflow.control_run', 'workflow.toggle_status',
        ]));
        $this->assertStringContainsString('Tóm tắt đầu ngày', $prompt);

        // AI lỗi cả 3 lần: chỉ một dòng báo.
        $fail = true;
        Carbon::setTestNow(now()->addDay());
        $failing = $this->makeSlot($workflow);
        $job = new RunScheduledWorkflowJob($failing->id);
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                $job->handle(app(ScheduledWorkflowExecutor::class));
                $this->fail('Lỗi AI tạm thời phải được ném lại.');
            } catch (AiGatewayException $e) {
                $lastError = $e;
            }
        }
        $job->failed($lastError);

        $this->assertCount(2, $this->roomMessages);
        $this->assertSame('"Tóm tắt đầu ngày" hôm nay chưa chạy được, em sẽ thử lại vào lượt sau.', $this->roomMessages[1]['text']);
        $this->assertSame(Slot::Failed, $failing->fresh()->status);
    }

    public function test_read_only_policy_keeps_only_declared_read_tools(): void
    {
        $this->assertSame(
            ['studio.query_data', 'studio.aggregate_data', 'workflow.inspect_runs'],
            ReadOnlyToolPolicy::forSchedule([
                'studio.query_data', 'studio.aggregate_data', 'studio.delegate_agent', 'studio.save_knowledge',
                'workflow.inspect_runs', 'workflow.control_run', 'omni_inbox.archive_message_media', 'khong.ton_tai',
            ]),
        );
    }

    public function test_install_system_command_creates_once_and_keeps_owner_changes(): void
    {
        app(SystemWorkflowRegistryContract::class)->register('test_daily', static fn (): array => [
            'name'         => 'Mẫu hằng ngày',
            'trigger_type' => 'schedule_cron',
            'is_active'    => false,
            'graph_json'   => ['nodes' => [['id' => 's', 'type' => 'trigger', 'data' => ['trigger_type' => 'schedule_cron', 'schedule' => ['frequency' => 'daily', 'time' => '10:00']]]], 'edges' => []],
        ]);

        $this->artisan('ai-workflow:install-system')->assertSuccessful();
        $workflow = AiWorkflow::query()->where('code', 'test_daily')->sole();
        $this->assertSame([true, false, 1, 'published'], [$workflow->is_system, $workflow->is_active, $workflow->published_version, $workflow->status]);

        $workflow->update(['name' => 'Chủ shop đổi tên']);
        $this->artisan('ai-workflow:install-system')->assertSuccessful();
        $this->assertSame('Chủ shop đổi tên', $workflow->fresh()->name);
        $this->assertSame(1, $workflow->fresh()->published_version);
    }

    public function test_api_lists_summary_rooms_and_preview_with_permission(): void
    {
        $this->fakeRooms();
        $this->atVn('2026-12-31 15:00');
        $workflow = $this->makeWorkflow();
        $this->makeSlot($workflow, Slot::Failed)->update(['error' => 'Lỗi thử']);

        $user = User::query()->create(['name' => 'A', 'email' => 'schedule@example.test', 'password' => Hash::make('secret123'), 'is_active' => true]);
        Sanctum::actingAs($user, ['*']);
        $this->getJson('/api/v1/admin/ai-workflow/schedule/rooms')->assertForbidden();

        Permission::findOrCreate('workflow.view', 'admin');
        $user->givePermissionTo('workflow.view');

        $this->getJson('/api/v1/admin/ai-workflow/schedule/rooms')->assertOk()
            ->assertJsonPath('data.rooms.0', ['id' => 25, 'label' => 'Báo cáo', 'channel_name' => 'Mai', 'has_admin' => true]);
        $this->getJson('/api/v1/admin/ai-workflow/workflows')->assertOk()
            ->assertJsonPath('data.items.0.schedule_summary.label', 'Hằng ngày lúc 10:00')
            ->assertJsonPath('data.items.0.schedule_summary.next_run_at', '2027-01-01T03:00:00+00:00')
            ->assertJsonPath('data.items.0.schedule_summary.last_slot.status', 'failed');
        $this->postJson('/api/v1/admin/ai-workflow/schedule/preview', ['schedule' => ['frequency' => 'daily', 'time' => '10:00']])->assertOk()
            ->assertJsonCount(3, 'data.next_runs')->assertJsonPath('data.errors', []);
        $this->postJson('/api/v1/admin/ai-workflow/schedule/preview', ['schedule' => ['frequency' => 'daily']])->assertOk()
            ->assertJsonPath('data.next_runs', [])->assertJsonPath('data.label', null);
    }
}
