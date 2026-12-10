<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Events\InboundMessageReceived;
use Modules\OmniInbox\Events\OutboundMessageSent;
use Modules\OmniInbox\Jobs\ProcessInboundDebounceJob;
use Modules\OmniInbox\Jobs\SendOutboundMessageJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\ChannelTokenService;
use Modules\Taxonomy\Registries\TaxonomyRegistry;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test Phase 1 module OmniInbox.
 * =====================================================================
 *
 * Kiểm chứng:
 * - Đăng ký Driver Facebook Messenger & Taxonomy scope `omni_inbox`.
 * - CRUD kênh kết nối, mã hóa token và API test kết nối Graph API.
 * - Webhook GET challenge (`hub.verify_token`) và POST xác thực `X-Hub-Signature-256`.
 * - Chống trùng tin nhắn theo `mid`, bỏ qua `is_echo`, tự nạp Contact/Conversation.
 * - Nhân viên gửi tin trên Live Chat: tạm dừng AI tự động, gửi qua Graph API,
 *   lưu `external_message_id`, và kiểm soát cửa sổ 24 giờ Meta Messenger.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - adminUser(): tạo tài khoản User phục vụ xác thực Sanctum trong test.
 * - test_module_registers_driver_and_taxonomy_scope(): kiểm tra đăng ký driver & taxonomy.
 * - test_channel_crud_masks_credentials_and_tests_facebook_connection(): kiểm tra tạo kênh, mask secret và test `/me`.
 * - test_facebook_webhook_verify_challenge_and_signature_validation(): kiểm tra GET verify token.
 * - test_facebook_webhook_ingests_inbound_message_deduplicates_and_ignores_echo(): kiểm tra POST signature, idempotency & echo.
 * - test_staff_reply_pauses_ai_sends_to_graph_api_and_enforces_24h_window(): kiểm tra gửi tin, pause AI và khóa quá hạn 24h.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP requests giả lập (`Http::fake`, `Queue::fake`, Sanctum user).
 * - OUTPUT: PHPUnit assertions xác minh toàn bộ luồng Phase 1 OmniInbox.
 * =====================================================================
 */
class OmniInboxPhase1Test extends TestCase
{
    use RefreshDatabase;

    /**
     * CHỨC NĂNG: Tạo user quản trị tạm thời với email duy nhất phục vụ Sanctum test.
     * INPUT: không. OUTPUT: User.
     */
    private function adminUser(): User
    {
        static $seq = 0;
        $seq++;

        return User::query()->create([
            'name'     => "OmniInbox Admin {$seq}",
            'email'    => "omni-admin-{$seq}@example.test",
            'password' => Hash::make('secret123'),
        ]);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng module đăng ký sẵn FacebookMessengerDriver và taxonomy scope `omni_inbox`.
     * INPUT: không. OUTPUT: void (assertions).
     */
    public function test_module_registers_driver_and_taxonomy_scope(): void
    {
        $manager = app(InboxDriverManager::class);
        $this->assertTrue($manager->supports(InboxPlatform::FacebookMessenger->value));

        $tax = app(TaxonomyRegistry::class);
        $this->assertSame(InboxConversation::class, $tax->resolve('omni_inbox'));
    }

    /**
     * CHỨC NĂNG: Kiểm chứng API tạo kênh, che giấu `credentials_encrypted` và test kết nối Graph API `/me`.
     * INPUT: không. OUTPUT: void (assertions).
     */
    public function test_channel_crud_masks_credentials_and_tests_facebook_connection(): void
    {
        Sanctum::actingAs($this->adminUser(), ['*']);

        Http::fake([
            'https://graph.facebook.com/v21.0/me*' => Http::response([
                'id'      => '999888777',
                'name'    => 'Xưởng In Demo',
                'picture' => ['data' => ['url' => 'https://example.com/page.jpg']],
            ], 200),
        ]);

        $createRes = $this->postJson('/api/v1/admin/omni-inbox/channels', [
            'name'                => 'Fanpage Xưởng In',
            'code'                => 'fb-xuong-in',
            'platform'            => 'facebook_messenger',
            'external_channel_id' => '999888777',
            'default_ai_mode'     => 'ai_auto',
            'credentials'         => [
                'page_access_token' => 'EAAG-SUPER-SECRET-PAGE-TOKEN-1234',
                'app_secret'        => 'fb-app-secret-xyz',
                'verify_token'      => 'my-verify-token-99',
            ],
        ])->assertStatus(201);

        $channelId = (int) $createRes->json('data.id');
        $this->assertStringContainsString('/api/v1/webhooks/omni-inbox/facebook_messenger/fb-xuong-in', (string) $createRes->json('data.webhook_url'));
        $this->assertArrayNotHasKey('credentials_encrypted', $createRes->json('data'));
        $this->assertStringStartsWith('EAAG', (string) $createRes->json('data.credentials_masked.page_access_token'));

        $this->postJson("/api/v1/admin/omni-inbox/channels/{$channelId}/test")
            ->assertOk()
            ->assertJsonPath('data.test_result.ok', true)
            ->assertJsonPath('data.channel.avatar_url', 'https://example.com/page.jpg');
    }

    /**
     * CHỨC NĂNG: Kiểm chứng Webhook GET `hub.verify_token` trả challenge 200 khi đúng và 403 khi sai.
     * INPUT: không. OUTPUT: void (assertions).
     */
    public function test_facebook_webhook_verify_challenge_and_signature_validation(): void
    {
        $channel = InboxChannel::query()->create([
            'code'     => 'fb-verify-test',
            'platform' => InboxPlatform::FacebookMessenger->value,
            'name'     => 'FB Verify Test',
        ]);
        app(ChannelTokenService::class)->writeCredentials($channel, [
            'verify_token'      => 'secret-verify-123',
            'app_secret'        => 'secret-app-456',
            'page_access_token' => 'token-789',
        ]);

        $this->get('/api/v1/webhooks/omni-inbox/facebook_messenger/fb-verify-test?hub.mode=subscribe&hub.verify_token=secret-verify-123&hub.challenge=987654')
            ->assertOk()
            ->assertSeeText('987654');

        $this->get('/api/v1/webhooks/omni-inbox/facebook_messenger/fb-verify-test?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=987654')
            ->assertStatus(403);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng Webhook POST kiểm tra `X-Hub-Signature-256`, lọc `is_echo` và chống trùng theo `mid`.
     * INPUT: không. OUTPUT: void (assertions).
     */
    public function test_facebook_webhook_ingests_inbound_message_deduplicates_and_ignores_echo(): void
    {
        $channel = InboxChannel::query()->create([
            'code'                => 'fb-ingest-test',
            'platform'            => InboxPlatform::FacebookMessenger->value,
            'external_channel_id' => 'PAGE_111',
            'name'                => 'FB Ingest Test',
            'default_ai_mode'     => ConversationAiMode::AiAuto->value,
        ]);
        $appSecret = 'fb-hmac-secret-key';
        app(ChannelTokenService::class)->writeCredentials($channel, [
            'verify_token'      => 'verify-abc',
            'app_secret'        => $appSecret,
            'page_access_token' => 'page-token-abc',
        ]);

        Http::fake([
            'https://graph.facebook.com/v21.0/PSID_555*' => Http::response([
                'name'        => 'Nguyễn Văn Khách',
                'profile_pic' => 'https://example.com/khach.jpg',
            ], 200),
        ]);

        $payload = [
            'object' => 'page',
            'entry'  => [[
                'id'        => 'PAGE_111',
                'messaging' => [
                    [
                        'sender'    => ['id' => 'PSID_555'],
                        'recipient' => ['id' => 'PAGE_111'],
                        'timestamp' => now()->getTimestampMs(),
                        'message'   => [
                            'mid'  => 'm_inbound_001',
                            'text' => 'Shop ơi báo giá giúp mình 500 hộp giấy',
                        ],
                    ],
                    [
                        'sender'    => ['id' => 'PSID_555'],
                        'recipient' => ['id' => 'PAGE_111'],
                        'timestamp' => now()->getTimestampMs(),
                        'message'   => [
                            'mid'     => 'm_echo_ignored',
                            'is_echo' => true,
                            'text'    => 'Tin echo từ Meta Suite',
                        ],
                    ],
                ],
            ]],
        ];

        $rawBody = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $validSig = 'sha256=' . hash_hmac('sha256', (string) $rawBody, $appSecret);

        // Chữ ký sai -> 403
        $this->call('POST', '/api/v1/webhooks/omni-inbox/facebook_messenger/fb-ingest-test', [], [], [], [
            'CONTENT_TYPE'          => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=invalid',
        ], $rawBody)->assertStatus(403);

        // Chữ ký hợp lệ -> lưu 1 tin (bỏ qua is_echo)
        $this->call('POST', '/api/v1/webhooks/omni-inbox/facebook_messenger/fb-ingest-test', [], [], [], [
            'CONTENT_TYPE'          => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $validSig,
        ], $rawBody)
            ->assertOk()
            ->assertJsonPath('received', 1)
            ->assertJsonPath('persisted', 1);

        // Gửi trùng webhook lần 2 -> idempotent, persisted = 0
        $this->call('POST', '/api/v1/webhooks/omni-inbox/facebook_messenger/fb-ingest-test', [], [], [], [
            'CONTENT_TYPE'          => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $validSig,
        ], $rawBody)
            ->assertOk()
            ->assertJsonPath('persisted', 0);

        $this->assertDatabaseHas('inbox_contacts', [
            'inbox_channel_id' => $channel->id,
            'external_user_id' => 'PSID_555',
            'display_name'     => 'Nguyễn Văn Khách',
        ]);
        $this->assertSame(1, InboxMessage::query()->count());
    }

    /**
     * CHỨC NĂNG: Kiểm chứng Facebook `message_echoes` khi chủ Page nhắn từ web/điện thoại được đồng bộ thành tin outbound
     * của nhân viên, tự tạm dừng AI, phát `OutboundMessageSent`, không kích hoạt AI và chống trùng tin từ chính app.
     * INPUT: không. OUTPUT: void (assertions).
     */
    public function test_facebook_message_echo_syncs_as_staff_outbound_pauses_ai_and_deduplicates(): void
    {
        Queue::fake();
        Event::fake([InboundMessageReceived::class, OutboundMessageSent::class]);

        $channel = InboxChannel::query()->create([
            'code'                => 'fb-echo-sync-test',
            'platform'            => InboxPlatform::FacebookMessenger->value,
            'external_channel_id' => 'PAGE_ECHO_111',
            'name'                => 'FB Echo Sync Test',
            'default_ai_mode'     => ConversationAiMode::AiAuto->value,
        ]);
        $appSecret = 'fb-echo-secret';
        app(ChannelTokenService::class)->writeCredentials($channel, [
            'verify_token'      => 'verify-echo',
            'app_secret'        => $appSecret,
            'app_id'            => 'OUR_APP_999',
            'page_access_token' => 'page-token-echo',
        ]);

        Http::fake([
            'https://graph.facebook.com/v21.0/PSID_ECHO_777*' => Http::response([
                'name'        => 'Khách Echo',
                'profile_pic' => 'https://example.com/echo.jpg',
            ], 200),
        ]);

        $contact = $channel->contacts()->create([
            'platform'         => InboxPlatform::FacebookMessenger->value,
            'external_user_id' => 'PSID_ECHO_777',
            'display_name'     => 'Khách Echo',
        ]);
        $conversation = $channel->conversations()->create([
            'inbox_contact_id'         => $contact->id,
            'ai_mode'                  => ConversationAiMode::AiAuto->value,
            'unread_count'             => 2,
            'debounce_token'           => 'old-debounce-token',
            'last_customer_message_at' => now()->subMinute(),
        ]);

        // Tạo sẵn 1 tin AI vừa gửi trên OmniInbox (chưa kịp lưu external_message_id -> kiểm tra chống trùng race-condition)
        InboxMessage::query()->create([
            'conversation_id'  => $conversation->id,
            'direction'        => MessageDirection::Outbound->value,
            'sender_type'      => MessageSenderType::AiAuto->value,
            'message_type'     => MessageType::Text->value,
            'content'          => 'Tin AI vừa gửi trên web',
            'delivery_status'  => MessageDeliveryStatus::Pending->value,
            'sent_at'          => now(),
        ]);

        $payload = [
            'object' => 'page',
            'entry'  => [[
                'id'        => 'PAGE_ECHO_111',
                'messaging' => [
                    // 1. Echo từ nhân viên nhắn trên Facebook Web / điện thoại (app_id Meta Suite hoặc rỗng) -> PHẢI LƯU
                    [
                        'sender'    => ['id' => 'PAGE_ECHO_111'],
                        'recipient' => ['id' => 'PSID_ECHO_777'],
                        'timestamp' => now()->getTimestampMs(),
                        'message'   => [
                            'mid'     => 'm_page_human_001',
                            'is_echo' => true,
                            'app_id'  => 263902037430900,
                            'text'    => 'Chào bạn, mình trả lời trực tiếp trên điện thoại nhé',
                        ],
                    ],
                    // 2. Echo từ chính app OmniInbox (`app_id` khớp OUR_APP_999) -> PHẢI BỎ QUA
                    [
                        'sender'    => ['id' => 'PAGE_ECHO_111'],
                        'recipient' => ['id' => 'PSID_ECHO_777'],
                        'timestamp' => now()->getTimestampMs(),
                        'message'   => [
                            'mid'     => 'm_own_app_002',
                            'is_echo' => true,
                            'app_id'  => 'OUR_APP_999',
                            'text'    => 'Tin gửi từ chính app',
                        ],
                    ],
                    // 3. Echo khớp nội dung tin AI vừa gửi (không có app_id) -> PHẢI CHỐNG TRÙNG
                    [
                        'sender'    => ['id' => 'PAGE_ECHO_111'],
                        'recipient' => ['id' => 'PSID_ECHO_777'],
                        'timestamp' => now()->getTimestampMs(),
                        'message'   => [
                            'mid'     => 'm_ai_race_003',
                            'is_echo' => true,
                            'text'    => 'Tin AI vừa gửi trên web',
                        ],
                    ],
                ],
            ]],
        ];

        $rawBody = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $validSig = 'sha256=' . hash_hmac('sha256', (string) $rawBody, $appSecret);

        $this->call('POST', '/api/v1/webhooks/omni-inbox/facebook_messenger/fb-echo-sync-test', [], [], [], [
            'CONTENT_TYPE'             => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $validSig,
        ], $rawBody)
            ->assertOk()
            ->assertJsonPath('received', 2)
            ->assertJsonPath('persisted', 1);

        // Tin nhân viên nhắn trên điện thoại đã được lưu thành outbound staff + sent
        $this->assertDatabaseHas('inbox_messages', [
            'conversation_id'     => $conversation->id,
            'external_message_id' => 'm_page_human_001',
            'direction'           => MessageDirection::Outbound->value,
            'sender_type'         => MessageSenderType::Staff->value,
            'delivery_status'     => MessageDeliveryStatus::Sent->value,
            'content'             => 'Chào bạn, mình trả lời trực tiếp trên điện thoại nhé',
        ]);
        $this->assertDatabaseMissing('inbox_messages', ['external_message_id' => 'm_own_app_002']);

        // Tin AI gốc được backfill external_message_id và không bị nhân đôi
        $this->assertDatabaseHas('inbox_messages', [
            'conversation_id'     => $conversation->id,
            'sender_type'         => MessageSenderType::AiAuto->value,
            'external_message_id' => 'm_ai_race_003',
        ]);
        $this->assertSame(2, InboxMessage::query()->where('conversation_id', $conversation->id)->count());

        // Hội thoại: xóa unread, hủy debounce cũ, bật tạm dừng AI
        $conversation->refresh();
        $this->assertSame(0, (int) $conversation->unread_count);
        $this->assertNotSame('old-debounce-token', $conversation->debounce_token);
        $this->assertNotNull($conversation->ai_paused_until);
        $this->assertTrue($conversation->ai_paused_until->isFuture());

        // Phát OutboundMessageSent (để đẩy WebSocket) và KHÔNG phát InboundMessageReceived / không đẩy job AI
        Event::assertDispatched(OutboundMessageSent::class, 1);
        Event::assertNotDispatched(InboundMessageReceived::class);
        Queue::assertNotPushed(ProcessInboundDebounceJob::class);

        // Gửi lại webhook trùng -> idempotent, persisted = 0
        $this->call('POST', '/api/v1/webhooks/omni-inbox/facebook_messenger/fb-echo-sync-test', [], [], [], [
            'CONTENT_TYPE'             => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $validSig,
        ], $rawBody)
            ->assertOk()
            ->assertJsonPath('persisted', 0);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng nhân viên gửi tin từ Live Chat tạm dừng AI, gọi Graph API `/me/messages` và chặn ngoài 24h.
     * INPUT: không. OUTPUT: void (assertions).
     */
    public function test_staff_reply_pauses_ai_sends_to_graph_api_and_enforces_24h_window(): void
    {
        $admin = $this->adminUser();
        Sanctum::actingAs($admin, ['*']);

        $channel = InboxChannel::query()->create([
            'code'                => 'fb-reply-test',
            'platform'            => InboxPlatform::FacebookMessenger->value,
            'external_channel_id' => 'PAGE_222',
            'name'                => 'FB Reply Test',
            'default_ai_mode'     => ConversationAiMode::AiAuto->value,
        ]);
        app(ChannelTokenService::class)->writeCredentials($channel, [
            'verify_token'      => 'v',
            'app_secret'        => 's',
            'page_access_token' => 'PAGE_TOKEN_XYZ',
        ]);

        $contact = $channel->contacts()->create([
            'platform'         => InboxPlatform::FacebookMessenger->value,
            'external_user_id' => 'PSID_999',
            'display_name'     => 'Chị Lan',
        ]);

        /** @var InboxConversation $conv */
        $conv = InboxConversation::query()->create([
            'inbox_channel_id'         => $channel->id,
            'inbox_contact_id'         => $contact->id,
            'status'                   => 'open',
            'ai_mode'                  => ConversationAiMode::AiAuto->value,
            'unread_count'             => 2,
            'last_customer_message_at' => now()->subHours(2),
            'last_message_at'          => now()->subHours(2),
        ]);

        // Xem chi tiết hội thoại -> tự reset unread_count về 0
        $this->getJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}")
            ->assertOk()
            ->assertJsonPath('data.unread_count', 0)
            ->assertJsonPath('data.reply_window.can_send_free_reply', true);

        Http::fake([
            'https://graph.facebook.com/v21.0/me/messages*' => Http::response([
                'recipient_id' => 'PSID_999',
                'message_id'   => 'm_fb_sent_888',
            ], 200),
        ]);

        // Gửi tin từ Live Chat -> Job chạy (QUEUE_CONNECTION=sync trong test) gửi thẳng ra Graph API
        $replyRes = $this->postJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/messages", [
            'content' => 'Chào chị Lan, bên em gửi báo giá 500 hộp giấy ạ!',
        ])->assertStatus(202);

        $msgId = (int) $replyRes->json('data.id');
        $sentMsg = InboxMessage::query()->findOrFail($msgId);
        $this->assertSame(MessageDeliveryStatus::Sent->value, $sentMsg->delivery_status);
        $this->assertSame('m_fb_sent_888', $sentMsg->external_message_id);

        // Khi nhân viên nhắn trên kênh ai_auto -> tự tạm dừng AI
        $conv->refresh();
        $this->assertNotNull($conv->ai_paused_until);
        $this->assertTrue($conv->ai_paused_until->isFuture());

        // Kiểm tra khóa gửi tự do khi quá cửa sổ 24h
        $conv->forceFill(['last_customer_message_at' => now()->subHours(30)])->save();

        Queue::fake();
        $expiredReply = $this->postJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/messages", [
            'content' => 'Tin ngoài 24h không tag',
        ])->assertStatus(202);
        Queue::assertPushed(SendOutboundMessageJob::class);

        $expiredMsgId = (int) $expiredReply->json('data.id');
        app()->call([new SendOutboundMessageJob($expiredMsgId), 'handle']);

        $expiredMsg = InboxMessage::query()->findOrFail($expiredMsgId);
        $this->assertSame(MessageDeliveryStatus::Failed->value, $expiredMsg->delivery_status);
        $this->assertStringContainsString('24 giờ', (string) $expiredMsg->error_message);
    }

    public function test_facebook_sender_profile_falls_back_to_page_conversations_when_psid_lookup_fails(): void
    {
        $channel = InboxChannel::query()->create([
            'code'                => 'fb-fallback-name',
            'platform'            => InboxPlatform::FacebookMessenger->value,
            'external_channel_id' => 'PAGE_777',
            'name'                => 'FB Fallback Name',
            'default_ai_mode'     => ConversationAiMode::AiDraft->value,
        ]);
        app(ChannelTokenService::class)->writeCredentials($channel, [
            'page_access_token' => 'PAGE_TOKEN_FALLBACK',
        ]);

        Http::fake([
            'https://graph.facebook.com/v21.0/PSID_555*' => Http::response([
                'error' => ['message' => 'Missing permissions', 'code' => 100, 'error_subcode' => 33],
            ], 400),
            'https://graph.facebook.com/v21.0/PAGE_777/conversations*' => Http::response([
                'data' => [
                    [
                        'id'           => 't_12345',
                        'participants' => [
                            'data' => [
                                ['id' => 'PSID_555', 'name' => 'Huỳnh Tân'],
                                ['id' => 'PAGE_777', 'name' => 'Malibu Print'],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $driver = app(\Modules\OmniInbox\Drivers\FacebookMessengerDriver::class);
        $profile = $driver->fetchSenderProfile($channel, 'PSID_555');

        $this->assertSame('Huỳnh Tân', $profile['name'] ?? null);
        $this->assertNull($profile['avatar_url'] ?? null);
    }

    public function test_facebook_webhook_normalizes_and_deduplicates_sticker_attachments(): void
    {
        Queue::fake();
        Http::fake();

        $channel = InboxChannel::query()->create([
            'code'     => 'fb-sticker-dedupe',
            'platform' => InboxPlatform::FacebookMessenger->value,
            'name'     => 'FB Sticker Dedupe',
        ]);
        app(ChannelTokenService::class)->writeCredentials($channel, [
            'app_secret'        => 'SECRET_STK',
            'page_access_token' => 'PAGE_TOK_STK',
        ]);

        $stickerUrl = 'https://scontent.xx.fbcdn.net/v/t39.1997-6/thumbs_up.png';
        $payload = [
            'object' => 'page',
            'entry'  => [[
                'id'        => 'PAGE_STK',
                'messaging' => [[
                    'sender'    => ['id' => 'PSID_STK'],
                    'recipient' => ['id' => 'PAGE_STK'],
                    'timestamp' => 1765120000000,
                    'message'   => [
                        'mid'         => 'm_fb_sticker_01',
                        'attachments' => [
                            [
                                'type'    => 'image',
                                'payload' => [
                                    'url'        => $stickerUrl,
                                    'sticker_id' => 369239263222822,
                                ],
                            ],
                            [
                                'type'    => 'sticker',
                                'payload' => [
                                    'url'        => $stickerUrl,
                                    'sticker_id' => 369239263222822,
                                ],
                            ],
                        ],
                    ],
                ]],
            ]],
        ];

        $raw = json_encode($payload, JSON_THROW_ON_ERROR);
        $sig = 'sha256=' . hash_hmac('sha256', $raw, 'SECRET_STK');

        $this->call(
            'POST',
            "/api/v1/webhooks/omni-inbox/facebook_messenger/{$channel->code}",
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => $sig],
            $raw,
        )->assertOk();

        $msg = InboxMessage::query()->where('external_message_id', 'm_fb_sticker_01')->firstOrFail();
        $this->assertSame(MessageType::Sticker->value, $msg->message_type);
        $this->assertCount(1, $msg->attachments_json ?? []);
        $this->assertSame('sticker', $msg->attachments_json[0]['type'] ?? null);
        $this->assertSame(369239263222822, $msg->attachments_json[0]['sticker_id'] ?? null);
        $this->assertSame('[Đã gửi sticker]', $msg->conversation->last_message_preview);
    }
}
