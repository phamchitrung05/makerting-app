<?php

namespace Modules\OmniInbox\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\Identity\Models\User;
use Modules\OmniInbox\Ai\Tools\EscalateToStaffTool;
use Modules\OmniInbox\Ai\Tools\UpdateContactInfoTool;
use Modules\OmniInbox\DTOs\InboundMessageDto;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\ConversationOutcome;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Events\InboxRealtimeBroadcast;
use Modules\OmniInbox\Jobs\DistillConversationLearningJob;
use Modules\OmniInbox\Jobs\ProcessInboundDebounceJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\InboundMessageIngestService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử T3.1 & T3.2 — Cô lập hoàn toàn Phòng Train AI
 * (`is_training = true`) khỏi thống kê khách, tạm dừng AI, học thụ động
 * và ghi dữ liệu CRM / TaskCenter.
 * =====================================================================
 */
class OmniInboxTrainingRoomIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function createChannel(string $suffix): InboxChannel
    {
        return InboxChannel::query()->create([
            'code'                => "train_iso_{$suffix}",
            'name'                => "Kênh Train Iso {$suffix}",
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'external_channel_id' => 'zalo_bot_uid',
            'status'              => ChannelStatus::Active->value,
            'ai_mode'             => ConversationAiMode::AiAuto->value,
            'settings_json'       => [
                'owner_zalo_uids' => ['owner_uid_1'],
            ],
        ]);
    }

    /**
     * CHỨC NĂNG: Kiểm tra migration `is_training` tồn tại, mặc định false và scope `nonTraining()` hoạt động đúng.
     */
    public function test_t3_1_is_training_column_exists_and_scopes_work(): void
    {
        $this->assertTrue(Schema::hasColumn('inbox_conversations', 'is_training'));

        $channel = $this->createChannel('schema');
        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'group_train_1',
            'display_name'     => 'Phòng Train Nội Bộ',
        ]);

        $trainConv = InboxConversation::query()->create([
            'inbox_channel_id'      => $channel->id,
            'inbox_contact_id'      => $contact->id,
            'thread_type'           => 'group',
            'is_training'           => true,
            'unread_count'          => 5,
            'needs_human_attention' => true,
            'ai_mode'               => ConversationAiMode::AiAuto->value,
        ]);

        $this->assertTrue($trainConv->isTrainingRoom());
        $this->assertCount(0, InboxConversation::query()->nonTraining()->get());
    }

    /**
     * CHỨC NĂNG: Loại Phòng Train khỏi `unread_total` và `attention_total` trên API & Realtime Broadcast.
     */
    public function test_t3_2_excludes_training_room_from_unread_and_attention_totals(): void
    {
        $admin = User::query()->create([
            'name'     => 'Inbox Admin',
            'email'    => 'inbox-train@example.test',
            'password' => Hash::make('secret123'),
        ]);
        $headers = ['Authorization' => 'Bearer ' . $admin->createToken('t')->plainTextToken];

        $channel = $this->createChannel('stats');
        $c1 = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'cust_real',
            'display_name'     => 'Khách Thật',
        ]);
        $c2 = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'train_room_stats',
            'display_name'     => 'Nhóm Train AI',
        ]);

        $realConv = InboxConversation::query()->create([
            'inbox_channel_id'      => $channel->id,
            'inbox_contact_id'      => $c1->id,
            'is_training'           => false,
            'unread_count'          => 2,
            'needs_human_attention' => true,
            'ai_mode'               => ConversationAiMode::AiAuto->value,
            'last_message_at'       => now(),
        ]);

        $trainConv = InboxConversation::query()->create([
            'inbox_channel_id'      => $channel->id,
            'inbox_contact_id'      => $c2->id,
            'thread_type'           => 'group',
            'is_training'           => true,
            'unread_count'          => 9,
            'needs_human_attention' => true,
            'ai_mode'               => ConversationAiMode::AiAuto->value,
            'last_message_at'       => now(),
        ]);

        $this->getJson('/api/v1/admin/omni-inbox/conversations', $headers)
            ->assertOk()
            ->assertJsonPath('data.stats.unread_total', 2)
            ->assertJsonPath('data.stats.attention_total', 1);

        // Kiểm tra BroadcastOmniInboxRealtime cũng loại trừ Phòng Train trong stats.
        Event::fake([InboxRealtimeBroadcast::class]);
        \Modules\OmniInbox\Events\ConversationUpdated::dispatch($trainConv, null, 'manual');

        Event::assertDispatched(InboxRealtimeBroadcast::class, static function (InboxRealtimeBroadcast $e): bool {
            return ($e->payload['stats']['unread_total'] ?? -1) === 2
                && ($e->payload['stats']['attention_total'] ?? -1) === 1;
        });

        $this->assertTrue($trainConv->is_training);
        $this->assertFalse($realConv->is_training);
    }

    /**
     * CHỨC NĂNG: Chat bình thường trong Phòng Train giữ Bot im lặng, không tăng `unread_count`,
     * không đặt `ai_paused_until` và không kích hoạt học thụ động `ScheduleConversationLearning`.
     */
    public function test_t3_2_casual_chat_in_training_room_stays_silent_without_pause_or_passive_learning(): void
    {
        Queue::fake();

        $channel = $this->createChannel('silent');
        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'train_group_silent',
            'display_name'     => 'Phòng Train Zalo',
        ]);
        $trainConv = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'thread_type'      => 'group',
            'is_training'      => true,
            'unread_count'     => 0,
            'ai_mode'          => ConversationAiMode::AiAuto->value,
            'last_message_at'  => now()->subMinute(),
        ]);

        /** @var InboundMessageIngestService $ingest */
        $ingest = app(InboundMessageIngestService::class);

        // 1. Tin nhắn thường từ người tham gia nhóm (không phải echo).
        $msgIn = $ingest->ingest($channel, new InboundMessageDto(
            externalUserId: 'train_group_silent',
            externalMessageId: 'ext_in_1',
            messageType: MessageType::Text->value,
            content: 'Hôm nay anh em check mẫu tem mới giúp nhé',
            sentAt: CarbonImmutable::now(),
            isEcho: false,
            threadType: 'group',
            senderRole: 'customer',
        ));
        $this->assertNotNull($msgIn);

        // 2. Tin nhắn echo từ Chủ shop trong Phòng Train.
        $msgOwner = $ingest->ingest($channel, new InboundMessageDto(
            externalUserId: 'train_group_silent',
            externalMessageId: 'ext_owner_1',
            messageType: MessageType::Text->value,
            content: 'Ok em, nhớ chừa tràn lề 2mm trước khi gửi file.',
            sentAt: CarbonImmutable::now()->addSecond(),
            isEcho: true,
            threadType: 'group',
            senderRole: 'owner',
            senderUid: 'owner_uid_1',
        ));
        $this->assertNotNull($msgOwner);

        // 3. Đánh dấu outcome = won trên Phòng Train cũng không được đẩy job học thụ động.
        $trainConv->refresh();
        $trainConv->forceFill(['outcome' => ConversationOutcome::Won->value])->save();
        \Modules\OmniInbox\Events\ConversationUpdated::dispatch($trainConv, null, 'staff_updated');

        $trainConv->refresh();
        $this->assertSame(0, (int) $trainConv->unread_count);
        $this->assertNull($trainConv->ai_paused_until);
        $this->assertSame(2, InboxMessage::query()->where('conversation_id', $trainConv->id)->count());

        Queue::assertNotPushed(ProcessInboundDebounceJob::class);
        Queue::assertNotPushed(DistillConversationLearningJob::class);
    }

    /**
     * CHỨC NĂNG: Chặn `UpdateContactInfoTool` và `EscalateToStaffTool` khi `is_training_room = true`
     * hoặc khi hội thoại đích có `is_training = true`.
     */
    public function test_t3_2_blocks_crm_and_escalation_tools_in_training_room(): void
    {
        $channel = $this->createChannel('tools');
        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'train_group_tools',
            'display_name'     => 'Nhóm Train Tools',
            'phone'            => null,
        ]);
        $trainConv = InboxConversation::query()->create([
            'inbox_channel_id'      => $channel->id,
            'inbox_contact_id'      => $contact->id,
            'thread_type'           => 'group',
            'is_training'           => true,
            'needs_human_attention' => false,
            'ai_mode'               => ConversationAiMode::AiAuto->value,
        ]);

        // Test lớp 1 qua context flag và lớp 2 qua cột `is_training = true` trên DB.
        $context = new AgentExecutionContext(variables: [
            'inbox_conversation_id' => $trainConv->id,
            'inbox_channel_id'      => $channel->id,
            'is_training_room'      => false,
        ]);

        $contactTool = new UpdateContactInfoTool();
        $contactOut = json_decode($contactTool->execute([
            'phone' => '0912345678',
            'display_name' => 'Khách giả lập',
        ], $context), true);

        $this->assertFalse($contactOut['ok']);
        $this->assertTrue($contactOut['blocked']);
        $this->assertNull($contact->fresh()->phone);
        $this->assertSame('Nhóm Train Tools', $contact->fresh()->display_name);

        $escalateContext = new AgentExecutionContext(variables: [
            'inbox_conversation_id' => $trainConv->id,
            'is_training_room'      => true,
        ]);
        $escalateTool = new EscalateToStaffTool();
        $escalateOut = json_decode($escalateTool->execute([
            'reason' => 'Khách yêu cầu báo giá gấp trong phòng train.',
        ], $escalateContext), true);

        $this->assertFalse((bool) ($escalateOut['escalated'] ?? true));
        $this->assertFalse((bool) $trainConv->fresh()->needs_human_attention);
    }

    /**
     * CHỨC NĂNG: Kiểm tra T3.4 — API bật/tắt `is_training` + `auto_approve_owner_training`
     * và tab AI Học trả đủ nhãn `owner_training`, `knowledge_domain`, `knowledge_type`.
     */
    public function test_t3_4_api_toggles_training_room_and_returns_domain_type_badges(): void
    {
        $admin = User::query()->create([
            'name'     => 'Train UI Admin',
            'email'    => 'train-ui@example.test',
            'password' => Hash::make('secret123'),
        ]);
        $headers = ['Authorization' => 'Bearer ' . $admin->createToken('t')->plainTextToken];

        $channel = $this->createChannel('ui');
        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'train_group_ui',
            'display_name'     => 'Nhóm Zalo Train UI',
        ]);
        $conv = InboxConversation::query()->create([
            'inbox_channel_id'      => $channel->id,
            'inbox_contact_id'      => $contact->id,
            'thread_type'           => 'group',
            'is_training'           => false,
            'unread_count'          => 4,
            'needs_human_attention' => true,
            'ai_paused_until'       => now()->addMinutes(20),
            'ai_mode'               => ConversationAiMode::AiAuto->value,
            'last_message_at'       => now(),
        ]);

        // Bật Phòng Train AI + tắt tự động duyệt -> reset unread, attention, ai_paused_until ngay lập tức.
        $this->patchJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}", [
            'is_training'                 => true,
            'auto_approve_owner_training' => false,
        ], $headers)->assertOk()
            ->assertJsonPath('data.is_training', true)
            ->assertJsonPath('data.auto_approve_owner_training', false)
            ->assertJsonPath('data.unread_count', 0)
            ->assertJsonPath('data.needs_human_attention', false)
            ->assertJsonPath('data.ai_paused_until', null);

        // Lưu 1 tri thức `owner_training` gắn với hội thoại và kiểm tra tab AI Học trả đủ metadata Domain & Loại.
        \Modules\AiAgentStudio\Models\AiAgentKnowledgeItem::query()->create([
            'knowledge_domain'  => 'chuyen_mon_thiet_ke',
            'knowledge_type'    => 'rule',
            'source_type'       => 'owner_training',
            'title_or_question' => 'Luôn chừa lề 2mm',
            'content_or_answer' => 'Mọi file in offset bắt buộc chừa bleed 2mm.',
            'source_module'     => 'omni_inbox',
            'source_ref_type'   => 'inbox_conversation',
            'source_ref_id'     => $conv->id,
            'is_approved'       => true,
        ]);

        $this->getJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/qa-examples", $headers)
            ->assertOk()
            ->assertJsonPath('data.items.0.source_type', 'owner_training')
            ->assertJsonPath('data.items.0.source_label', 'Chủ shop dạy trực tiếp')
            ->assertJsonPath('data.items.0.knowledge_domain', 'chuyen_mon_thiet_ke')
            ->assertJsonPath('data.items.0.knowledge_type', 'rule');
    }
}
