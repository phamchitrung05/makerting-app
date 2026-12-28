<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Models\AiWorkflowVersion;
use Modules\Core\Contracts\WorkflowChannelResponderRegistryContract;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\Identity\Models\User;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Jobs\SendOutboundMessageJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\ConversationAiOrchestrator;
use Modules\OmniInbox\Services\InboxWorkflowChannelResponder;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test xác minh Task W9 (`WF23–WF25`) —
 * tích hợp 1 chiều `OmniInbox` <-> `AiWorkflow` qua Core Contracts:
 * - Options lọc đúng Workflow published scope `omni_inbox`.
 * - Lưu & validate `settings_json.ai_workflow_id` trên kênh.
 * - `ConversationAiOrchestrator` ủy quyền sang Workflow khi kênh có gắn,
 *   lưu nháp khi `ai_draft`, gửi tự động khi `ai_auto`, hiển thị `workflow_progress`
 *   trên API chi tiết hội thoại.
 * - Nhân viên gửi tin tay (`human_pause`) tự hủy đồng hồ `timeout_at` của phiên Workflow.
 * =====================================================================
 */
class OmniInboxWorkflowIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function makeAdmin(): User
    {
        $user = User::query()->create([
            'name'      => 'W9 OmniInbox Admin',
            'email'     => 'w9-omni-' . uniqid() . '@example.test',
            'password'  => Hash::make('secret123'),
            'is_active' => true,
        ]);

        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    protected function makePublishedInboxWorkflow(string $code = 'wf_w9_inbox_sales'): AiWorkflow
    {
        $graph = [
            'nodes' => [
                ['id' => 't1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => ['label' => 'Tin nhắn mới', 'trigger_type' => 'inbox_message']],
                [
                    'id'       => 'a1',
                    'type'     => 'handoff_escalate',
                    'position' => ['x' => 280, 'y' => 0],
                    'data'     => [
                        'label'            => 'Chờ duyệt báo giá',
                        'mode'             => 'approval',
                        'approval_message' => 'Dạ em đã nhận yêu cầu "{{ message }}", em gửi anh/chị bản báo giá nhé!',
                        'timeout_seconds'  => 3600,
                    ],
                ],
                [
                    'id'       => 'f1',
                    'type'     => 'followup_wait',
                    'position' => ['x' => 280, 'y' => 240],
                    'data'     => [
                        'label'            => 'Nhắc khách',
                        'max_reminders'    => 1,
                        'use_llm'          => false,
                        'message_template' => 'Dạ mình xem báo giá giúp em nhé!',
                    ],
                ],
            ],
            'edges' => [
                ['id' => 'e1', 'source' => 't1', 'sourceHandle' => 'out', 'target' => 'a1'],
                ['id' => 'e2', 'source' => 'a1', 'sourceHandle' => 'timeout', 'target' => 'f1'],
            ],
        ];

        $wf = AiWorkflow::query()->create([
            'code'              => $code,
            'name'              => 'Tư vấn Tem Nhãn Hoa',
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

    public function test_responder_is_registered_and_channel_options_and_validation_work(): void
    {
        $this->makeAdmin();

        // Responder OmniInbox đã tự đăng ký qua Core contract lúc boot()
        $responder = app(WorkflowChannelResponderRegistryContract::class)->get(InboxWorkflowChannelResponder::CHANNEL_TYPE);
        $this->assertInstanceOf(InboxWorkflowChannelResponder::class, $responder);

        $publishedWf = $this->makePublishedInboxWorkflow();
        $draftWf = AiWorkflow::query()->create([
            'code'         => 'wf_w9_draft',
            'name'         => 'Bản nháp chưa publish',
            'module_scope' => 'omni_inbox',
            'trigger_type' => 'inbox_message',
            'status'       => 'draft',
            'is_active'    => true,
            'graph_json'   => ['nodes' => [], 'edges' => []],
        ]);

        // Options chỉ trả về workflow đã publish & active
        $optRes = $this->getJson('/api/v1/admin/omni-inbox/options');
        $optRes->assertStatus(200);
        $wfIds = collect($optRes->json('data.ai_workflows'))->pluck('id')->all();
        $this->assertContains($publishedWf->id, $wfIds);
        $this->assertNotContains($draftWf->id, $wfIds);

        // Chặn 422 nếu gắn workflow draft chưa publish
        $badRes = $this->postJson('/api/v1/admin/omni-inbox/channels', [
            'name'          => 'Kênh Zalo Test Lỗi',
            'platform'      => InboxPlatform::ZaloPersonal->value,
            'settings_json' => ['ai_workflow_id' => $draftWf->id],
        ]);
        $badRes->assertStatus(422)->assertJsonValidationErrors('settings_json.ai_workflow_id');

        // Cho phép gắn workflow đã publish
        $okRes = $this->postJson('/api/v1/admin/omni-inbox/channels', [
            'name'          => 'Kênh Zalo Gắn Workflow',
            'platform'      => InboxPlatform::ZaloPersonal->value,
            'settings_json' => ['ai_workflow_id' => $publishedWf->id],
        ]);
        $okRes->assertStatus(201);
        $this->assertSame($publishedWf->id, $okRes->json('data.settings_json.ai_workflow_id'));
    }

    public function test_orchestrator_delegates_to_workflow_exposes_progress_and_staff_reply_pauses_timeout(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        $wf = $this->makePublishedInboxWorkflow();

        $channel = InboxChannel::query()->create([
            'code'            => 'zalo-w9-flow',
            'platform'        => InboxPlatform::ZaloPersonal->value,
            'auth_type'       => 'qr_session',
            'name'            => 'Zalo Hoa Workflow',
            'default_ai_mode' => ConversationAiMode::AiAuto->value,
            'status'          => 'active',
            'settings_json'   => [
                'ai_workflow_id'      => $wf->id,
                'human_pause_minutes' => 30,
            ],
            'created_by'      => $admin->id,
        ]);

        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'cust_w9_001',
            'display_name'     => 'Chị Lan Coffee',
            'phone'            => '0909123456',
        ]);

        $conversation = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'status'           => 'open',
            'ai_mode'          => ConversationAiMode::AiAuto->value,
        ]);

        InboxMessage::query()->create([
            'conversation_id' => $conversation->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'In giúp chị 500 tem tròn 6cm',
            'sent_at'         => now(),
        ]);

        $result = app(ConversationAiOrchestrator::class)->handleConversation($conversation->id);

        $this->assertSame('draft_saved', $result['status']);
        $this->assertSame($wf->id, $result['workflow_id']);
        $this->assertSame(WorkflowRunStatus::WaitingApproval->value, $result['workflow_status']);
        $this->assertSame('a1', $result['current_node_id']);

        $conversation->refresh();
        $this->assertStringContainsString('In giúp chị 500 tem tròn 6cm', (string) $conversation->pending_ai_draft_text);
        $this->assertSame('ai_workflow', data_get($conversation->pending_ai_draft_meta_json, 'source'));

        /** @var AiWorkflowRun $run */
        $run = AiWorkflowRun::query()->findOrFail((int) $result['workflow_run_id']);
        $this->assertNotNull($run->timeout_at);

        // API chi tiết hội thoại phải trả về `workflow_progress` cho cột thông tin phải
        $convRes = $this->getJson("/api/v1/admin/omni-inbox/conversations/{$conversation->id}");
        $convRes->assertStatus(200);
        $this->assertSame($run->id, $convRes->json('data.workflow_progress.run_id'));
        $this->assertSame('Chờ duyệt báo giá', $convRes->json('data.workflow_progress.current_node_label'));
        $this->assertSame(WorkflowRunStatus::WaitingApproval->value, $convRes->json('data.workflow_progress.status'));

        // Nhân viên nhảy vào nhắn tay -> ai_paused_until bật & đồng hồ timeout_at của Workflow tự xóa sạch
        $sendRes = $this->postJson("/api/v1/admin/omni-inbox/conversations/{$conversation->id}/messages", [
            'content' => 'Dạ em chào chị Lan, em hỗ trợ trực tiếp cho mình ạ!',
        ]);
        $sendRes->assertStatus(202);
        Queue::assertPushed(SendOutboundMessageJob::class);

        $this->assertNull($run->fresh()->timeout_at);
        $this->assertTrue(app(InboxWorkflowChannelResponder::class)->isPausedForHuman($conversation->id));

        // Responder escalate gắn cờ needs_human_attention = true
        app(InboxWorkflowChannelResponder::class)->escalate($conversation->id, 'Khách yêu cầu gặp nhân viên.');
        $this->assertTrue((bool) $conversation->fresh()->needs_human_attention);
    }

    public function test_responder_auto_sends_when_ai_auto_and_channel_dispatches_live_reply(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();

        $channel = InboxChannel::query()->create([
            'code'            => 'zalo-w9-auto',
            'platform'        => InboxPlatform::ZaloPersonal->value,
            'auth_type'       => 'qr_session',
            'name'            => 'Zalo Auto Reply',
            'default_ai_mode' => ConversationAiMode::AiAuto->value,
            'status'          => 'active',
            'created_by'      => $admin->id,
        ]);

        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'cust_w9_002',
            'display_name'     => 'Anh Minh',
        ]);

        $conversation = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'status'           => 'open',
            'ai_mode'          => ConversationAiMode::AiAuto->value,
        ]);

        $responder = app(InboxWorkflowChannelResponder::class);
        $res = $responder->sendReply($conversation->id, 'Dạ giá in 500 tem là 350.000đ ạ!', [], ['workflow_id' => 1, 'run_id' => 2]);

        $this->assertTrue($res['ok']);
        $this->assertSame('auto_sent', $res['status']);
        Queue::assertPushed(SendOutboundMessageJob::class);

        $this->assertDatabaseHas('inbox_messages', [
            'conversation_id' => $conversation->id,
            'direction'       => MessageDirection::Outbound->value,
            'sender_type'     => MessageSenderType::AiAuto->value,
            'content'         => 'Dạ giá in 500 tem là 350.000đ ạ!',
        ]);
    }

    public function test_responder_blocks_stale_debounce_token_and_human_intervention_before_sending(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();

        $channel = InboxChannel::query()->create([
            'code'            => 'zalo-task1-guard',
            'platform'        => InboxPlatform::ZaloPersonal->value,
            'auth_type'       => 'qr_session',
            'name'            => 'Zalo Task 1 Guard',
            'default_ai_mode' => ConversationAiMode::AiAuto->value,
            'status'          => 'active',
            'created_by'      => $admin->id,
        ]);

        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'cust_task1_guard',
            'display_name'     => 'Chị Hằng',
        ]);

        $conversation = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'status'           => 'open',
            'ai_mode'          => ConversationAiMode::AiAuto->value,
            'debounce_token'   => 'tok_newer_burst',
        ]);

        $responder = app(InboxWorkflowChannelResponder::class);

        // 1. Khách vừa nhắn tin mới làm đổi `debounce_token` -> chặn gửi tin cũ & chặn lưu nháp cũ
        $staleSend = $responder->sendReply($conversation->id, 'Câu trả lời cũ', [], [
            'expected_debounce_token' => 'tok_old_burst',
            'double_check_after_llm'  => true,
        ]);
        $this->assertFalse($staleSend['ok']);
        $this->assertSame('skipped', $staleSend['status']);
        $this->assertSame('debounce_superseded_after_llm', $staleSend['reason']);

        $staleDraft = $responder->saveDraftForApproval($conversation->id, 'Bản nháp cũ', [], [
            'expected_debounce_token' => 'tok_old_burst',
            'double_check_after_llm'  => true,
        ]);
        $this->assertFalse($staleDraft['ok']);
        $this->assertSame('debounce_superseded_after_llm', $staleDraft['reason']);

        // 2. Nhân viên vừa bật tạm dừng AI (`ai_paused_until`) -> chặn gửi tự động
        $conversation->forceFill(['ai_paused_until' => now()->addMinutes(30)])->save();
        $pausedSend = $responder->sendReply($conversation->id, 'Tin bị chặn khi NV đang chat', [], [
            'expected_debounce_token' => 'tok_newer_burst',
            'double_check_after_llm'  => true,
        ]);
        $this->assertFalse($pausedSend['ok']);
        $this->assertSame('human_intervened_after_llm', $pausedSend['reason']);

        // 3. Chế độ `HumanTakeover` -> chặn cả gửi lẫn nháp tự động, nhưng vẫn cho phép nút "Tạo nháp tay"
        $conversation->forceFill([
            'ai_mode'         => ConversationAiMode::HumanTakeover->value,
            'ai_paused_until' => null,
        ])->save();

        $takeoverSend = $responder->sendReply($conversation->id, 'Tin bị chặn do takeover', [], [
            'expected_debounce_token' => 'tok_newer_burst',
        ]);
        $this->assertFalse($takeoverSend['ok']);
        $this->assertSame('human_intervened_after_llm', $takeoverSend['reason']);

        $manualDraft = $responder->saveDraftForApproval($conversation->id, 'Nháp nhân viên tự bấm tạo', [], [
            'initiated_manual_draft' => true,
        ]);
        $this->assertTrue($manualDraft['ok']);
        $this->assertSame('draft_saved', $manualDraft['status']);

        Queue::assertNothingPushed();
        $this->assertDatabaseCount('inbox_messages', 0);
    }

    public function test_workflow_orchestrator_initializes_canonical_state_and_reports_skipped_on_mid_run_human_pause(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();

        // Tạo 1 workflow 0-token trả lời qua node giả lập có mutation `ai_paused_until` ngay trước khi Responder gửi
        $wf = $this->makePublishedInboxWorkflow('wf_task1_state_check');

        $channel = InboxChannel::query()->create([
            'code'            => 'zalo-task1-state',
            'platform'        => InboxPlatform::ZaloPersonal->value,
            'auth_type'       => 'qr_session',
            'name'            => 'Zalo Task 1 State',
            'default_ai_mode' => ConversationAiMode::AiAuto->value,
            'status'          => 'active',
            'settings_json'   => ['ai_workflow_id' => $wf->id],
            'created_by'      => $admin->id,
        ]);

        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'cust_task1_state',
            'display_name'     => 'Anh Nam',
        ]);

        $conversation = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'status'           => 'open',
            'ai_mode'          => ConversationAiMode::AiAuto->value,
            'debounce_token'   => 'tok_run_1',
        ]);

        InboxMessage::query()->create([
            'conversation_id' => $conversation->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'Báo giá 500 tem tròn 5cm giúp anh',
            'sent_at'         => now(),
        ]);

        $res = app(ConversationAiOrchestrator::class)->handleConversation($conversation->id, 'tok_run_1');
        $this->assertSame('draft_saved', $res['status']);

        /** @var AiWorkflowRun $run */
        $run = AiWorkflowRun::query()->findOrFail((int) $res['workflow_run_id']);
        $state = $run->state_json ?? [];

        // Khung state chuẩn Task 1 có đủ 6 khóa nền tảng ngay từ lượt đầu
        $this->assertIsArray($state['slots']);
        $this->assertIsArray($state['slots_meta']);
        $this->assertSame(1, $state['brief_version']);
        $this->assertFalse($state['followup_opted_out']);
        $this->assertSame([], $state['_pending_specialist_attachments']);
        $this->assertSame([], $state['_executed_idempotency_keys']);
        // Các metadata nội bộ chống gửi trùng không rò rỉ vào `trigger_payload`
        $this->assertArrayNotHasKey('expected_debounce_token', $state['trigger_payload'] ?? []);
    }

    public function test_orchestrator_falls_back_to_autonomous_agent_when_entry_guard_declines_greeting(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();

        $graph = [
            'nodes' => [
                [
                    'id'   => 't1',
                    'type' => 'trigger',
                    'data' => [
                        'trigger_type' => 'inbox_message',
                        'entry_mode'   => 'buying_signal',
                    ],
                ],
                [
                    'id'   => 'a1',
                    'type' => 'handoff_escalate',
                    'data' => [
                        'mode'             => 'approval',
                        'approval_message' => 'Đã vào workflow: {{ message }}',
                    ],
                ],
            ],
            'edges' => [
                ['id' => 'e1', 'source' => 't1', 'sourceHandle' => 'out', 'target' => 'a1'],
            ],
        ];

        $wf = AiWorkflow::query()->create([
            'code'              => 'wf_task2_entry_guard_omni',
            'name'              => 'Workflow có Entry Guard',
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

        $channel = InboxChannel::query()->create([
            'code'            => 'zalo-task2-guard',
            'platform'        => InboxPlatform::ZaloPersonal->value,
            'auth_type'       => 'qr_session',
            'name'            => 'Zalo Entry Guard',
            'default_ai_mode' => ConversationAiMode::AiAuto->value,
            'status'          => 'active',
            'settings_json'   => ['ai_workflow_id' => $wf->id],
            'created_by'      => $admin->id,
        ]);

        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'cust_task2_guard',
            'display_name'     => 'Chị Mai',
        ]);

        $conversation = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'status'           => 'open',
            'ai_mode'          => ConversationAiMode::AiAuto->value,
        ]);

        InboxMessage::query()->create([
            'conversation_id' => $conversation->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'Alo em ơi',
            'sent_at'         => now(),
        ]);

        // Mock AgentStudioRunner để chứng minh lượt chào "Alo em ơi" rơi êm về Agent kênh tự do
        $runnerMock = \Mockery::mock(\Modules\AiAgentStudio\Services\AgentStudioRunner::class);
        $runnerMock->shouldReceive('runSync')
            ->once()
            ->andReturn(new \Modules\AiAgentStudio\DTOs\AgentRunResultDto(
                executionId: 'exec-task2-auto-1',
                agentId: 1,
                agentCode: 'omni_inbox.sales_consultant',
                conversationId: null,
                text: json_encode(['reply_text' => 'Dạ em chào chị Mai ạ, chị cần em hỗ trợ gì ạ?', 'should_reply' => true]),
                structuredData: ['reply_text' => 'Dạ em chào chị Mai ạ, chị cần em hỗ trợ gì ạ?', 'should_reply' => true],
                toolTraces: [],
                aiRunId: null,
            ));
        $this->app->instance(\Modules\AiAgentStudio\Services\AgentStudioRunner::class, $runnerMock);

        $greetingRes = app(ConversationAiOrchestrator::class)->handleConversation($conversation->id);

        $this->assertSame('auto_sent', $greetingRes['status']);
        $this->assertArrayNotHasKey('workflow_run_id', $greetingRes);
        $this->assertDatabaseCount('ai_workflow_runs', 0);

        // Tin thứ 2 khách hỏi báo giá -> vào thẳng Workflow (không gọi AgentStudioRunner tự do nữa)
        InboxMessage::query()->create([
            'conversation_id' => $conversation->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'Báo giá cho chị 500 tem nhãn dán ly',
            'sent_at'         => now()->addSeconds(5),
        ]);

        $quoteRes = app(ConversationAiOrchestrator::class)->handleConversation($conversation->id);

        $this->assertSame('draft_saved', $quoteRes['status']);
        $this->assertSame($wf->id, $quoteRes['workflow_id']);
        $this->assertDatabaseCount('ai_workflow_runs', 1);
    }

    public function test_channel_in_shadow_mode_replies_via_autonomous_agent_and_queues_shadow_workflow_job(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        $wf = $this->makePublishedInboxWorkflow('wf_task6_shadow_channel');

        $channel = InboxChannel::query()->create([
            'code'            => 'zalo-task6-shadow',
            'platform'        => InboxPlatform::ZaloPersonal->value,
            'auth_type'       => 'qr_session',
            'name'            => 'Zalo Shadow Channel',
            'default_ai_mode' => ConversationAiMode::AiAuto->value,
            'status'          => 'active',
            'settings_json'   => [
                'ai_workflow_id'   => $wf->id,
                'ai_workflow_mode' => 'shadow',
            ],
            'created_by'      => $admin->id,
        ]);

        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'cust_task6_shadow',
            'display_name'     => 'Chị Thảo Shadow',
        ]);

        $conversation = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'status'           => 'open',
            'ai_mode'          => ConversationAiMode::AiAuto->value,
        ]);

        InboxMessage::query()->create([
            'conversation_id' => $conversation->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'Báo giá 500 tem tròn giúp chị',
            'sent_at'         => now(),
        ]);

        $runnerMock = \Mockery::mock(\Modules\AiAgentStudio\Services\AgentStudioRunner::class);
        $runnerMock->shouldReceive('runSync')
            ->once()
            ->andReturn(new \Modules\AiAgentStudio\DTOs\AgentRunResultDto(
                executionId: 'exec-task6-auto-live',
                agentId: 1,
                agentCode: 'omni_inbox.sales_consultant',
                conversationId: null,
                text: json_encode(['reply_text' => 'Dạ Agent tự do trả lời thật đây ạ!', 'should_reply' => true]),
                structuredData: ['reply_text' => 'Dạ Agent tự do trả lời thật đây ạ!', 'should_reply' => true],
                toolTraces: [],
                aiRunId: null,
            ));
        $this->app->instance(\Modules\AiAgentStudio\Services\AgentStudioRunner::class, $runnerMock);

        $res = app(ConversationAiOrchestrator::class)->handleConversation($conversation->id);

        // Agent tự do trả lời khách thật như bình thường
        $this->assertSame('auto_sent', $res['status']);
        $this->assertArrayNotHasKey('workflow_run_id', $res);

        // Đồng thời đẩy RunShadowWorkflowJob chạy ngầm với is_shadow = true
        Queue::assertPushed(\Modules\OmniInbox\Jobs\RunShadowWorkflowJob::class, function ($job) use ($wf, $conversation): bool {
            return (int) ($job->dispatchDtoPayload['workflow_id'] ?? 0) === $wf->id
                && (int) ($job->dispatchDtoPayload['correlation_id'] ?? 0) === $conversation->id
                && (bool) ($job->dispatchDtoPayload['is_shadow'] ?? false) === true;
        });
    }

    public function test_owner_tag_direct_order_command_cancels_active_workflow_and_bypasses_to_channel_agent(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        $wf = $this->makePublishedInboxWorkflow('wf_owner_takeover_order');

        $channel = InboxChannel::query()->create([
            'code'            => 'zalo-owner-takeover',
            'platform'        => InboxPlatform::ZaloPersonal->value,
            'auth_type'       => 'qr_session',
            'name'            => 'Zalo Nhóm Hoa',
            'default_ai_mode' => ConversationAiMode::AiAuto->value,
            'status'          => 'active',
            'settings_json'   => [
                'ai_workflow_id'      => $wf->id,
                'ai_persona_name'     => 'Hoa',
                'group_reply_mode'    => 'always',
                'human_pause_minutes' => 30,
            ],
            'created_by'      => $admin->id,
        ]);

        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'group_khanh_hoa',
            'display_name'     => 'KHÁNH HÒA',
        ]);

        $conversation = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'thread_type'      => 'group',
            'status'           => 'open',
            'ai_mode'          => ConversationAiMode::AiAuto->value,
        ]);

        // Lượt 1: Khách nhắn hỏi -> mở phiên Workflow và đặt đồng hồ timeout_at
        InboxMessage::query()->create([
            'conversation_id' => $conversation->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'In cho chị tem decal nhựa nha',
            'sent_at'         => now()->subMinutes(5),
        ]);

        $firstRes = app(ConversationAiOrchestrator::class)->handleConversation($conversation->id);
        $this->assertSame($wf->id, $firstRes['workflow_id']);

        /** @var AiWorkflowRun $run */
        $run = AiWorkflowRun::query()->findOrFail((int) $firstRes['workflow_run_id']);
        $this->assertNotNull($run->timeout_at);

        // Lượt 2 (Tình huống B): Chủ shop @tag ra lệnh lên đơn trực tiếp -> hủy run cũ & chạy Agent Hoa full tool
        InboxMessage::query()->create([
            'conversation_id'       => $conversation->id,
            'direction'             => MessageDirection::Outbound->value,
            'sender_type'           => MessageSenderType::Staff->value,
            'message_type'          => MessageType::Text->value,
            'content'               => '@Hoa lên đơn nháp 22 tờ decal nhựa giá 18k/tờ rồi gửi báo giá giúp anh nhé',
            'platform_payload_json' => ['sender_role' => 'owner'],
            'sent_at'               => now(),
        ]);

        $runnerMock = \Mockery::mock(\Modules\AiAgentStudio\Services\AgentStudioRunner::class);
        $runnerMock->shouldReceive('runSync')
            ->once()
            ->andReturn(new \Modules\AiAgentStudio\DTOs\AgentRunResultDto(
                executionId: 'exec-owner-takeover-1',
                agentId: 1,
                agentCode: 'omni_inbox.sales_consultant',
                conversationId: null,
                text: json_encode(['reply_text' => 'Dạ em đã lên đơn nháp và xuất phiếu báo giá rồi ạ!', 'should_reply' => true]),
                structuredData: ['reply_text' => 'Dạ em đã lên đơn nháp và xuất phiếu báo giá rồi ạ!', 'should_reply' => true],
                toolTraces: [],
                aiRunId: null,
            ));
        $this->app->instance(\Modules\AiAgentStudio\Services\AgentStudioRunner::class, $runnerMock);

        $takeoverRes = app(ConversationAiOrchestrator::class)->handleConversation($conversation->id);

        $this->assertSame('auto_sent', $takeoverRes['status']);
        $this->assertArrayNotHasKey('workflow_run_id', $takeoverRes);

        $run->refresh();
        $this->assertSame(WorkflowRunStatus::Cancelled->value, $run->status);
        $this->assertNull($run->timeout_at);
        $this->assertNull($run->timeout_handle);
        $this->assertStringContainsString('tiếp quản lên đơn', (string) $run->last_error);
    }

    public function test_owner_tag_spec_supplement_without_order_command_stays_in_workflow(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        $wf = $this->makePublishedInboxWorkflow('wf_owner_spec_supplement');

        $channel = InboxChannel::query()->create([
            'code'            => 'zalo-owner-spec',
            'platform'        => InboxPlatform::ZaloPersonal->value,
            'auth_type'       => 'qr_session',
            'name'            => 'Zalo Nhóm Spec',
            'default_ai_mode' => ConversationAiMode::AiAuto->value,
            'status'          => 'active',
            'settings_json'   => [
                'ai_workflow_id'      => $wf->id,
                'ai_persona_name'     => 'Hoa',
                'group_reply_mode'    => 'always',
                'human_pause_minutes' => 30,
            ],
            'created_by'      => $admin->id,
        ]);

        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'group_spec_only',
            'display_name'     => 'Nhóm Khách Spec',
        ]);

        $conversation = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'thread_type'      => 'group',
            'status'           => 'open',
            'ai_mode'          => ConversationAiMode::AiAuto->value,
        ]);

        // Chủ shop chỉ @tag bổ sung thông số (Tình huống A) -> vẫn đi vào Workflow, KHÔNG bypass sang Agent tự do
        InboxMessage::query()->create([
            'conversation_id'       => $conversation->id,
            'direction'             => MessageDirection::Outbound->value,
            'sender_type'           => MessageSenderType::Staff->value,
            'message_type'          => MessageType::Text->value,
            'content'               => '@Hoa decal nhựa 7x5cm 500 tem nhé',
            'platform_payload_json' => ['sender_role' => 'owner'],
            'sent_at'               => now(),
        ]);

        $runnerMock = \Mockery::mock(\Modules\AiAgentStudio\Services\AgentStudioRunner::class);
        $runnerMock->shouldNotReceive('runSync');
        $this->app->instance(\Modules\AiAgentStudio\Services\AgentStudioRunner::class, $runnerMock);

        $res = app(ConversationAiOrchestrator::class)->handleConversation($conversation->id);

        $this->assertSame('draft_saved', $res['status']);
        $this->assertSame($wf->id, $res['workflow_id']);
        $this->assertStringContainsString('decal nhựa 7x5cm 500 tem', (string) $conversation->fresh()->pending_ai_draft_text);
    }

    public function test_owner_tag_southern_vietnamese_send_order_command_bypasses_workflow(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        $wf = $this->makePublishedInboxWorkflow('wf_owner_goi_don');

        $channel = InboxChannel::query()->create([
            'code'            => 'zalo-owner-goi-don',
            'platform'        => InboxPlatform::ZaloPersonal->value,
            'auth_type'       => 'qr_session',
            'name'            => 'Zalo Nhóm Gởi Đơn',
            'default_ai_mode' => ConversationAiMode::AiAuto->value,
            'status'          => 'active',
            'settings_json'   => [
                'ai_workflow_id'      => $wf->id,
                'ai_persona_name'     => 'Hoa',
                'group_reply_mode'    => 'always',
                'human_pause_minutes' => 30,
            ],
            'created_by'      => $admin->id,
        ]);

        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'group_goi_don',
            'display_name'     => 'KHÁCH MI NGUYỄN',
        ]);

        $conversation = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'thread_type'      => 'group',
            'status'           => 'open',
            'ai_mode'          => ConversationAiMode::AiAuto->value,
        ]);

        InboxMessage::query()->create([
            'conversation_id'       => $conversation->id,
            'direction'             => MessageDirection::Outbound->value,
            'sender_type'           => MessageSenderType::Staff->value,
            'message_type'          => MessageType::Text->value,
            'content'               => '@Hoa - Malibu Print gởi đơn đặt hàng cho khách luôn em',
            'platform_payload_json' => ['sender_role' => 'owner'],
            'sent_at'               => now(),
        ]);

        $runnerMock = \Mockery::mock(\Modules\AiAgentStudio\Services\AgentStudioRunner::class);
        $runnerMock->shouldReceive('runSync')
            ->once()
            ->andReturn(new \Modules\AiAgentStudio\DTOs\AgentRunResultDto(
                executionId: 'exec-owner-goi-don-1',
                agentId: 1,
                agentCode: 'omni_inbox.sales_consultant',
                conversationId: null,
                text: json_encode(['reply_text' => 'Dạ em gửi đơn đặt hàng cho anh/chị xem lại nhé!', 'should_reply' => true]),
                structuredData: ['reply_text' => 'Dạ em gửi đơn đặt hàng cho anh/chị xem lại nhé!', 'should_reply' => true],
                toolTraces: [],
                aiRunId: null,
            ));
        $this->app->instance(\Modules\AiAgentStudio\Services\AgentStudioRunner::class, $runnerMock);

        $res = app(ConversationAiOrchestrator::class)->handleConversation($conversation->id);

        $this->assertSame('auto_sent', $res['status']);
        $this->assertArrayNotHasKey('workflow_run_id', $res);
    }
}
