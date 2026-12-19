<?php

namespace Modules\OmniInbox\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\Job as QueueJobContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Modules\Identity\Models\User;
use Modules\OmniInbox\DTOs\InboundMessageDto;
use Modules\OmniInbox\Enums\ChannelAuthType;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Events\InboxRealtimeBroadcast;
use Modules\OmniInbox\Jobs\ProcessInboundDebounceJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\ChannelTokenService;
use Modules\OmniInbox\Services\ConversationAiOrchestrator;
use Modules\OmniInbox\Services\ConversationTypingStateService;
use Modules\OmniInbox\Services\InboundMessageIngestService;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử Adaptive Debounce theo xung `typing` Zalo Cá nhân,
 * broadcast real-time `inbox.conversation.typing` và `debounce_seconds` riêng kênh.
 * =====================================================================
 */
class AdaptiveTypingDebounceTest extends TestCase
{
    use RefreshDatabase;

    private function seedZaloChannelAndConversation(): array
    {
        $channel = InboxChannel::query()->create([
            'code'                => 'zalo-adaptive-typing',
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'auth_type'           => ChannelAuthType::QrSession->value,
            'external_channel_id' => 'bot_uid_999',
            'name'                => 'Zalo Tư vấn Adaptive',
            'default_ai_mode'     => ConversationAiMode::AiAuto->value,
            'status'              => ChannelStatus::Active->value,
            'settings_json'       => [
                'debounce_seconds' => 5,
                'owner_zalo_uids'  => ['owner_uid_1'],
                'group_enabled'    => true,
            ],
        ]);

        app(ChannelTokenService::class)->writeCredentials($channel, [
            'own_uid'       => 'bot_uid_999',
            'bridge_secret' => 'typing-hmac-secret',
        ], false);

        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'cus_uid_100',
            'display_name'     => 'Anh Tiến',
        ]);

        $conversation = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'thread_type'      => 'user',
            'ai_mode'          => ConversationAiMode::AiAuto->value,
            'debounce_token'   => 'tok_adaptive_1',
        ]);

        return [$channel, $contact, $conversation];
    }

    private function postSignedZaloWebhook(InboxChannel $channel, array $payload)
    {
        $raw = (string) json_encode($payload, JSON_UNESCAPED_UNICODE);
        $sig = 'sha256=' . hash_hmac('sha256', $raw, 'typing-hmac-secret');

        return $this->call(
            'POST',
            "/api/v1/webhooks/omni-inbox/zalo_personal/{$channel->code}",
            [],
            [],
            [],
            [
                'CONTENT_TYPE'                => 'application/json',
                'HTTP_ACCEPT'                 => 'application/json',
                'HTTP_X_ZCA_BRIDGE_SIGNATURE' => $sig,
            ],
            $raw,
        );
    }

    public function test_typing_webhook_caches_customer_typing_broadcasts_realtime_and_ignores_owner_or_self(): void
    {
        [$channel, , $conversation] = $this->seedZaloChannelAndConversation();
        $typingService = app(ConversationTypingStateService::class);
        $typingService->clearForConversation($conversation->id);

        Event::fake([InboxRealtimeBroadcast::class]);

        // 1. Chủ shop gõ -> bị bỏ qua hoàn toàn.
        $this->postSignedZaloWebhook($channel, [
            'event_type'  => 'typing',
            'thread_id'   => 'cus_uid_100',
            'thread_type' => 'user',
            'sender_uid'  => 'owner_uid_1',
            'sender_name' => 'Chủ Shop',
            'is_self'     => false,
        ])->assertOk();

        $this->assertNull($typingService->getActiveTypingState($conversation->id));
        Event::assertNotDispatched(InboxRealtimeBroadcast::class);

        // 2. Chính bot gõ -> bị bỏ qua hoàn toàn.
        $this->postSignedZaloWebhook($channel, [
            'event_type'  => 'typing',
            'thread_id'   => 'cus_uid_100',
            'thread_type' => 'user',
            'sender_uid'  => 'bot_uid_999',
            'is_self'     => false,
        ])->assertOk();

        $this->assertNull($typingService->getActiveTypingState($conversation->id));

        // 3. Khách gõ -> lưu Cache TTL 6s + broadcast `inbox.conversation.typing`, KHÔNG tạo InboxMessage.
        $this->postSignedZaloWebhook($channel, [
            'event_type'  => 'typing',
            'thread_id'   => 'cus_uid_100',
            'thread_type' => 'user',
            'sender_uid'  => 'cus_uid_100',
            'sender_name' => 'Anh Tiến',
            'is_self'     => false,
        ])->assertOk()
            ->assertJsonPath('persisted', 0);

        $state = $typingService->getActiveTypingState($conversation->id);
        $this->assertNotNull($state);
        $this->assertSame('Anh Tiến', $state['sender_name']);
        $this->assertSame(0, InboxMessage::query()->where('conversation_id', $conversation->id)->count());

        Event::assertDispatched(InboxRealtimeBroadcast::class, static function (InboxRealtimeBroadcast $event) use ($conversation): bool {
            return $event->conversationId === $conversation->id
                && $event->eventName === 'inbox.conversation.typing'
                && ($event->payload['is_typing'] ?? false) === true
                && ($event->payload['sender_name'] ?? '') === 'Anh Tiến';
        });
    }

    public function test_debounce_job_defers_while_customer_typing_respects_max_cap_and_clears_on_message(): void
    {
        [$channel, , $conversation] = $this->seedZaloChannelAndConversation();
        $typingService = app(ConversationTypingStateService::class);
        $typingService->clearForConversation($conversation->id);
        $typingService->clearBurstTracker($conversation->id);

        // 1. Ghi nhận khách đang gõ -> Job phải gọi release(4) và KHÔNG gọi Orchestrator.
        $typingService->recordInboundTyping($channel, [
            'thread_id'   => 'cus_uid_100',
            'thread_type' => 'user',
            'sender_uid'  => 'cus_uid_100',
            'sender_name' => 'Anh Tiến',
        ]);

        $orchestrator = Mockery::mock(ConversationAiOrchestrator::class);
        $orchestrator->shouldNotReceive('handleConversation');

        $queueJob = Mockery::mock(QueueJobContract::class);
        $queueJob->shouldReceive('release')
            ->once()
            ->with(ConversationTypingStateService::EXTENSION_DELAY_SECONDS);

        $job = new ProcessInboundDebounceJob($conversation->id, 'tok_adaptive_1', false);
        $job->setJob($queueJob);
        $job->handle($orchestrator);

        // 2. Khi vượt trần an toàn 120s dù vẫn còn typing -> vẫn phải chạy Orchestrator, không kẹt vô hạn.
        Cache::put(
            $typingService->burstStartCacheKey($conversation->id),
            now()->subSeconds(ConversationTypingStateService::MAX_TYPING_WAIT_SECONDS + 5)->getTimestamp(),
            now()->addMinutes(3),
        );

        $orchestratorRun = Mockery::mock(ConversationAiOrchestrator::class);
        $orchestratorRun->shouldReceive('handleConversation')
            ->once()
            ->with($conversation->id, 'tok_adaptive_1', false, null, false)
            ->andReturn(['status' => 'auto_sent']);

        $queueJob2 = Mockery::mock(QueueJobContract::class);
        $queueJob2->shouldNotReceive('release');

        $job2 = new ProcessInboundDebounceJob($conversation->id, 'tok_adaptive_1', false);
        $job2->setJob($queueJob2);
        $job2->handle($orchestratorRun);

        // 3. Khi khách gửi tin nhắn thật mới vào DB -> tự xóa xung typing cũ để không giữ trễ thừa.
        $typingService->recordInboundTyping($channel, [
            'thread_id'   => 'cus_uid_100',
            'thread_type' => 'user',
            'sender_uid'  => 'cus_uid_100',
        ]);
        $this->assertNotNull($typingService->getActiveTypingState($conversation->id));

        Queue::fake();
        app(InboundMessageIngestService::class)->ingest($channel, new InboundMessageDto(
            externalUserId: 'cus_uid_100',
            externalMessageId: 'zalo_msg_clear_typing_1',
            messageType: MessageType::Text->value,
            content: 'Em chốt 1000 ly nhé shop',
            attachments: [],
            sentAt: CarbonImmutable::now(),
            senderDisplayName: 'Anh Tiến',
            isEcho: false,
            threadType: 'user',
            senderRole: 'customer',
            senderUid: 'cus_uid_100',
        ));

        $this->assertNull($typingService->getActiveTypingState($conversation->id));
    }

    public function test_channel_debounce_seconds_override_validates_and_inherits_when_null(): void
    {
        [$channel] = $this->seedZaloChannelAndConversation();

        $user = User::query()->create([
            'name'      => 'Adaptive Debounce Admin',
            'email'     => 'adaptive-debounce-' . uniqid() . '@example.com',
            'password'  => Hash::make('secret123'),
            'is_active' => true,
        ]);
        Sanctum::actingAs($user, ['*']);

        // Cập nhật riêng kênh = 6s.
        $this->putJson("/api/v1/admin/omni-inbox/channels/{$channel->id}", [
            'settings_json' => [
                'debounce_seconds' => 6,
            ],
        ])->assertOk()
            ->assertJsonPath('data.settings_json.debounce_seconds', 6);

        $this->assertSame(6, app(OmniInboxConfigService::class)->debounceSeconds($channel->fresh()));

        // Xóa rỗng (null) -> kế thừa lại mặc định hệ thống.
        $this->putJson("/api/v1/admin/omni-inbox/channels/{$channel->id}", [
            'settings_json' => [
                'debounce_seconds' => null,
            ],
        ])->assertOk()
            ->assertJsonPath('data.settings_json.debounce_seconds', null);

        $this->assertSame(
            app(OmniInboxConfigService::class)->debounceSeconds(),
            app(OmniInboxConfigService::class)->debounceSeconds($channel->fresh()),
        );

        // Ngoài khoảng 1..30 -> 422.
        $this->putJson("/api/v1/admin/omni-inbox/channels/{$channel->id}", [
            'settings_json' => [
                'debounce_seconds' => 45,
            ],
        ])->assertStatus(422);
    }
}
