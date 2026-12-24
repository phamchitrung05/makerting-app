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
}
