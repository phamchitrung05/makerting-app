<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Tools\Request as ToolRequest;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\Tools\AuthorizedSdkToolWrapper;
use Modules\AiAgentStudio\Tools\ToolTraceCollector;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Identity\Models\User;
use Modules\OmniInbox\Ai\Tools\SendInboxMessageTool;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Jobs\SendOutboundMessageJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử tool `omni_inbox.send_message` (Step 3 #2):
 * quyền hạn, xác nhận 2 bước, chặn phòng nội bộ/kênh ngắt kết nối và
 * chống gửi trùng.
 * =====================================================================
 */
class SendInboxMessageToolTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::findOrCreate('omni_inbox.view', 'admin');
        Permission::findOrCreate('omni_inbox.manage', 'admin');
    }

    private function makeUser(array $perms = []): User
    {
        $user = User::query()->create([
            'name'     => 'Owner Sender Test',
            'email'    => 'send-tool-' . uniqid() . '@example.test',
            'password' => Hash::make('secret123'),
        ]);

        if ($perms !== []) {
            $user->givePermissionTo($perms);
        }

        return $user;
    }

    /** @return array{channel: InboxChannel, conversation: InboxConversation} */
    private function seedConversation(
        string $channelStatus = ChannelStatus::Active->value,
        bool $isTraining = false,
        bool $isExecutive = false,
    ): array {
        $channel = InboxChannel::query()->create([
            'code'                => 'send_ch_' . uniqid(),
            'name'                => 'In Ấn Malibu Print',
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'external_channel_id' => 'ext_' . uniqid(),
            'status'              => $channelStatus,
            'default_ai_mode'     => ConversationAiMode::AiAuto->value,
        ]);

        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'uid_' . uniqid(),
            'display_name'     => 'Vui Coffe',
        ]);

        $conversation = InboxConversation::query()->create([
            'inbox_channel_id'  => $channel->id,
            'inbox_contact_id'  => $contact->id,
            'ai_mode'           => ConversationAiMode::AiAuto->value,
            'is_training'       => $isTraining,
            'is_executive_room' => $isExecutive,
            'unread_count'      => 2,
        ]);

        return compact('channel', 'conversation');
    }

    public function test_tool_is_registered_and_enforces_omni_inbox_manage_permission(): void
    {
        /** @var AgentToolRegistryContract $registry */
        $registry = app(AgentToolRegistryContract::class);
        $this->assertTrue($registry->has(SendInboxMessageTool::KEY));

        $tool = $registry->get(SendInboxMessageTool::KEY);
        $this->assertSame('omni_inbox.manage', $tool->requiredPermission());

        $viewOnly = $this->makeUser(['omni_inbox.view']);
        $wrapper = new AuthorizedSdkToolWrapper(
            $tool,
            new AgentExecutionContext(userId: $viewOnly->id),
            new ToolTraceCollector(),
        );

        $decoded = json_decode((string) $wrapper->handle(new ToolRequest([
            'conversation_id' => 1,
            'content'         => 'Test',
        ])), true);
        $this->assertFalse($decoded['ok'] ?? true);
        $this->assertSame('permission_denied', $decoded['error'] ?? null);
    }

    public function test_requires_two_step_confirmation_sends_when_confirmed_and_blocks_duplicates(): void
    {
        Queue::fake();
        Event::fake([ConversationUpdated::class]);

        $owner = $this->makeUser(['omni_inbox.view', 'omni_inbox.manage']);
        $ctx = new AgentExecutionContext(userId: $owner->id, conversationId: 'exec-room-25');
        $tool = new SendInboxMessageTool();

        ['conversation' => $conversation] = $this->seedConversation();

        // Bước 1: chưa confirmed -> trả preview, KHÔNG lưu DB, KHÔNG dispatch job.
        $previewRes = json_decode($tool->execute([
            'conversation_id' => $conversation->id,
            'content'         => 'Shop đã nhận được 1.370.000đ rồi nhé ạ!',
            'confirmed'       => false,
        ], $ctx), true);

        $this->assertTrue($previewRes['ok'] ?? false);
        $this->assertSame('confirmation_required', $previewRes['status'] ?? null);
        $this->assertSame('Vui Coffe', $previewRes['preview']['customer_name'] ?? null);
        $this->assertSame(0, InboxMessage::query()->count());
        Queue::assertNothingPushed();

        // Bước 2: confirmed = true -> tạo tin, pause AI auto, dispatch SendOutboundMessageJob.
        $sendRes = json_decode($tool->execute([
            'conversation_id' => $conversation->id,
            'content'         => 'Shop đã nhận được 1.370.000đ rồi nhé ạ!',
            'confirmed'       => true,
        ], $ctx), true);

        $this->assertTrue($sendRes['ok'] ?? false);
        $this->assertSame('queued', $sendRes['status'] ?? null);

        $msg = InboxMessage::query()->findOrFail($sendRes['message_id']);
        $this->assertSame(MessageDirection::Outbound->value, $msg->direction);
        $this->assertSame(MessageSenderType::Staff->value, $msg->sender_type);
        $this->assertSame($owner->id, $msg->sender_user_id);
        $this->assertSame(MessageDeliveryStatus::Pending->value, $msg->delivery_status);
        $this->assertSame('center_agent', $msg->platform_payload_json['source'] ?? null);
        $this->assertSame('exec-room-25', $msg->platform_payload_json['context_conversation_id'] ?? null);

        $conversation->refresh();
        $this->assertSame(0, $conversation->unread_count);
        $this->assertNotNull($conversation->ai_paused_until);

        Queue::assertPushed(SendOutboundMessageJob::class, 1);
        Event::assertDispatched(ConversationUpdated::class, 1);

        // Chống gửi trùng trong 60s.
        $dupRes = json_decode($tool->execute([
            'conversation_id' => $conversation->id,
            'content'         => 'Shop đã nhận được 1.370.000đ rồi nhé ạ!',
            'confirmed'       => true,
        ], $ctx), true);
        $this->assertFalse($dupRes['ok'] ?? true);
        $this->assertSame('duplicate_message_blocked', $dupRes['error'] ?? null);
        Queue::assertPushed(SendOutboundMessageJob::class, 1);
    }

    public function test_blocks_internal_rooms_inactive_channels_and_foreign_reply_quote(): void
    {
        Queue::fake();

        $owner = $this->makeUser(['omni_inbox.manage']);
        $ctx = new AgentExecutionContext(userId: $owner->id);
        $tool = new SendInboxMessageTool();

        ['conversation' => $training] = $this->seedConversation(isTraining: true);
        ['conversation' => $executive] = $this->seedConversation(isExecutive: true);
        ['conversation' => $inactive] = $this->seedConversation(channelStatus: ChannelStatus::Disconnected->value);
        ['conversation' => $valid] = $this->seedConversation();

        $foreignMsg = InboxMessage::query()->create([
            'conversation_id' => $training->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'Khác hội thoại',
            'delivery_status' => MessageDeliveryStatus::Sent->value,
            'sent_at'         => now(),
        ]);

        $rTrain = json_decode($tool->execute(['conversation_id' => $training->id, 'content' => 'Hi', 'confirmed' => true], $ctx), true);
        $this->assertSame('internal_room_blocked', $rTrain['error'] ?? null);

        $rExec = json_decode($tool->execute(['conversation_id' => $executive->id, 'content' => 'Hi', 'confirmed' => true], $ctx), true);
        $this->assertSame('internal_room_blocked', $rExec['error'] ?? null);

        $rInactive = json_decode($tool->execute(['conversation_id' => $inactive->id, 'content' => 'Hi', 'confirmed' => true], $ctx), true);
        $this->assertSame('channel_not_active', $rInactive['error'] ?? null);

        $rReply = json_decode($tool->execute([
            'conversation_id'     => $valid->id,
            'content'             => 'Hi',
            'reply_to_message_id' => $foreignMsg->id,
            'confirmed'           => true,
        ], $ctx), true);
        $this->assertSame('invalid_reply_to_message', $rReply['error'] ?? null);

        Queue::assertNothingPushed();
    }
}
