<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Modules\AiAgentStudio\DTOs\AgentRunResultDto;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\Identity\Models\User;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\ConversationAiOrchestrator;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test cơ chế "dấu kẹp trang" (`staff_last_seen_message_id`)
 * cho OmniInbox.
 * =====================================================================
 *
 * Kiểm chứng:
 * 1. Polling ngầm (`GET /conversations/{id}?mark_seen=0`) không làm dịch dấu kẹp
 *    và không reset `unread_count`.
 * 2. Chủ động mở hội thoại (`mark_seen=1`) & `POST /mark-seen` tiến dấu kẹp đơn điệu
 *    (không bao giờ lùi khi truyền `up_to_message_id` cũ hơn).
 * 3. Nhân viên gửi tin (`sendMessage`) và duyệt nháp AI (`approveDraft`) tự đẩy dấu kẹp.
 * 4. `AI Auto` trả lời lúc nhân viên offline giữ nguyên `staff_last_seen_message_id`
 *    và `unread_count`, tính đúng số tin phát sinh chưa xem.
 * 5. Hội thoại cũ (`staff_last_seen_message_id = null`) tự fallback theo tin nhân viên cuối
 *    cả trên danh sách (`GET /conversations`) lẫn chi tiết.
 * =====================================================================
 */
class ConversationSeenWatermarkTest extends TestCase
{
    use RefreshDatabase;

    private function adminUser(): User
    {
        static $seq = 0;
        $seq++;

        return User::query()->create([
            'name'     => "Watermark Admin {$seq}",
            'email'    => "watermark-admin-{$seq}@example.test",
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
            'name'                => "Fanpage Watermark {$seq}",
            'code'                => "fp_watermark_{$seq}",
            'platform'            => InboxPlatform::FacebookMessenger->value,
            'external_account_id' => "PAGE_WM_{$seq}",
            'status'              => ChannelStatus::Active->value,
            'default_ai_mode'     => ConversationAiMode::AiDraft->value,
        ]);

        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::FacebookMessenger->value,
            'external_user_id' => "PSID_WM_{$seq}",
            'display_name'     => "Khách Watermark {$seq}",
        ]);

        $conversation = InboxConversation::query()->create(array_merge([
            'inbox_channel_id'         => $channel->id,
            'inbox_contact_id'         => $contact->id,
            'status'                   => 'open',
            'ai_mode'                  => ConversationAiMode::AiDraft->value,
            'unread_count'             => 2,
            'last_customer_message_at' => now()->subMinutes(10),
            'last_message_at'          => now()->subMinutes(10),
        ], $convOverrides));

        return compact('channel', 'contact', 'conversation');
    }

    private function addMessage(
        InboxConversation $conversation,
        string $direction,
        string $senderType,
        string $content,
    ): InboxMessage {
        return InboxMessage::query()->create([
            'conversation_id' => $conversation->id,
            'direction'       => $direction,
            'sender_type'     => $senderType,
            'message_type'    => MessageType::Text->value,
            'content'         => $content,
            'delivery_status' => MessageDeliveryStatus::Sent->value,
            'sent_at'         => now(),
        ]);
    }

    public function test_polling_with_mark_seen_zero_preserves_watermark_and_unread_while_mark_seen_advances_monotonically(): void
    {
        Sanctum::actingAs($this->adminUser(), ['*']);
        ['conversation' => $conv] = $this->seedConversation(['unread_count' => 2]);

        $m1 = $this->addMessage($conv, MessageDirection::Inbound->value, MessageSenderType::Customer->value, 'Chào shop');
        $m2 = $this->addMessage($conv, MessageDirection::Outbound->value, MessageSenderType::Staff->value, 'Dạ em chào anh');
        $conv->forceFill([
            'staff_last_seen_message_id' => $m2->id,
            'staff_last_seen_at'         => now()->subHour(),
        ])->save();

        $m3 = $this->addMessage($conv, MessageDirection::Inbound->value, MessageSenderType::Customer->value, 'Báo giá giúp em 500 tem');
        $m4 = $this->addMessage($conv, MessageDirection::Inbound->value, MessageSenderType::Customer->value, 'Loại decal vỡ ạ');

        // Polling ngầm mark_seen=0 -> không dịch dấu kẹp, không xóa unread_count
        $this->getJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}?mark_seen=0")
            ->assertOk()
            ->assertJsonPath('data.unread_count', 2)
            ->assertJsonPath('data.staff_last_seen_message_id', $m2->id)
            ->assertJsonPath('data.unseen_since_checkpoint_count', 2);

        $conv->refresh();
        $this->assertSame($m2->id, $conv->staff_last_seen_message_id);
        $this->assertSame(2, $conv->unread_count);

        // Chủ động đánh dấu đã xem tới m3
        $this->postJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/mark-seen", [
            'up_to_message_id' => $m3->id,
        ])
            ->assertOk()
            ->assertJsonPath('data.staff_last_seen_message_id', $m3->id)
            ->assertJsonPath('data.unread_count', 0)
            ->assertJsonPath('data.unseen_since_checkpoint_count', 1);

        // Không được phép lùi dấu kẹp về m1
        $this->postJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/mark-seen", [
            'up_to_message_id' => $m1->id,
        ])
            ->assertOk()
            ->assertJsonPath('data.staff_last_seen_message_id', $m3->id);

        // Mở xem bình thường (mark_seen=1) -> tiến lên m4
        $this->getJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}?mark_seen=1")
            ->assertOk()
            ->assertJsonPath('data.staff_last_seen_message_id', $m4->id)
            ->assertJsonPath('data.unseen_since_checkpoint_count', 0);
    }

    public function test_staff_send_message_and_approve_draft_advance_staff_last_seen_watermark(): void
    {
        Queue::fake();
        Sanctum::actingAs($this->adminUser(), ['*']);

        ['conversation' => $conv] = $this->seedConversation([
            'unread_count'          => 1,
            'pending_ai_draft_text' => 'Dạ bên em gửi bảng giá 500 tem decal vỡ ạ.',
        ]);

        $inbound = $this->addMessage($conv, MessageDirection::Inbound->value, MessageSenderType::Customer->value, 'Cho em xem giá');

        $sendRes = $this->postJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/messages", [
            'content' => 'Dạ anh cho em xin kích thước tem nhé!',
        ])->assertStatus(202);

        $staffMsgId = (int) $sendRes->json('data.id');
        $conv->refresh();
        $this->assertSame($staffMsgId, $conv->staff_last_seen_message_id);
        $this->assertNotNull($conv->staff_last_seen_at);
        $this->assertGreaterThan($inbound->id, $conv->staff_last_seen_message_id);

        // Khách nhắn tiếp rồi nhân viên duyệt nháp AI -> dấu kẹp tiến tới tin duyệt nháp
        $this->addMessage($conv, MessageDirection::Inbound->value, MessageSenderType::Customer->value, '5x5cm em nhé');
        $conv->forceFill([
            'unread_count'          => 1,
            'pending_ai_draft_text' => 'Dạ kích thước 5x5cm bên em báo giá 250k/500 tem ạ.',
        ])->save();

        $approveRes = $this->postJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/ai-draft/approve")
            ->assertStatus(202);

        $approvedMsgId = (int) $approveRes->json('data.message.id');
        $conv->refresh();
        $this->assertSame($approvedMsgId, $conv->staff_last_seen_message_id);
        $this->assertSame(0, $conv->unread_count);
    }

    public function test_ai_auto_reply_does_not_advance_staff_watermark_or_clear_unread(): void
    {
        Queue::fake();
        $admin = $this->adminUser();

        ['conversation' => $conv] = $this->seedConversation([
            'ai_mode'                  => ConversationAiMode::AiAuto->value,
            'unread_count'             => 1,
            'last_customer_message_at' => now()->subMinutes(5),
        ]);

        $seenMsg = $this->addMessage($conv, MessageDirection::Outbound->value, MessageSenderType::Staff->value, 'Em chào anh ạ');
        $conv->forceFill([
            'staff_last_seen_message_id' => $seenMsg->id,
            'staff_last_seen_at'         => now()->subHours(2),
        ])->save();

        $this->addMessage($conv, MessageDirection::Inbound->value, MessageSenderType::Customer->value, 'Shop có in tem tròn không?');

        $mockRunner = $this->createMock(AgentStudioRunner::class);
        $mockRunner->expects($this->once())
            ->method('runSync')
            ->willReturn(new AgentRunResultDto(
                executionId: 101,
                agentId: 1,
                agentCode: 'omni_inbox.sales_consultant',
                conversationId: null,
                text: 'Dạ bên em có nhận in tem tròn mọi kích thước ạ!',
                structuredData: null,
                toolTraces: [],
                aiRunId: 501,
                usage: ['input_tokens' => 100, 'output_tokens' => 30, 'total_tokens' => 130],
            ));

        $this->app->instance(AgentStudioRunner::class, $mockRunner);

        /** @var ConversationAiOrchestrator $orchestrator */
        $orchestrator = app(ConversationAiOrchestrator::class);
        $result = $orchestrator->handleConversation(
            conversationId: $conv->id,
            expectedDebounceToken: null,
            forceDraftOnly: false,
            initiatorUserId: $admin->id,
        );

        $this->assertSame('auto_sent', $result['status']);

        $conv->refresh();
        // Dấu kẹp nhân viên vẫn giữ nguyên ở $seenMsg->id, unread_count vẫn là 1
        $this->assertSame($seenMsg->id, $conv->staff_last_seen_message_id);
        $this->assertSame(1, $conv->unread_count);

        Sanctum::actingAs($admin, ['*']);
        // Có 2 tin phát sinh sau dấu kẹp (1 tin khách + 1 tin AI Auto trả lời)
        $this->getJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}?mark_seen=0")
            ->assertOk()
            ->assertJsonPath('data.staff_last_seen_message_id', $seenMsg->id)
            ->assertJsonPath('data.unread_count', 1)
            ->assertJsonPath('data.unseen_since_checkpoint_count', 2);
    }

    public function test_legacy_conversation_without_watermark_falls_back_to_last_staff_message_on_index_and_show(): void
    {
        Sanctum::actingAs($this->adminUser(), ['*']);
        ['conversation' => $conv] = $this->seedConversation([
            'staff_last_seen_message_id' => null,
            'staff_last_seen_at'         => null,
            'unread_count'               => 2,
        ]);

        $this->addMessage($conv, MessageDirection::Inbound->value, MessageSenderType::Customer->value, 'Tin cũ 1');
        $this->addMessage($conv, MessageDirection::Outbound->value, MessageSenderType::Staff->value, 'Nhân viên trả lời cũ');
        $this->addMessage($conv, MessageDirection::Inbound->value, MessageSenderType::Customer->value, 'Tin mới 1');
        $this->addMessage($conv, MessageDirection::Outbound->value, MessageSenderType::AiAuto->value, 'AI tự trả lời mới');

        // Trên danh sách index: fallback tính đúng 2 tin phát sinh sau tin nhân viên cuối
        $listRes = $this->getJson('/api/v1/admin/omni-inbox/conversations')
            ->assertOk();

        $item = collect($listRes->json('data.items'))->firstWhere('id', $conv->id);
        $this->assertNotNull($item);
        $this->assertNull($item['staff_last_seen_message_id']);
        $this->assertSame(2, $item['unseen_since_checkpoint_count']);

        // Trên show?mark_seen=0: cũng tính đúng 2 tin chưa xem
        $this->getJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}?mark_seen=0")
            ->assertOk()
            ->assertJsonPath('data.unseen_since_checkpoint_count', 2);
    }

    public function test_ai_draft_endpoints_preserve_linked_threads_metadata(): void
    {
        Queue::fake();
        Sanctum::actingAs($this->adminUser(), ['*']);

        $fbChannel = InboxChannel::query()->create([
            'name'                => 'Fanpage Group',
            'code'                => 'fp_group_draft',
            'platform'            => InboxPlatform::FacebookMessenger->value,
            'external_account_id' => 'PAGE_GRP_1',
            'status'              => ChannelStatus::Active->value,
            'default_ai_mode'     => ConversationAiMode::AiDraft->value,
        ]);

        $zaloChannel = InboxChannel::query()->create([
            'name'                => 'Zalo Group',
            'code'                => 'zalo_group_draft',
            'platform'            => InboxPlatform::ZaloOa->value,
            'external_account_id' => 'OA_GRP_1',
            'status'              => ChannelStatus::Active->value,
            'default_ai_mode'     => ConversationAiMode::AiDraft->value,
        ]);

        $fbContact = InboxContact::query()->create([
            'inbox_channel_id' => $fbChannel->id,
            'platform'         => InboxPlatform::FacebookMessenger->value,
            'external_user_id' => 'PSID_GRP_1',
            'display_name'     => 'Khách Gộp Kênh',
            'phone'            => '0909123456',
        ]);

        $zaloContact = InboxContact::query()->create([
            'inbox_channel_id' => $zaloChannel->id,
            'platform'         => InboxPlatform::ZaloOa->value,
            'external_user_id' => 'ZUID_GRP_1',
            'display_name'     => 'Khách Gộp Kênh - Zalo',
            'phone'            => '0909123456',
        ]);

        $fbConv = InboxConversation::query()->create([
            'inbox_channel_id'         => $fbChannel->id,
            'inbox_contact_id'         => $fbContact->id,
            'status'                   => 'open',
            'ai_mode'                  => ConversationAiMode::AiDraft->value,
            'last_customer_message_at' => now()->subMinutes(5),
            'last_message_at'          => now()->subMinutes(5),
        ]);

        InboxConversation::query()->create([
            'inbox_channel_id'         => $zaloChannel->id,
            'inbox_contact_id'         => $zaloContact->id,
            'status'                   => 'open',
            'ai_mode'                  => ConversationAiMode::AiDraft->value,
            'last_customer_message_at' => now()->subMinutes(10),
            'last_message_at'          => now()->subMinutes(10),
        ]);

        $this->addMessage($fbConv, MessageDirection::Inbound->value, MessageSenderType::Customer->value, 'Báo giá tem nhãn giúp chị');

        $mockRunner = $this->createMock(AgentStudioRunner::class);
        $mockRunner->expects($this->once())
            ->method('runSync')
            ->willReturn(new AgentRunResultDto(
                executionId: 202,
                agentId: 1,
                agentCode: 'omni_inbox.sales_consultant',
                conversationId: null,
                text: 'Dạ bên em gửi chị bảng giá tem nhãn ạ.',
                structuredData: null,
                toolTraces: [],
                aiRunId: 602,
                usage: ['input_tokens' => 80, 'output_tokens' => 25, 'total_tokens' => 105],
            ));

        $this->app->instance(AgentStudioRunner::class, $mockRunner);

        $genRes = $this->postJson("/api/v1/admin/omni-inbox/conversations/{$fbConv->id}/ai-draft/generate")
            ->assertOk();

        $this->assertCount(2, $genRes->json('data.conversation.linked_threads'));

        $approveRes = $this->postJson("/api/v1/admin/omni-inbox/conversations/{$fbConv->id}/ai-draft/approve")
            ->assertStatus(202);

        $this->assertCount(2, $approveRes->json('data.conversation.linked_threads'));

        $discardRes = $this->deleteJson("/api/v1/admin/omni-inbox/conversations/{$fbConv->id}/ai-draft")
            ->assertOk();

        $this->assertCount(2, $discardRes->json('data.linked_threads'));
    }
}
