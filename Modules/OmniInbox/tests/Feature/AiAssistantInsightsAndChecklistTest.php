<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Modules\AiAgentStudio\Agents\DynamicJsonSchemaBuilder;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\DTOs\AgentRunResultDto;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\Identity\Models\User;
use Modules\OmniInbox\Ai\Presets\SalesConsultantPreset;
use Modules\OmniInbox\DTOs\InboundMessageDto;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Jobs\ProcessInboundDebounceJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\ConversationAiOrchestrator;
use Modules\OmniInbox\Services\ConversationWorkChecklistService;
use Modules\OmniInbox\Services\InboundMessageIngestService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test trọn luồng AI Assistant (`ai_insights_json`),
 * phân vùng offline trước/sau dấu kẹp, Phương án A (`analysisOnly`),
 * Bộ sườn Công việc 3 chặng (`manual_override`) và Ghi chú nội bộ.
 * =====================================================================
 */
class AiAssistantInsightsAndChecklistTest extends TestCase
{
    use RefreshDatabase;

    private function adminUser(): User
    {
        static $seq = 0;
        $seq++;

        return User::query()->create([
            'name'     => "AI Assistant Admin {$seq}",
            'email'    => "ai-assistant-admin-{$seq}@example.test",
            'password' => Hash::make('secret123'),
        ]);
    }

    /**
     * @return array{channel: InboxChannel, contact: InboxContact, conversation: InboxConversation}
     */
    private function seedConversation(array $convOverrides = []): array
    {
        static $seq = 0;
        $seq++;

        $channel = InboxChannel::query()->create([
            'name'                => "Fanpage AI Assistant {$seq}",
            'code'                => "fp_ai_assistant_{$seq}",
            'platform'            => InboxPlatform::FacebookMessenger->value,
            'external_account_id' => "PAGE_AIA_{$seq}",
            'status'              => ChannelStatus::Active->value,
            'default_ai_mode'     => ConversationAiMode::AiDraft->value,
        ]);

        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::FacebookMessenger->value,
            'external_user_id' => "PSID_AIA_{$seq}",
            'display_name'     => "Khách AI Assistant {$seq}",
            'phone'            => '0908111222',
        ]);

        $conversation = InboxConversation::query()->create(array_merge([
            'inbox_channel_id'         => $channel->id,
            'inbox_contact_id'         => $contact->id,
            'status'                   => 'open',
            'ai_mode'                  => ConversationAiMode::AiDraft->value,
            'unread_count'             => 2,
            'last_customer_message_at' => now()->subMinutes(5),
            'last_message_at'          => now()->subMinutes(5),
        ], $convOverrides));

        return compact('channel', 'contact', 'conversation');
    }

    private function addMessage(
        InboxConversation $conversation,
        string $direction,
        string $senderType,
        string $content,
        int $minutesAgo = 5,
    ): InboxMessage {
        return InboxMessage::query()->create([
            'conversation_id' => $conversation->id,
            'direction'       => $direction,
            'sender_type'     => $senderType,
            'message_type'    => MessageType::Text->value,
            'content'         => $content,
            'delivery_status' => MessageDeliveryStatus::Sent->value,
            'sent_at'         => now()->subMinutes($minutesAgo),
        ]);
    }

    public function test_sales_consultant_preset_schema_builds_cleanly_with_dynamic_json_schema_builder(): void
    {
        $factory = new JsonSchemaTypeFactory();
        $fields = DynamicJsonSchemaBuilder::build($factory, SalesConsultantPreset::structuredOutputSchema());

        $this->assertArrayHasKey('should_reply', $fields);
        $this->assertArrayHasKey('silence_reason', $fields);
        $this->assertArrayHasKey('reply_text', $fields);
        $this->assertArrayHasKey('summary', $fields);
        $this->assertArrayHasKey('stage_updates', $fields);
        $this->assertArrayHasKey('next_actions', $fields);
    }

    public function test_offline_delta_prompt_splits_seen_and_unseen_and_persists_insights_after_approve_draft(): void
    {
        Queue::fake();
        $admin = $this->adminUser();
        Sanctum::actingAs($admin, ['*']);

        ['conversation' => $conv] = $this->seedConversation();

        $m1 = $this->addMessage($conv, MessageDirection::Inbound->value, MessageSenderType::Customer->value, 'Chào shop, bên mình in túi giấy không?', 90);
        $m2 = $this->addMessage($conv, MessageDirection::Outbound->value, MessageSenderType::Staff->value, 'Dạ có ạ, anh cần số lượng bao nhiêu?', 85);

        $conv->forceFill([
            'staff_last_seen_message_id' => $m2->id,
            'staff_last_seen_at'         => now()->subMinutes(80),
        ])->save();

        $m3 = $this->addMessage($conv, MessageDirection::Inbound->value, MessageSenderType::Customer->value, 'Mình cần 1.000 túi kraft ép kim vàng.', 20);
        $m4 = $this->addMessage($conv, MessageDirection::Inbound->value, MessageSenderType::Customer->value, 'Giao về Q.1 trước thứ 6 nhé.', 10);

        $capturedPrompt = '';
        $mockRunner = $this->createMock(AgentStudioRunner::class);
        $mockRunner->expects($this->once())
            ->method('runSync')
            ->willReturnCallback(function (AgentRunInputDto $input) use (&$capturedPrompt): AgentRunResultDto {
                $capturedPrompt = $input->prompt;

                return new AgentRunResultDto(
                    executionId: 301,
                    agentId: 1,
                    agentCode: SalesConsultantPreset::CODE,
                    conversationId: null,
                    text: '',
                    structuredData: [
                        'reply_text'    => 'Dạ bên em nhận in 1.000 túi kraft ép kim vàng giao Q.1 trước thứ 6 ạ!',
                        'summary'       => 'Khách chốt nhu cầu 1.000 túi kraft ép kim vàng và yêu cầu giao Q.1 trước thứ 6.',
                        'stage_updates' => [
                            ConversationWorkChecklistService::STAGE_COLLECT_INFO  => true,
                            ConversationWorkChecklistService::STAGE_CONSULT_CLOSE => false,
                            ConversationWorkChecklistService::STAGE_AFTER_SALES   => false,
                        ],
                        'next_actions'  => [
                            [
                                'title'     => 'Gửi báo giá chi tiết 1.000 túi kraft ép kim vàng và xác nhận tiến độ giao thứ 6.',
                                'stage_key' => ConversationWorkChecklistService::STAGE_CONSULT_CLOSE,
                                'category'  => 'sales',
                                'priority'  => 'high',
                            ],
                        ],
                    ],
                    toolTraces: [],
                    aiRunId: 701,
                    usage: ['input_tokens' => 200, 'output_tokens' => 110, 'total_tokens' => 310],
                );
            });

        $this->app->instance(AgentStudioRunner::class, $mockRunner);

        /** @var ConversationAiOrchestrator $orchestrator */
        $orchestrator = app(ConversationAiOrchestrator::class);
        $result = $orchestrator->handleConversation(
            conversationId: $conv->id,
            forceDraftOnly: true,
            initiatorUserId: $admin->id,
        );

        $this->assertSame('draft_saved', $result['status']);
        $this->assertStringContainsString('[ĐÃ XEM TRƯỚC ĐÓ]', $capturedPrompt);
        $this->assertStringContainsString('[PHÁT SINH KHI NHÂN VIÊN CHƯA XEM]', $capturedPrompt);
        $this->assertStringContainsString('BỘ SƯỜN CÔNG VIỆC 3 CHẶNG', $capturedPrompt);
        $this->assertStringContainsString($m1->content, $capturedPrompt);
        $this->assertStringContainsString($m3->content, $capturedPrompt);

        $conv->refresh();
        $this->assertSame('Dạ bên em nhận in 1.000 túi kraft ép kim vàng giao Q.1 trước thứ 6 ạ!', $conv->pending_ai_draft_text);
        $this->assertSame($m3->id, $conv->ai_insights_json['window_from_message_id']);
        $this->assertSame($m4->id, $conv->ai_insights_json['window_to_message_id']);
        $this->assertSame(2, $conv->ai_insights_json['delta_messages_count']);
        $this->assertCount(1, $conv->ai_insights_json['next_actions']);

        // Duyệt gửi nháp -> xóa pending_ai_draft_text NHƯNG ai_insights_json vẫn giữ nguyên!
        $approveRes = $this->postJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/ai-draft/approve")
            ->assertStatus(202);

        $conv->refresh();
        $this->assertNull($conv->pending_ai_draft_text);
        $this->assertSame(
            'Khách chốt nhu cầu 1.000 túi kraft ép kim vàng và yêu cầu giao Q.1 trước thứ 6.',
            $conv->ai_insights_json['summary'],
        );
        $this->assertSame(1, $approveRes->json('data.conversation.work_checklist.completed_stages_count'));
    }

    public function test_option_a_inbound_in_human_takeover_dispatches_analysis_only_and_updates_insights_without_sending(): void
    {
        Queue::fake();
        $admin = $this->adminUser();

        ['channel' => $channel, 'contact' => $contact, 'conversation' => $conv] = $this->seedConversation([
            'ai_mode'               => ConversationAiMode::HumanTakeover->value,
            'pending_ai_draft_text' => 'Bản nháp cũ đang giữ nguyên',
        ]);

        // Khách nhắn tin mới khi hội thoại đang human_takeover -> vẫn đẩy job debounce với analysisOnly = true
        $ingest = app(InboundMessageIngestService::class);
        $ingest->ingest($channel, new InboundMessageDto(
            externalUserId: $contact->external_user_id,
            externalMessageId: 'm_opt_a_1',
            content: 'Em ơi gửi lại giúp chị số tài khoản đặt cọc nhé',
            sentAt: now()->toImmutable(),
            senderDisplayName: $contact->display_name,
        ));

        $conv->refresh();
        Queue::assertPushed(ProcessInboundDebounceJob::class, function (ProcessInboundDebounceJob $job) use ($conv): bool {
            return $job->conversationId === $conv->id
                && $job->debounceToken === $conv->debounce_token
                && $job->analysisOnly === true;
        });

        $mockRunner = $this->createMock(AgentStudioRunner::class);
        $mockRunner->expects($this->once())
            ->method('runSync')
            ->willReturn(new AgentRunResultDto(
                executionId: 302,
                agentId: 1,
                agentCode: SalesConsultantPreset::CODE,
                conversationId: null,
                text: '',
                structuredData: [
                    'reply_text'    => '',
                    'summary'       => 'Khách xin lại số tài khoản để chuyển tiền đặt cọc ngay.',
                    'stage_updates' => [
                        ConversationWorkChecklistService::STAGE_COLLECT_INFO  => true,
                        ConversationWorkChecklistService::STAGE_CONSULT_CLOSE => true,
                        ConversationWorkChecklistService::STAGE_AFTER_SALES   => false,
                    ],
                    'next_actions'  => [
                        [
                            'title'     => 'Gửi thông tin số tài khoản công ty và xác nhận tiền cọc 50%.',
                            'stage_key' => ConversationWorkChecklistService::STAGE_CONSULT_CLOSE,
                            'category'  => 'sales',
                            'priority'  => 'high',
                        ],
                    ],
                ],
                toolTraces: [],
                aiRunId: 702,
                usage: ['input_tokens' => 150, 'output_tokens' => 90, 'total_tokens' => 240],
            ));

        $this->app->instance(AgentStudioRunner::class, $mockRunner);

        $beforeMsgCount = $conv->messages()->count();
        $result = app(ConversationAiOrchestrator::class)->handleConversation(
            conversationId: $conv->id,
            expectedDebounceToken: $conv->debounce_token,
            initiatorUserId: $admin->id,
            analysisOnly: true,
        );

        $this->assertSame('insights_updated', $result['status']);
        $conv->refresh();
        $this->assertSame($beforeMsgCount, $conv->messages()->count());
        $this->assertSame('Bản nháp cũ đang giữ nguyên', $conv->pending_ai_draft_text);
        $this->assertSame('Khách xin lại số tài khoản để chuyển tiền đặt cọc ngay.', $conv->ai_insights_json['summary']);
    }

    public function test_refresh_insights_respects_staff_manual_override_on_work_stages(): void
    {
        $admin = $this->adminUser();
        Sanctum::actingAs($admin, ['*']);

        ['conversation' => $conv] = $this->seedConversation();
        $this->addMessage($conv, MessageDirection::Inbound->value, MessageSenderType::Customer->value, 'Cho mình báo giá 500 tem decal', 5);

        // Nhân viên chủ động tick hoàn thành Chặng 1 -> khóa manual_override = true
        $this->patchJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/work-checklist/stages/collect_customer_info", [
            'done' => true,
        ])
            ->assertOk()
            ->assertJsonPath('data.work_checklist.stages.0.done', true)
            ->assertJsonPath('data.work_checklist.stages.0.source', 'staff')
            ->assertJsonPath('data.work_checklist.stages.0.manual_override', true);

        // AI phân tích lại và cố trả về collect_customer_info = false, consult_and_close = true
        $mockRunner = $this->createMock(AgentStudioRunner::class);
        $mockRunner->expects($this->once())
            ->method('runSync')
            ->willReturn(new AgentRunResultDto(
                executionId: 303,
                agentId: 1,
                agentCode: SalesConsultantPreset::CODE,
                conversationId: null,
                text: '',
                structuredData: [
                    'reply_text'    => '',
                    'summary'       => 'Khách hỏi báo giá 500 tem decal.',
                    'stage_updates' => [
                        ConversationWorkChecklistService::STAGE_COLLECT_INFO  => false,
                        ConversationWorkChecklistService::STAGE_CONSULT_CLOSE => true,
                        ConversationWorkChecklistService::STAGE_AFTER_SALES   => false,
                    ],
                    'next_actions'  => [
                        [
                            'title'     => 'Xác nhận mẫu in và hẹn lịch giao.',
                            'stage_key' => ConversationWorkChecklistService::STAGE_AFTER_SALES,
                            'category'  => 'ops',
                            'priority'  => 'normal',
                        ],
                    ],
                ],
                toolTraces: [],
                aiRunId: 703,
                usage: ['input_tokens' => 140, 'output_tokens' => 85, 'total_tokens' => 225],
            ));

        $this->app->instance(AgentStudioRunner::class, $mockRunner);

        $refreshRes = $this->postJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/ai-insights/refresh")
            ->assertOk();

        // Chặng 1 vẫn giữ nguyên true (nhân viên chốt tay), Chặng 2 được AI tự bật true
        $refreshRes
            ->assertJsonPath('data.conversation.work_checklist.stages.0.done', true)
            ->assertJsonPath('data.conversation.work_checklist.stages.0.source', 'staff')
            ->assertJsonPath('data.conversation.work_checklist.stages.0.manual_override', true)
            ->assertJsonPath('data.conversation.work_checklist.stages.1.done', true)
            ->assertJsonPath('data.conversation.work_checklist.stages.1.source', 'ai')
            ->assertJsonPath('data.conversation.work_checklist.completed_stages_count', 2)
            ->assertJsonPath('data.conversation.ai_insights_json.summary', 'Khách hỏi báo giá 500 tem decal.');
    }

    public function test_extra_work_tasks_and_internal_notes_persist_per_conversation(): void
    {
        $admin = $this->adminUser();
        Sanctum::actingAs($admin, ['*']);

        ['conversation' => $convA] = $this->seedConversation();
        ['conversation' => $convB] = $this->seedConversation();

        // Thêm công việc phát sinh vào hội thoại A
        $addTaskRes = $this->postJson("/api/v1/admin/omni-inbox/conversations/{$convA->id}/work-checklist/tasks", [
            'title' => 'Kiểm tra file vector logo trước khi bình bài',
        ])->assertOk();

        $taskId = $addTaskRes->json('data.work_checklist.extra_tasks.0.id');
        $this->assertNotEmpty($taskId);
        $this->assertFalse($addTaskRes->json('data.work_checklist.extra_tasks.0.done'));

        // Đảo trạng thái công việc
        $this->patchJson("/api/v1/admin/omni-inbox/conversations/{$convA->id}/work-checklist/tasks/{$taskId}/toggle")
            ->assertOk()
            ->assertJsonPath('data.work_checklist.extra_tasks.0.done', true);

        // Thêm ghi chú nội bộ vào hội thoại A
        $addNoteRes = $this->postJson("/api/v1/admin/omni-inbox/conversations/{$convA->id}/notes", [
            'content' => 'Khách VIP đặt định kỳ hàng tháng, ưu tiên duyệt maket sớm.',
        ])->assertOk();

        $noteId = $addNoteRes->json('data.internal_notes.0.id');
        $this->assertNotEmpty($noteId);
        $this->assertSame($admin->name, $addNoteRes->json('data.internal_notes.0.user_name'));

        // Hội thoại B hoàn toàn độc lập (không bị dính task/note của A)
        $this->getJson("/api/v1/admin/omni-inbox/conversations/{$convB->id}?mark_seen=0")
            ->assertOk()
            ->assertJsonCount(0, 'data.work_checklist.extra_tasks')
            ->assertJsonCount(0, 'data.internal_notes');

        // Xóa task & note trên A
        $this->deleteJson("/api/v1/admin/omni-inbox/conversations/{$convA->id}/work-checklist/tasks/{$taskId}")
            ->assertOk()
            ->assertJsonCount(0, 'data.work_checklist.extra_tasks');

        $this->deleteJson("/api/v1/admin/omni-inbox/conversations/{$convA->id}/notes/{$noteId}")
            ->assertOk()
            ->assertJsonCount(0, 'data.internal_notes');
    }
}
