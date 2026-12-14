<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Modules\OmniInbox\Enums\ChannelAuthType;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\ConversationStatus;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Events\ConversationEscalated;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Events\InboundMessageReceived;
use Modules\OmniInbox\Events\InboxRealtimeBroadcast;
use Modules\OmniInbox\Events\OutboundMessageSent;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử real-time WebSocket (Laravel Reverb) cho OmniInbox:
 * xác thực kênh Private qua Sanctum và phát `InboxRealtimeBroadcast`.
 * =====================================================================
 */
class OmniInboxRealtimeTest extends TestCase
{
    use RefreshDatabase;

    private function createConversationFixture(): array
    {
        $channel = InboxChannel::query()->create([
            'code'            => 'realtime-zalo-01',
            'platform'        => InboxPlatform::ZaloOa->value,
            'auth_type'       => ChannelAuthType::OAuth->value,
            'name'            => 'Realtime Zalo OA',
            'default_ai_mode' => ConversationAiMode::AiDraft->value,
            'status'          => ChannelStatus::Active->value,
        ]);

        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloOa->value,
            'external_user_id' => 'zalo_user_rt_1',
            'display_name'     => 'Khách Realtime',
        ]);

        $conversation = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'status'           => ConversationStatus::Open->value,
            'ai_mode'          => ConversationAiMode::AiDraft->value,
            'unread_count'     => 1,
        ]);

        $message = InboxMessage::query()->create([
            'conversation_id'     => $conversation->id,
            'direction'           => MessageDirection::Inbound->value,
            'sender_type'         => MessageSenderType::Customer->value,
            'external_message_id' => 'rt_msg_1',
            'message_type'        => MessageType::Text->value,
            'content'             => 'Xin chào realtime',
            'delivery_status'     => MessageDeliveryStatus::Delivered->value,
            'sent_at'             => now(),
        ]);

        return [$channel, $conversation, $message];
    }

    public function test_broadcasting_auth_enforces_sanctum_and_omni_inbox_permission(): void
    {
        $manager = app(\Illuminate\Broadcasting\BroadcastManager::class);
        $manager->extend('test_reverb', static fn () => new class extends \Illuminate\Broadcasting\Broadcasters\Broadcaster
        {
            public function auth($request)
            {
                $channelName = $this->normalizeChannelName((string) $request->channel_name);
                if (empty($request->channel_name) || ($this->isGuardedChannel((string) $request->channel_name) && ! $this->retrieveUser($request, $channelName))) {
                    throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException();
                }

                return $this->verifyUserCanAccessChannel($request, $channelName);
            }

            public function validAuthenticationResponse($request, $result)
            {
                return ['auth' => 'test-reverb-key:' . hash_hmac('sha256', $request->socket_id . ':' . $request->channel_name, 'test-reverb-secret')];
            }

            public function broadcast(array $channels, $event, array $payload = []): void {}

            protected function normalizeChannelName($channel)
            {
                return preg_replace('/^(private|presence)-/', '', (string) $channel) ?? (string) $channel;
            }

            protected function isGuardedChannel($channel)
            {
                return str_starts_with((string) $channel, 'private-') || str_starts_with((string) $channel, 'presence-');
            }
        });
        Config::set('broadcasting.default', 'test_reverb');
        Config::set('broadcasting.connections.test_reverb', ['driver' => 'test_reverb']);
        $manager->purge();
        require base_path('routes/channels.php');

        [, $conversation] = $this->createConversationFixture();

        // 1. Chưa đăng nhập -> 401
        $this->postJson('/api/broadcasting/auth', [
            'socket_id'    => '1234.5678',
            'channel_name' => 'private-omni-inbox.inbox',
        ])->assertStatus(401);

        // 2. Đăng nhập nhưng không có quyền omni_inbox.view -> 403
        $guestStaff = User::query()->create([
            'name'     => 'No Perm Staff',
            'email'    => 'noperm@makerting.local',
            'password' => bcrypt('secret123'),
        ]);
        Sanctum::actingAs($guestStaff, ['*']);

        $this->postJson('/api/broadcasting/auth', [
            'socket_id'    => '1234.5678',
            'channel_name' => 'private-omni-inbox.inbox',
        ])->assertStatus(403);

        // 3. Có quyền omni_inbox.view -> 200 kèm chữ ký auth
        $perm = Permission::findOrCreate('omni_inbox.view', 'admin');
        $guestStaff->givePermissionTo($perm);
        $guestStaff->refresh();
        Sanctum::actingAs($guestStaff, ['*']);

        $this->postJson('/api/broadcasting/auth', [
            'socket_id'    => '1234.5678',
            'channel_name' => 'private-omni-inbox.inbox',
        ])->assertOk()->assertJsonStructure(['auth']);

        $this->postJson('/api/broadcasting/auth', [
            'socket_id'    => '1234.5678',
            'channel_name' => "private-omni-inbox.conversation.{$conversation->id}",
        ])->assertOk()->assertJsonStructure(['auth']);

        // 4. Hội thoại không tồn tại -> 403
        $this->postJson('/api/broadcasting/auth', [
            'socket_id'    => '1234.5678',
            'channel_name' => 'private-omni-inbox.conversation.999999',
        ])->assertStatus(403);

        // 5. Role super-admin -> 200
        $admin = User::query()->create([
            'name'     => 'Super Admin RT',
            'email'    => 'super-rt@makerting.local',
            'password' => bcrypt('secret123'),
        ]);
        Role::findOrCreate('super-admin', 'admin');
        $admin->assignRole('super-admin');
        Sanctum::actingAs($admin, ['*']);

        $this->postJson('/api/broadcasting/auth', [
            'socket_id'    => '1234.5678',
            'channel_name' => 'private-omni-inbox.inbox',
        ])->assertOk()->assertJsonStructure(['auth']);
    }

    public function test_domain_events_trigger_realtime_broadcast_payload(): void
    {
        [, $conversation, $message] = $this->createConversationFixture();

        Event::fake([InboxRealtimeBroadcast::class]);

        InboundMessageReceived::dispatch($conversation, $message);
        OutboundMessageSent::dispatch($conversation, $message);
        ConversationEscalated::dispatch($conversation, 'Khách yêu cầu gặp quản lý', 'high');
        ConversationUpdated::dispatch($conversation, $message, 'outbound_failed');

        Event::assertDispatched(InboxRealtimeBroadcast::class, function (InboxRealtimeBroadcast $e) use ($conversation, $message): bool {
            return $e->conversationId === $conversation->id
                && $e->eventName === 'inbox.message.inbound'
                && ($e->payload['message']['id'] ?? null) === $message->id
                && ($e->payload['conversation']['id'] ?? null) === $conversation->id;
        });

        Event::assertDispatched(InboxRealtimeBroadcast::class, fn (InboxRealtimeBroadcast $e) => $e->eventName === 'inbox.message.outbound');
        Event::assertDispatched(InboxRealtimeBroadcast::class, fn (InboxRealtimeBroadcast $e) => $e->eventName === 'inbox.conversation.escalated' && ($e->payload['meta']['priority'] ?? null) === 'high');
        Event::assertDispatched(InboxRealtimeBroadcast::class, fn (InboxRealtimeBroadcast $e) => $e->eventName === 'inbox.conversation.updated' && ($e->payload['meta']['reason'] ?? null) === 'outbound_failed');
    }
}
