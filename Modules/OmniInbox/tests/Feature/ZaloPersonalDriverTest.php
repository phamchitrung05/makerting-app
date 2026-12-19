<?php

namespace Modules\OmniInbox\Tests\Feature;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\DTOs\AgentRunResultDto;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\Identity\Models\User;
use Modules\OmniInbox\Ai\Presets\SalesConsultantPreset;
use Modules\OmniInbox\Contracts\QrSessionCapableDriverContract;
use Modules\OmniInbox\Contracts\TypingIndicatorDriverContract;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\OmniInbox\Drivers\ZaloPersonalDriver;
use Modules\OmniInbox\DTOs\InboundMessageDto;
use Modules\OmniInbox\DTOs\OutboundMessageDto;
use Modules\OmniInbox\Enums\ChannelAuthType;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Jobs\ProcessInboundDebounceJob;
use Modules\OmniInbox\Jobs\TypingHeartbeatJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\ChannelTokenService;
use Modules\OmniInbox\Services\ConversationAiOrchestrator;
use Modules\OmniInbox\Services\InboundMessageIngestService;
use Modules\WritingStyle\Enums\WritingContentType;
use Modules\WritingStyle\Enums\WritingProfileStatus;
use Modules\WritingStyle\Models\WritingProfile;
use Modules\WritingStyle\Services\DnaBlueprintService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử `ZaloPersonalDriver`, `ZaloPersonalBridgeClient`
 * và `ZaloPersonalWebhookParser` (M2 Phần 2).
 * =====================================================================
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Các request Webhook HMAC giả lập & `Http::fake()` cho `zca-bridge`.
 * - OUTPUT: Đảm bảo đăng ký Driver, QR login -> lưu Vault, restore, gửi tin Group/User,
 *           typing indicator và phân loại tin Chủ shop vs Khách qua `WebhookController`.
 * =====================================================================
 */
class ZaloPersonalDriverTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('omniinbox.zca_bridge.url', 'http://127.0.0.1:3099');
        Config::set('omniinbox.zca_bridge.secret', 'test-bridge-secret');
        Config::set('omniinbox.zca_bridge.webhook_hmac_secret', 'test-bridge-secret');
    }

    /**
     * CHỨC NĂNG: Tạo chữ ký HMAC-SHA256 chuẩn `zca-bridge` cho body thô.
     */
    private function signWebhook(string $rawBody, string $secret = 'test-bridge-secret'): string
    {
        return 'sha256=' . hash_hmac('sha256', $rawBody, $secret);
    }

    /**
     * CHỨC NĂNG: Tạo fixture kênh Zalo Cá nhân dùng chung trong test.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function createZaloPersonalChannel(array $overrides = []): InboxChannel
    {
        static $seq = 0;
        $seq++;

        return InboxChannel::query()->create(array_merge([
            'code'                => "zalo-personal-fix-{$seq}",
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'auth_type'           => ChannelAuthType::QrSession->value,
            'name'                => "Zalo Personal Test {$seq}",
            'external_channel_id' => '617393004545834671',
            'default_ai_mode'     => ConversationAiMode::AiAuto->value,
            'status'              => ChannelStatus::Active->value,
            'settings_json'       => [],
        ], $overrides));
    }

    /**
     * CHỨC NĂNG: Kiểm chứng `InboxDriverManager` đăng ký `ZaloPersonalDriver` đầy đủ capabilities.
     */
    public function test_driver_manager_registers_zalo_personal_driver_with_qr_and_typing_capabilities(): void
    {
        /** @var InboxDriverManager $manager */
        $manager = app(InboxDriverManager::class);

        $this->assertTrue($manager->supports(InboxPlatform::ZaloPersonal->value));

        $driver = $manager->driver(InboxPlatform::ZaloPersonal->value);
        $this->assertInstanceOf(ZaloPersonalDriver::class, $driver);
        $this->assertInstanceOf(QrSessionCapableDriverContract::class, $driver);
        $this->assertInstanceOf(TypingIndicatorDriverContract::class, $driver);

        $channel = new InboxChannel([
            'code'     => 'zalo-p-window',
            'platform' => InboxPlatform::ZaloPersonal->value,
            'name'     => 'Zalo Cá nhân',
        ]);
        $conv = new InboxConversation();

        $window = $driver->checkReplyWindow($channel, $conv);
        $this->assertTrue($window->canSendFreeReply);
        $this->assertFalse($window->requiresTagOrTemplate);

        $this->assertTrue(InboxPlatform::ZaloPersonal->isImplemented());

        $admin = User::query()->create([
            'name'     => 'Admin Options',
            'email'    => 'admin.options@makerting.local',
            'password' => bcrypt('secret123'),
        ]);
        Sanctum::actingAs($admin);
        $optionsRes = $this->getJson('/api/v1/admin/omni-inbox/options')->assertOk();
        $zaloPersonalOption = collect($optionsRes->json('data.platforms'))
            ->firstWhere('value', InboxPlatform::ZaloPersonal->value);
        $this->assertNotNull($zaloPersonalOption);
        $this->assertTrue((bool) $zaloPersonalOption['is_ready']);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng luồng QR login -> poll lưu credentials mã hóa Vault -> restore -> testConnection -> send & typing.
     */
    public function test_driver_handles_qr_flow_vault_encryption_restore_send_and_typing(): void
    {
        $channel = InboxChannel::query()->create([
            'code'      => 'zalo-bot-qr',
            'platform'  => InboxPlatform::ZaloPersonal->value,
            'auth_type' => ChannelAuthType::QrSession->value,
            'name'      => 'Trợ lý Zalo Test',
            'status'    => ChannelStatus::Disconnected->value,
        ]);

        Http::fake([
            'http://127.0.0.1:3099/sessions/zalo-bot-qr/qr' => Http::response([
                'ok'           => true,
                'channel_code' => 'zalo-bot-qr',
                'state'        => 'qr_pending',
                'qr_base64'    => 'data:image/png;base64,FAKEQR==',
                'expires_in'   => 90,
            ], 200),
            'http://127.0.0.1:3099/sessions/zalo-bot-qr/status*' => Http::response([
                'ok'           => true,
                'channel_code' => 'zalo-bot-qr',
                'state'        => 'connected',
                'own_uid'      => '999000111',
                'display_name' => 'Trợ lý Malibu',
                'avatar_url'   => 'https://cdn.example.test/bot.png',
                'credentials'  => [
                    'cookie'     => [['name' => 'zpw_sek', 'value' => 'cookie-secret']],
                    'imei'       => 'imei-123456',
                    'user_agent' => 'ChromeTest/131',
                ],
            ], 200),
            'http://127.0.0.1:3099/sessions/zalo-bot-qr/restore' => Http::response([
                'ok'           => true,
                'channel_code' => 'zalo-bot-qr',
                'state'        => 'connected',
                'own_uid'      => '999000111',
            ], 200),
            'http://127.0.0.1:3099/sessions/zalo-bot-qr/typing' => Http::response(['ok' => true], 200),
            'http://127.0.0.1:3099/sessions/zalo-bot-qr/send'   => Http::response([
                'ok'                  => true,
                'external_message_id' => '778899',
                'sent_at_ms'          => 1733830000000,
            ], 200),
        ]);

        /** @var ZaloPersonalDriver $driver */
        $driver = app(InboxDriverManager::class)->driver(InboxPlatform::ZaloPersonal->value);

        // 1. Start QR
        $qrRes = $driver->startQrLogin($channel);
        $this->assertSame('qr_pending', $qrRes['state']);
        $this->assertSame('data:image/png;base64,FAKEQR==', $qrRes['qr_base64']);

        // 2. Poll QR -> lưu credentials mã hóa vào CredentialVault & active channel
        $pollRes = $driver->pollQrStatus($channel);
        $this->assertSame('connected', $pollRes['state']);
        $this->assertArrayNotHasKey('credentials', $pollRes);

        $freshChannel = $channel->fresh();
        $this->assertSame(ChannelStatus::Active->value, $freshChannel->status);
        $this->assertSame('999000111', $freshChannel->external_channel_id);
        $this->assertSame('https://cdn.example.test/bot.png', $freshChannel->avatar_url);

        $storedCreds = app(ChannelTokenService::class)->readCredentials($freshChannel);
        $this->assertSame('imei-123456', $storedCreds['imei']);
        $this->assertSame('999000111', $storedCreds['own_uid']);
        $this->assertIsArray($storedCreds['cookie']);

        // 3. Test connection & restore session
        $testRes = $driver->testConnection($freshChannel);
        $this->assertTrue($testRes['ok']);
        $this->assertSame('999000111', $testRes['profile']['id']);

        $restoreRes = $driver->restoreSession($freshChannel);
        $this->assertSame('connected', $restoreRes['state']);

        // 4. Send typing & group message
        $contact = $freshChannel->contacts()->create([
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'g_888999',
            'display_name'     => 'Nhóm Đơn Túi Giấy',
        ]);
        $conv = InboxConversation::query()->create([
            'inbox_channel_id' => $freshChannel->id,
            'inbox_contact_id' => $contact->id,
            'thread_type'      => 'group',
        ]);

        $driver->sendTypingIndicator($freshChannel, $conv, 'typing_on');
        $sendRes = $driver->send($freshChannel, $conv, new OutboundMessageDto(
            recipientExternalId: 'g_888999',
            text: 'Dạ em gửi báo giá cho chị Lan ạ',
            attachments: [['type' => 'image', 'url' => 'https://malibuprint.vn/mockup.png']],
        ));

        $this->assertSame('sent', $sendRes['delivery_status']);
        $this->assertSame('778899', $sendRes['external_message_id']);

        Http::assertSent(static function (HttpClientRequest $req): bool {
            return str_ends_with($req->url(), '/sessions/zalo-bot-qr/send')
                && $req->hasHeader('X-Bridge-Secret', 'test-bridge-secret')
                && $req['thread_id'] === 'g_888999'
                && $req['thread_type'] === 'group';
        });
    }

    /**
     * CHỨC NĂNG: Kiểm chứng Webhook Zalo Cá nhân kiểm tra chữ ký HMAC, phân biệt tin khách vs tin chủ shop trong nhóm,
     * tự tạm dừng AI khi chủ shop nhắn và chuyển kênh về `error` khi nhận `session.disconnected`.
     */
    public function test_webhook_verifies_hmac_handles_group_owner_vs_customer_and_disconnect_event(): void
    {
        Queue::fake();

        $channel = InboxChannel::query()->create([
            'code'                => 'zalo-bot-wh',
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'auth_type'           => ChannelAuthType::QrSession->value,
            'external_channel_id' => '999000111',
            'name'                => 'Trợ lý Zalo WH',
            'default_ai_mode'     => ConversationAiMode::AiAuto->value,
            'status'              => ChannelStatus::Active->value,
            'settings_json'       => [
                'owner_zalo_uids' => ['u_owner_trung'],
            ],
        ]);

        // 1. Sai chữ ký HMAC -> HTTP 403
        $badPayload = json_encode(['event_type' => 'message', 'thread_id' => 'g_1', 'content' => 'hi']);
        $this->call('POST', '/api/v1/webhooks/omni-inbox/zalo_personal/zalo-bot-wh', [], [], [], [
            'CONTENT_TYPE'           => 'application/json',
            'HTTP_X_ZCA_BRIDGE_SIGNATURE' => 'sha256=invalid',
        ], $badPayload)->assertStatus(403);

        // 2. Tin nhắn từ khách hàng trong nhóm -> Inbound / Customer
        $customerBody = (string) json_encode([
            'event_id'            => 'zca_msg_101',
            'event_type'          => 'message',
            'thread_id'           => 'g_group_100',
            'thread_type'         => 'group',
            'thread_name'         => 'Đơn Túi Kraft - Chị Lan',
            'sender_uid'          => 'u_customer_lan',
            'sender_name'         => 'Chị Lan',
            'is_self'             => false,
            'message_type'        => 'text',
            'content'             => 'Báo giá giúp chị 1.000 túi nha',
            'external_message_id' => '101',
            'sent_at_ms'          => now()->subMinute()->getTimestampMs(),
        ], JSON_UNESCAPED_UNICODE);

        $this->call('POST', '/api/v1/webhooks/omni-inbox/zalo_personal/zalo-bot-wh', [], [], [], [
            'CONTENT_TYPE'                => 'application/json',
            'HTTP_X_ZCA_BRIDGE_SIGNATURE' => $this->signWebhook($customerBody),
        ], $customerBody)->assertOk()->assertJsonPath('persisted', 1);

        $conv = InboxConversation::query()->where('inbox_channel_id', $channel->id)->firstOrFail();
        $this->assertSame('Đơn Túi Kraft - Chị Lan', $conv->contact->display_name);
        $this->assertSame(1, $conv->unread_count);

        // 3. Tin nhắn từ Chủ shop (uid trong owner_zalo_uids) trong cùng nhóm -> lưu Outbound/Staff & tự pause AI
        $ownerBody = (string) json_encode([
            'event_id'            => 'zca_msg_102',
            'event_type'          => 'message',
            'thread_id'           => 'g_group_100',
            'thread_type'         => 'group',
            'thread_name'         => 'Đơn Túi Kraft - Chị Lan',
            'sender_uid'          => 'u_owner_trung',
            'sender_name'         => 'Anh Trung',
            'is_self'             => false,
            'message_type'        => 'text',
            'content'             => 'Chị Lan ơi để em tính giá sỉ gửi chị ngay nhé',
            'external_message_id' => '102',
            'sent_at_ms'          => now()->getTimestampMs(),
        ], JSON_UNESCAPED_UNICODE);

        $this->call('POST', '/api/v1/webhooks/omni-inbox/zalo_personal/zalo-bot-wh', [], [], [], [
            'CONTENT_TYPE'                => 'application/json',
            'HTTP_X_ZCA_BRIDGE_SIGNATURE' => $this->signWebhook($ownerBody),
        ], $ownerBody)->assertOk()->assertJsonPath('persisted', 1);

        $ownerMsg = InboxMessage::query()
            ->where('conversation_id', $conv->id)
            ->where('external_message_id', '102')
            ->firstOrFail();
        $this->assertSame(MessageDirection::Outbound->value, $ownerMsg->direction);
        $this->assertSame(MessageSenderType::Staff->value, $ownerMsg->sender_type);
        $this->assertSame('owner', data_get($ownerMsg->platform_payload_json, 'sender_role'));
        $this->assertTrue($conv->fresh()->ai_paused_until?->isFuture() ?? false);

        // 4. Sự kiện session.disconnected -> chuyển trạng thái kênh sang disconnected
        $discBody = (string) json_encode([
            'event_id'   => 'zca_disc_1',
            'event_type' => 'session.disconnected',
            'close_code' => 3003,
            'reason'     => 'Kicked by another web session',
        ]);

        $this->call('POST', '/api/v1/webhooks/omni-inbox/zalo_personal/zalo-bot-wh', [], [], [], [
            'CONTENT_TYPE'                => 'application/json',
            'HTTP_X_ZCA_BRIDGE_SIGNATURE' => $this->signWebhook($discBody),
        ], $discBody)->assertOk();

        $this->assertSame(ChannelStatus::Disconnected->value, $channel->fresh()->status);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng 4 endpoint Admin QR API (`/qr/start`, `/qr/status`, `/qr/restore`, `/qr/disconnect`),
     * cờ `qr_capable`/`qr_ready` trên `InboxChannelResource` và chặn kênh không hỗ trợ QR (HTTP 422).
     */
    public function test_admin_qr_session_endpoints_manage_lifecycle_and_guard_non_qr_channels(): void
    {
        $admin = User::query()->create([
            'name'     => 'Admin QR',
            'email'    => 'admin.qr@makerting.local',
            'password' => bcrypt('secret123'),
        ]);
        Sanctum::actingAs($admin);

        $zaloPersonal = InboxChannel::query()->create([
            'code'      => 'zalo-api-qr-1',
            'platform'  => InboxPlatform::ZaloPersonal->value,
            'auth_type' => ChannelAuthType::QrSession->value,
            'name'      => 'Zalo Cá nhân API',
            'status'    => ChannelStatus::Disconnected->value,
        ]);

        $fbChannel = InboxChannel::query()->create([
            'code'      => 'fb-non-qr-1',
            'platform'  => InboxPlatform::FacebookMessenger->value,
            'auth_type' => ChannelAuthType::Token->value,
            'name'      => 'FB Non-QR',
            'status'    => ChannelStatus::Active->value,
        ]);

        // Kênh Facebook không hỗ trợ QR -> 422
        $this->postJson("/api/v1/admin/omni-inbox/channels/{$fbChannel->id}/qr/start")
            ->assertStatus(422);

        Http::fake([
            'http://127.0.0.1:3099/sessions/zalo-api-qr-1/qr' => Http::response([
                'ok'           => true,
                'channel_code' => 'zalo-api-qr-1',
                'state'        => 'qr_pending',
                'qr_base64'    => 'data:image/png;base64,APIQR==',
            ], 200),
            'http://127.0.0.1:3099/sessions/zalo-api-qr-1/status*' => Http::response([
                'ok'           => true,
                'channel_code' => 'zalo-api-qr-1',
                'state'        => 'connected',
                'own_uid'      => '888000111',
                'display_name' => 'Bot Zalo API',
                'avatar_url'   => 'https://cdn.example.test/api-bot.png',
                'credentials'  => [
                    'cookie'     => [['name' => 'zpw_sek', 'value' => 'api-cookie']],
                    'imei'       => 'imei-api-001',
                    'user_agent' => 'ChromeApi/131',
                ],
            ], 200),
            'http://127.0.0.1:3099/sessions/zalo-api-qr-1/restore' => Http::response([
                'ok'           => true,
                'channel_code' => 'zalo-api-qr-1',
                'state'        => 'connected',
                'own_uid'      => '888000111',
            ], 200),
            'http://127.0.0.1:3099/sessions/zalo-api-qr-1/disconnect' => Http::response([
                'ok'           => true,
                'channel_code' => 'zalo-api-qr-1',
                'state'        => 'disconnected',
            ], 200),
        ]);

        // 1. POST /qr/start
        $this->postJson("/api/v1/admin/omni-inbox/channels/{$zaloPersonal->id}/qr/start")
            ->assertOk()
            ->assertJsonPath('data.qr.state', 'qr_pending')
            ->assertJsonPath('data.qr.qr_base64', 'data:image/png;base64,APIQR==')
            ->assertJsonPath('data.channel.qr_capable', true)
            ->assertJsonPath('data.channel.qr_ready', false);

        // 2. GET /qr/status -> lưu Vault & trả qr_ready = true
        $this->getJson("/api/v1/admin/omni-inbox/channels/{$zaloPersonal->id}/qr/status")
            ->assertOk()
            ->assertJsonPath('data.session.state', 'connected')
            ->assertJsonPath('data.channel.status', ChannelStatus::Active->value)
            ->assertJsonPath('data.channel.external_channel_id', '888000111')
            ->assertJsonPath('data.channel.qr_capable', true)
            ->assertJsonPath('data.channel.qr_ready', true)
            ->assertJsonPath('data.channel.has_qr_session', true);

        // 3. POST /qr/restore
        $this->postJson("/api/v1/admin/omni-inbox/channels/{$zaloPersonal->id}/qr/restore")
            ->assertOk()
            ->assertJsonPath('data.session.state', 'connected')
            ->assertJsonPath('data.channel.status', ChannelStatus::Active->value);

        // 4. POST /qr/disconnect -> đặt lại status = disconnected
        $this->postJson("/api/v1/admin/omni-inbox/channels/{$zaloPersonal->id}/qr/disconnect")
            ->assertOk()
            ->assertJsonPath('data.session.state', 'disconnected')
            ->assertJsonPath('data.channel.status', ChannelStatus::Disconnected->value)
            ->assertJsonPath('data.channel.qr_ready', false);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng Artisan command `omni-inbox:zca-restore-sessions` chỉ khôi phục các kênh active có credentials.
     */
    public function test_artisan_command_restores_active_zalo_personal_sessions_and_skips_incomplete(): void
    {
        $activeWithCreds = InboxChannel::query()->create([
            'code'      => 'zalo-cmd-ok',
            'platform'  => InboxPlatform::ZaloPersonal->value,
            'auth_type' => ChannelAuthType::QrSession->value,
            'name'      => 'Zalo Active Creds',
            'status'    => ChannelStatus::Active->value,
        ]);
        app(ChannelTokenService::class)->writeCredentials($activeWithCreds, [
            'cookie'     => [['name' => 'zpw_sek', 'value' => 'cmd-cookie']],
            'imei'       => 'imei-cmd-1',
            'user_agent' => 'AgentCmd/1.0',
            'own_uid'    => '777000111',
        ]);

        InboxChannel::query()->create([
            'code'      => 'zalo-cmd-missing',
            'platform'  => InboxPlatform::ZaloPersonal->value,
            'auth_type' => ChannelAuthType::QrSession->value,
            'name'      => 'Zalo Missing Creds',
            'status'    => ChannelStatus::Active->value,
        ]);

        Http::fake([
            'http://127.0.0.1:3099/sessions/zalo-cmd-ok/restore' => Http::response([
                'ok'           => true,
                'channel_code' => 'zalo-cmd-ok',
                'state'        => 'connected',
                'own_uid'      => '777000111',
            ], 200),
        ]);

        $this->artisan('omni-inbox:zca-restore-sessions')
            ->expectsOutputToContain('Tổng kết: 1 khôi phục, 1 bỏ qua, 0 lỗi.')
            ->assertSuccessful();

        Http::assertSentCount(1);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng logic Nhóm 3 bên: lưu `thread_type = group`, chờ `group_grace_seconds`,
     * lệnh nhanh `/ai off` & `/ai on` của Chủ shop và kích hoạt `analysisOnly` khi Chủ shop chat trực tiếp.
     */
    public function test_group_grace_window_owner_pause_analysis_only_and_quick_commands(): void
    {
        Queue::fake();

        $channel = InboxChannel::query()->create([
            'code'                => 'zalo-group-logic',
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'auth_type'           => ChannelAuthType::QrSession->value,
            'external_channel_id' => '999000111',
            'name'                => 'Trợ lý Nhóm 3 bên',
            'default_ai_mode'     => ConversationAiMode::AiAuto->value,
            'status'              => ChannelStatus::Active->value,
            'settings_json'       => [
                'owner_zalo_uids'     => ['u_owner_trung'],
                'group_grace_seconds' => 35,
                'owner_pause_minutes' => 20,
            ],
        ]);

        /** @var InboundMessageIngestService $ingest */
        $ingest = app(InboundMessageIngestService::class);

        // 1. Khách nhắn vào nhóm -> hẹn ProcessInboundDebounceJob với analysisOnly=false & delay ~35s
        $cusMsg = $ingest->ingest($channel, new InboundMessageDto(
            externalUserId: 'g_3party_1',
            externalMessageId: 'grp_m_1',
            content: 'Shop ơi in 500 hộp giấy bao nhiêu ạ?',
            sentAt: now()->toImmutable(),
            senderDisplayName: 'Nhóm Đơn Hộp - Chị Lan',
            threadType: 'group',
            threadTitle: 'Nhóm Đơn Hộp - Chị Lan',
            senderRole: 'customer',
            senderUid: 'u_cus_lan',
            rawPayload: ['sender_name' => 'Chị Lan', 'sender_role' => 'customer'],
        ));

        $conv = $cusMsg->conversation;
        $this->assertSame('group', $conv->thread_type);
        $customerToken = $conv->debounce_token;

        Queue::assertPushed(ProcessInboundDebounceJob::class, static function (ProcessInboundDebounceJob $job) use ($conv, $customerToken): bool {
            return $job->conversationId === $conv->id
                && $job->debounceToken === $customerToken
                && $job->analysisOnly === false
                && $job->delay !== null;
        });

        // 2. Chủ shop gõ /ai off trong nhóm -> khóa human_takeover
        $ingest->ingest($channel, new InboundMessageDto(
            externalUserId: 'g_3party_1',
            externalMessageId: 'grp_m_2',
            content: '/ai off',
            sentAt: now()->toImmutable(),
            isEcho: true,
            threadType: 'group',
            threadTitle: 'Nhóm Đơn Hộp - Chị Lan',
            senderRole: 'owner',
            senderUid: 'u_owner_trung',
            rawPayload: ['sender_name' => 'Anh Trung', 'sender_role' => 'owner'],
        ));
        $this->assertSame(ConversationAiMode::HumanTakeover->value, $conv->fresh()->ai_mode);
        $this->assertNotSame($customerToken, $conv->fresh()->debounce_token);

        // 3. Chủ shop gõ /ai on -> mở lại ai_auto và xóa ai_paused_until
        $ingest->ingest($channel, new InboundMessageDto(
            externalUserId: 'g_3party_1',
            externalMessageId: 'grp_m_3',
            content: '/ai on',
            sentAt: now()->toImmutable(),
            isEcho: true,
            threadType: 'group',
            threadTitle: 'Nhóm Đơn Hộp - Chị Lan',
            senderRole: 'owner',
            senderUid: 'u_owner_trung',
            rawPayload: ['sender_name' => 'Anh Trung', 'sender_role' => 'owner'],
        ));
        $this->assertSame(ConversationAiMode::AiAuto->value, $conv->fresh()->ai_mode);
        $this->assertNull($conv->fresh()->ai_paused_until);

        // 4. Chủ shop nhắn tư vấn bình thường -> tạm dừng AI ~20 phút và đẩy analysisOnly = true
        $ingest->ingest($channel, new InboundMessageDto(
            externalUserId: 'g_3party_1',
            externalMessageId: 'grp_m_4',
            content: 'Để anh báo giá ưu đãi cho chị Lan luôn',
            sentAt: now()->toImmutable(),
            isEcho: true,
            threadType: 'group',
            threadTitle: 'Nhóm Đơn Hộp - Chị Lan',
            senderRole: 'owner',
            senderUid: 'u_owner_trung',
            rawPayload: ['sender_name' => 'Anh Trung', 'sender_role' => 'owner'],
        ));

        $pausedUntil = $conv->fresh()->ai_paused_until;
        $this->assertNotNull($pausedUntil);
        $this->assertTrue($pausedUntil->greaterThan(now()->addMinutes(18)));

        $ownerToken = $conv->fresh()->debounce_token;
        Queue::assertPushed(ProcessInboundDebounceJob::class, static function (ProcessInboundDebounceJob $job) use ($conv, $ownerToken): bool {
            return $job->conversationId === $conv->id
                && $job->debounceToken === $ownerToken
                && $job->analysisOnly === true;
        });
    }

    /**
     * CHỨC NĂNG: Kiểm chứng chế độ nhóm `mention_only` (nhận diện `@Trợ lý` hoặc UID mention) và `after_hours`.
     */
    public function test_group_reply_modes_mention_only_and_after_hours_switch_between_analysis_and_reply(): void
    {
        Queue::fake();
        $ingest = app(InboundMessageIngestService::class);

        // A. mention_only
        $mentionChannel = InboxChannel::query()->create([
            'code'                => 'zalo-mention-mode',
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'auth_type'           => ChannelAuthType::QrSession->value,
            'external_channel_id' => '999000555',
            'name'                => 'Zalo Mention Only',
            'default_ai_mode'     => ConversationAiMode::AiAuto->value,
            'status'              => ChannelStatus::Active->value,
            'settings_json'       => [
                'group_reply_mode' => 'mention_only',
                'mention_keywords' => ['@Trợ lý'],
            ],
        ]);

        // Không có tag -> chỉ analysisOnly=true
        $m1 = $ingest->ingest($mentionChannel, new InboundMessageDto(
            externalUserId: 'g_mention_1',
            externalMessageId: 'mm_1',
            content: 'Chị đang bàn với anh Trung chút',
            threadType: 'group',
            threadTitle: 'Nhóm Bàn Đơn',
        ));
        $tok1 = $m1->conversation->debounce_token;
        Queue::assertPushed(ProcessInboundDebounceJob::class, static fn (ProcessInboundDebounceJob $j): bool => $j->debounceToken === $tok1 && $j->analysisOnly === true);

        // Có từ khóa @Trợ lý -> analysisOnly=false (cho phép trả lời)
        $m2 = $ingest->ingest($mentionChannel, new InboundMessageDto(
            externalUserId: 'g_mention_1',
            externalMessageId: 'mm_2',
            content: '@Trợ lý gửi lại kích thước giúp chị nhé',
            threadType: 'group',
            threadTitle: 'Nhóm Bàn Đơn',
        ));
        $tok2 = $m2->conversation->debounce_token;
        Queue::assertPushed(ProcessInboundDebounceJob::class, static fn (ProcessInboundDebounceJob $j): bool => $j->debounceToken === $tok2 && $j->analysisOnly === false);

        // B. after_hours (21:00 -> 08:00)
        $afterHoursChannel = InboxChannel::query()->create([
            'code'                => 'zalo-after-hours',
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'auth_type'           => ChannelAuthType::QrSession->value,
            'external_channel_id' => '999000666',
            'name'                => 'Zalo After Hours',
            'default_ai_mode'     => ConversationAiMode::AiAuto->value,
            'status'              => ChannelStatus::Active->value,
            'settings_json'       => [
                'group_reply_mode'   => 'after_hours',
                'after_hours_window' => ['start' => '21:00', 'end' => '08:00'],
            ],
        ]);

        Carbon::setTestNow(Carbon::create(2026, 12, 10, 14, 0, 0, 'Asia/Ho_Chi_Minh'));
        $mDay = $ingest->ingest($afterHoursChannel, new InboundMessageDto(
            externalUserId: 'g_ah_1',
            externalMessageId: 'ah_1',
            content: 'Alo buổi chiều',
            threadType: 'group',
            threadTitle: 'Nhóm Ngoài Giờ',
        ));
        $tokDay = $mDay->conversation->debounce_token;
        Queue::assertPushed(ProcessInboundDebounceJob::class, static fn (ProcessInboundDebounceJob $j): bool => $j->debounceToken === $tokDay && $j->analysisOnly === true);

        Carbon::setTestNow(Carbon::create(2026, 12, 10, 22, 30, 0, 'Asia/Ho_Chi_Minh'));
        $mNight = $ingest->ingest($afterHoursChannel, new InboundMessageDto(
            externalUserId: 'g_ah_1',
            externalMessageId: 'ah_2',
            content: 'Alo buổi tối',
            threadType: 'group',
            threadTitle: 'Nhóm Ngoài Giờ',
        ));
        $tokNight = $mNight->conversation->debounce_token;
        Queue::assertPushed(ProcessInboundDebounceJob::class, static fn (ProcessInboundDebounceJob $j): bool => $j->debounceToken === $tokNight && $j->analysisOnly === false);
        Carbon::setTestNow();
    }

    /**
     * CHỨC NĂNG: Kiểm chứng `ConversationAiOrchestrator` gắn đúng vai người nói trong Nhóm 3 bên
     * và hội thoại `zalo_personal` gộp chung theo SĐT chuẩn hóa với `facebook_messenger`.
     */
    public function test_group_multi_speaker_prompt_and_phone_merge_with_facebook(): void
    {
        Queue::fake();

        $admin = User::query()->create([
            'name'     => 'Admin Group Prompt',
            'email'    => 'admin.grp@makerting.local',
            'password' => bcrypt('secret123'),
        ]);
        Sanctum::actingAs($admin);

        $zaloPersonal = InboxChannel::query()->create([
            'code'            => 'zalo-prompt-grp',
            'platform'        => InboxPlatform::ZaloPersonal->value,
            'auth_type'       => ChannelAuthType::QrSession->value,
            'name'            => 'Trợ lý Zalo Group',
            'default_ai_mode' => ConversationAiMode::AiDraft->value,
            'status'          => ChannelStatus::Active->value,
        ]);

        $fbChannel = InboxChannel::query()->create([
            'code'            => 'fb-merge-zp',
            'platform'        => InboxPlatform::FacebookMessenger->value,
            'auth_type'       => ChannelAuthType::Token->value,
            'name'            => 'Fanpage Merge',
            'default_ai_mode' => ConversationAiMode::AiDraft->value,
            'status'          => ChannelStatus::Active->value,
        ]);

        // 1. Multi-speaker group prompt
        $grpContact = $zaloPersonal->contacts()->create([
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'g_multi_1',
            'display_name'     => 'Nhóm In Túi Chị Lan',
            'phone'            => '+84 909 555 888',
        ]);
        $grpConv = InboxConversation::query()->create([
            'inbox_channel_id'         => $zaloPersonal->id,
            'inbox_contact_id'         => $grpContact->id,
            'thread_type'              => 'group',
            'ai_mode'                  => ConversationAiMode::AiDraft->value,
            'last_customer_message_at' => now()->subMinute(),
            'last_message_at'          => now()->subMinute(),
        ]);

        InboxMessage::query()->create([
            'conversation_id'       => $grpConv->id,
            'direction'             => MessageDirection::Inbound->value,
            'sender_type'           => MessageSenderType::Customer->value,
            'content'               => 'Chị đặt 1.000 túi kraft nhé',
            'platform_payload_json' => ['sender_role' => 'customer', 'sender_name' => 'Chị Lan'],
            'sent_at'               => now()->subMinutes(5),
        ]);
        InboxMessage::query()->create([
            'conversation_id'       => $grpConv->id,
            'direction'             => MessageDirection::Outbound->value,
            'sender_type'           => MessageSenderType::Staff->value,
            'content'               => 'Đơn này anh giảm riêng 5% cho chị Lan nhé em',
            'platform_payload_json' => ['sender_role' => 'owner', 'sender_name' => 'Anh Trung'],
            'sent_at'               => now()->subMinutes(3),
        ]);
        InboxMessage::query()->create([
            'conversation_id'       => $grpConv->id,
            'direction'             => MessageDirection::Outbound->value,
            'sender_type'           => MessageSenderType::AiAuto->value,
            'content'               => 'Dạ em đã ghi nhận mức ưu đãi 5% ạ',
            'platform_payload_json' => ['sender_role' => 'assistant'],
            'sent_at'               => now()->subMinutes(2),
        ]);

        $capturedPrompt = '';
        $fakeRunner = $this->mock(AgentStudioRunner::class);
        $fakeRunner->shouldReceive('runSync')
            ->once()
            ->andReturnUsing(function (AgentRunInputDto $input) use (&$capturedPrompt): AgentRunResultDto {
                $capturedPrompt = (string) $input->prompt;

                return new AgentRunResultDto(
                    executionId: 'exec-grp-1',
                    agentId: 1,
                    agentCode: SalesConsultantPreset::CODE,
                    conversationId: null,
                    text: 'Dạ theo mức giảm 5% anh Trung vừa báo, em lên đơn luôn cho chị Lan nhé.',
                    aiRunId: 'run-grp-1',
                );
            });

        app(ConversationAiOrchestrator::class)->handleConversation($grpConv->id);

        $this->assertStringContainsString('Nhóm chat 3 bên', $capturedPrompt);
        $this->assertStringContainsString('Quy tắc Nhóm 3 bên', $capturedPrompt);
        $this->assertStringContainsString('Khách - Chị Lan: Chị đặt 1.000 túi kraft nhé', $capturedPrompt);
        $this->assertStringContainsString('Chủ shop - Anh Trung: Đơn này anh giảm riêng 5% cho chị Lan nhé em', $capturedPrompt);
        $this->assertStringContainsString('Trợ lý AI: Dạ em đã ghi nhận mức ưu đãi 5% ạ', $capturedPrompt);

        // 2. Gộp theo SĐT chuẩn hóa giữa Facebook và Zalo Cá nhân
        $fbContact = $fbChannel->contacts()->create([
            'platform'         => InboxPlatform::FacebookMessenger->value,
            'external_user_id' => 'PSID_MERGE_ZP',
            'display_name'     => 'Chị Lan FB',
            'phone'            => '0909.555.888',
        ]);
        InboxConversation::query()->create([
            'inbox_channel_id' => $fbChannel->id,
            'inbox_contact_id' => $fbContact->id,
            'unread_count'     => 2,
            'last_message_at'  => now(),
        ]);

        $this->getJson('/api/v1/admin/omni-inbox/conversations')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.merged_group_key', 'phone:0909555888')
            ->assertJsonCount(2, 'data.items.0.linked_threads');
    }

    /**
     * CHỨC NĂNG: Kiểm chứng 3 bản vá vận hành VPS:
     * 1) `webhook_url` không bị đè bởi host trình duyệt khi `webhook_base_url` rỗng (chỉ gửi khi cấu hình rõ).
     * 2) `resolveWebhookSecret()` fallback sang `secret` kể cả khi `webhook_hmac_secret` là chuỗi rỗng `""`.
     * 3) `ZaloPersonalDriver::send()` tự chuẩn hóa URL đính kèm tương đối (`/storage/...`) thành `http(s)://...`.
     */
    public function test_vps_hardening_webhook_base_url_secret_fallback_and_relative_attachment_urls(): void
    {
        Config::set('omniinbox.zca_bridge.url', 'http://127.0.0.1:3099');
        Config::set('omniinbox.zca_bridge.secret', 'fallback-secret-999');
        Config::set('omniinbox.zca_bridge.webhook_hmac_secret', '');
        Config::set('omniinbox.zca_bridge.webhook_base_url', '');
        Config::set('app.url', 'https://crm.malibuprint.vn');

        $channel = InboxChannel::query()->create([
            'code'      => 'zalo-vps-hardening',
            'platform'  => InboxPlatform::ZaloPersonal->value,
            'auth_type' => ChannelAuthType::QrSession->value,
            'name'      => 'Zalo VPS Check',
            'status'    => ChannelStatus::Active->value,
        ]);

        $contact = $channel->contacts()->create([
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'g_vps_100',
            'display_name'     => 'Nhóm VPS Test',
        ]);
        $conv = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'thread_type'      => 'group',
            'last_message_at'  => now(),
        ]);

        $capturedQrBodyNoBase = null;
        $capturedQrBodyWithBase = null;
        $capturedSendBody = null;

        Http::fake([
            'http://127.0.0.1:3099/sessions/zalo-vps-hardening/qr' => function (HttpClientRequest $req) use (&$capturedQrBodyNoBase, &$capturedQrBodyWithBase) {
                if ($capturedQrBodyNoBase === null) {
                    $capturedQrBodyNoBase = $req->data();
                } else {
                    $capturedQrBodyWithBase = $req->data();
                }

                return Http::response([
                    'ok'        => true,
                    'state'     => 'qr_pending',
                    'qr_base64' => 'data:image/png;base64,AAAA',
                ], 200);
            },
            'http://127.0.0.1:3099/sessions/zalo-vps-hardening/send' => function (HttpClientRequest $req) use (&$capturedSendBody) {
                $capturedSendBody = $req->data();

                return Http::response([
                    'ok'                  => true,
                    'external_message_id' => 'msg_vps_01',
                ], 200);
            },
        ]);

        /** @var ZaloPersonalDriver $driver */
        $driver = app(InboxDriverManager::class)->driver(InboxPlatform::ZaloPersonal->value);

        // 1 & 2: webhook_base_url trống -> không gửi webhook_url; webhook_hmac_secret rỗng -> fallback secret
        $driver->startQrLogin($channel);
        $this->assertArrayNotHasKey('webhook_url', $capturedQrBodyNoBase);
        $this->assertSame('fallback-secret-999', $capturedQrBodyNoBase['webhook_secret'] ?? null);

        // Có cấu hình webhook_base_url nội bộ -> gửi đúng webhook_url theo base nội bộ
        Config::set('omniinbox.zca_bridge.webhook_base_url', 'http://127.0.0.1:8080/');
        $driver->startQrLogin($channel);
        $this->assertSame(
            'http://127.0.0.1:8080/api/v1/webhooks/omni-inbox/zalo_personal/zalo-vps-hardening',
            $capturedQrBodyWithBase['webhook_url'] ?? null,
        );

        // 3: Chuẩn hóa attachment tương đối & giữ nguyên attachment tuyệt đối
        $driver->send($channel, $conv, new OutboundMessageDto(
            recipientExternalId: 'g_vps_100',
            messageType: 'image',
            text: 'Gửi mẫu thiết kế',
            attachments: [
                ['type' => 'image', 'url' => '/storage/media/mockup-1.png', 'filename' => 'mockup-1.png'],
                ['type' => 'image', 'url' => 'https://cdn.example.com/already-abs.png'],
            ],
        ));

        $this->assertSame(
            'http://127.0.0.1:8080/storage/media/mockup-1.png',
            $capturedSendBody['attachments'][0]['url'] ?? null,
        );
        $this->assertSame(
            'https://cdn.example.com/already-abs.png',
            $capturedSendBody['attachments'][1]['url'] ?? null,
        );
    }

    /**
     * CHỨC NĂNG: Kiểm chứng tự động lưu avatar khách 1-1, avatar nhóm và fallback `fetchSenderProfile()` qua `/profile`.
     * INPUT: không. OUTPUT: void.
     */
    public function test_webhook_and_fetch_sender_profile_persist_contact_and_group_avatars(): void
    {
        Queue::fake();
        Config::set('omniinbox.zca_bridge.url', 'http://127.0.0.1:3099');
        Config::set('omniinbox.zca_bridge.secret', 'avatar-bridge-secret');
        Config::set('omniinbox.zca_bridge.webhook_hmac_secret', 'avatar-bridge-secret');

        $channel = InboxChannel::query()->create([
            'code'                => 'zalo-avatar-test',
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'auth_type'           => ChannelAuthType::QrSession->value,
            'external_channel_id' => '999000111',
            'name'                => 'Trợ lý Avatar',
            'status'              => ChannelStatus::Active->value,
        ]);

        // 1. Khách 1-1 gửi tin kèm sender_avatar -> lưu ngay avatar_url lên contact
        $userPayload = json_encode([
            'event_id'            => 'zca_av_usr_1',
            'event_type'          => 'message',
            'thread_id'           => 'u_av_101',
            'thread_type'         => 'user',
            'thread_name'         => 'Hoàng Kim',
            'thread_avatar'       => 'https://s120-ava-talk.zadn.vn/u_av_101.jpg',
            'sender_uid'          => 'u_av_101',
            'sender_name'         => 'Hoàng Kim',
            'sender_avatar'       => 'https://s120-ava-talk.zadn.vn/u_av_101.jpg',
            'is_self'             => false,
            'message_type'        => 'text',
            'content'             => 'Chào shop',
            'external_message_id' => 'm_av_1',
            'sent_at_ms'          => now()->getTimestampMs(),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $this->call('POST', '/api/v1/webhooks/omni-inbox/zalo_personal/zalo-avatar-test', [], [], [], [
            'CONTENT_TYPE'                => 'application/json',
            'HTTP_X_ZCA_BRIDGE_SIGNATURE' => 'sha256=' . hash_hmac('sha256', $userPayload, 'avatar-bridge-secret'),
        ], $userPayload)->assertOk()->assertJsonPath('persisted', 1);

        $this->assertDatabaseHas('inbox_contacts', [
            'inbox_channel_id' => $channel->id,
            'external_user_id' => 'u_av_101',
            'display_name'     => 'Hoàng Kim',
            'avatar_url'       => 'https://s120-ava-talk.zadn.vn/u_av_101.jpg',
        ]);

        // 2. Nhóm 3 bên gửi tin kèm thread_avatar -> lưu avatar nhóm lên contact
        $groupPayload = json_encode([
            'event_id'            => 'zca_av_grp_1',
            'event_type'          => 'message',
            'thread_id'           => 'g_av_202',
            'thread_type'         => 'group',
            'thread_name'         => 'Nhóm Thiết Kế',
            'thread_avatar'       => 'https://s120-ava-talk.zadn.vn/g_av_202.jpg',
            'sender_uid'          => 'u_av_101',
            'sender_name'         => 'Hoàng Kim',
            'sender_avatar'       => 'https://s120-ava-talk.zadn.vn/u_av_101.jpg',
            'is_self'             => false,
            'message_type'        => 'text',
            'content'             => 'Gửi file nhé',
            'external_message_id' => 'm_av_2',
            'sent_at_ms'          => now()->getTimestampMs(),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $this->call('POST', '/api/v1/webhooks/omni-inbox/zalo_personal/zalo-avatar-test', [], [], [], [
            'CONTENT_TYPE'                => 'application/json',
            'HTTP_X_ZCA_BRIDGE_SIGNATURE' => 'sha256=' . hash_hmac('sha256', $groupPayload, 'avatar-bridge-secret'),
        ], $groupPayload)->assertOk()->assertJsonPath('persisted', 1);

        $this->assertDatabaseHas('inbox_contacts', [
            'inbox_channel_id' => $channel->id,
            'external_user_id' => 'g_av_202',
            'display_name'     => 'Nhóm Thiết Kế',
            'avatar_url'       => 'https://s120-ava-talk.zadn.vn/g_av_202.jpg',
        ]);

        // 3. Nếu contact cũ thiếu avatar -> InboundMessageIngestService tự gọi fetchSenderProfile() qua /profile
        Http::fake([
            'http://127.0.0.1:3099/sessions/zalo-avatar-test/profile' => Http::response([
                'ok'      => true,
                'profile' => [
                    'id'         => 'u_av_303',
                    'name'       => 'Anh Minh',
                    'avatar_url' => 'https://s120-ava-talk.zadn.vn/u_av_303.jpg',
                ],
            ], 200),
        ]);

        $noAvatarPayload = json_encode([
            'event_id'            => 'zca_av_usr_3',
            'event_type'          => 'message',
            'thread_id'           => 'u_av_303',
            'thread_type'         => 'user',
            'sender_uid'          => 'u_av_303',
            'sender_name'         => 'Anh Minh',
            'is_self'             => false,
            'message_type'        => 'text',
            'content'             => 'Alo shop',
            'external_message_id' => 'm_av_3',
            'sent_at_ms'          => now()->getTimestampMs(),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $this->call('POST', '/api/v1/webhooks/omni-inbox/zalo_personal/zalo-avatar-test', [], [], [], [
            'CONTENT_TYPE'                => 'application/json',
            'HTTP_X_ZCA_BRIDGE_SIGNATURE' => 'sha256=' . hash_hmac('sha256', $noAvatarPayload, 'avatar-bridge-secret'),
        ], $noAvatarPayload)->assertOk()->assertJsonPath('persisted', 1);

        $this->assertDatabaseHas('inbox_contacts', [
            'inbox_channel_id' => $channel->id,
            'external_user_id' => 'u_av_303',
            'avatar_url'       => 'https://s120-ava-talk.zadn.vn/u_av_303.jpg',
        ]);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng khi Chủ shop (`owner_zalo_uids`) `@tag` nick bot hoặc gõ `@Trợ lý` trong Nhóm,
     * hệ thống tự gỡ tạm dừng AI (kể cả từ `human_takeover`), kích hoạt `ProcessInboundDebounceJob(..., analysisOnly: false)`
     * để trả lời ngay và chèn chỉ dẫn trả lời khách vào prompt.
     * INPUT: không. OUTPUT: void.
     */
    public function test_owner_mentioning_bot_in_group_unpauses_and_triggers_ai_reply_immediately(): void
    {
        Queue::fake();
        Config::set('omniinbox.zca_bridge.webhook_hmac_secret', 'owner-mention-secret');

        $channel = InboxChannel::query()->create([
            'code'                => 'zalo-owner-mention',
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'auth_type'           => ChannelAuthType::QrSession->value,
            'external_channel_id' => '617393004545834671',
            'name'                => 'In Ấn Malibu Print',
            'status'              => ChannelStatus::Active->value,
            'default_ai_mode'     => ConversationAiMode::AiAuto->value,
            'settings_json'       => [
                'owner_zalo_uids'     => ['7907651484552574851'],
                'group_enabled'       => true,
                'group_reply_mode'    => 'away_auto',
                'group_grace_seconds' => 35,
                'owner_pause_minutes' => 20,
                'mention_keywords'    => ['@Trợ lý', '@AI'],
            ],
        ]);

        // 1. Khách hỏi trong nhóm
        $custPayload = json_encode([
            'event_id'            => 'zca_own_call_1',
            'event_type'          => 'message',
            'thread_id'           => 'g_summon_100',
            'thread_type'         => 'group',
            'thread_name'         => 'Nhóm Khách VIP',
            'sender_uid'          => 'u_vip_1',
            'sender_name'         => 'Hoàng Kim',
            'is_self'             => false,
            'message_type'        => 'text',
            'content'             => 'Cho mình hỏi in 500 hộp giấy giá sao shop?',
            'external_message_id' => 'm_oc_1',
            'sent_at_ms'          => now()->subSeconds(30)->getTimestampMs(),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $this->call('POST', '/api/v1/webhooks/omni-inbox/zalo_personal/zalo-owner-mention', [], [], [], [
            'CONTENT_TYPE'                => 'application/json',
            'HTTP_X_ZCA_BRIDGE_SIGNATURE' => 'sha256=' . hash_hmac('sha256', $custPayload, 'owner-mention-secret'),
        ], $custPayload)->assertOk();

        // 2. Chủ shop nhắn bình thường không tag -> AI bị tạm dừng 20p & ép human_takeover giả lập sau đó
        $ownerPlain = json_encode([
            'event_id'            => 'zca_own_call_2',
            'event_type'          => 'message',
            'thread_id'           => 'g_summon_100',
            'thread_type'         => 'group',
            'thread_name'         => 'Nhóm Khách VIP',
            'sender_uid'          => '7907651484552574851',
            'sender_name'         => 'Huệ - Malibu',
            'is_self'             => false,
            'message_type'        => 'text',
            'content'             => 'Để chị xem lại file thiết kế đã nhé',
            'external_message_id' => 'm_oc_2',
            'sent_at_ms'          => now()->subSeconds(10)->getTimestampMs(),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $this->call('POST', '/api/v1/webhooks/omni-inbox/zalo_personal/zalo-owner-mention', [], [], [], [
            'CONTENT_TYPE'                => 'application/json',
            'HTTP_X_ZCA_BRIDGE_SIGNATURE' => 'sha256=' . hash_hmac('sha256', $ownerPlain, 'owner-mention-secret'),
        ], $ownerPlain)->assertOk();

        /** @var InboxConversation $conv */
        $conv = InboxConversation::query()->where('inbox_channel_id', $channel->id)->firstOrFail();
        $this->assertNotNull($conv->ai_paused_until);
        $conv->forceFill(['ai_mode' => ConversationAiMode::HumanTakeover->value])->save();

        // 3. Chủ shop @tag nick bot bằng Zalo mention UID -> tự gỡ tạm dừng, chuyển lại ai_auto và gọi AI ngay
        $ownerTag = json_encode([
            'event_id'            => 'zca_own_call_3',
            'event_type'          => 'message',
            'thread_id'           => 'g_summon_100',
            'thread_type'         => 'group',
            'thread_name'         => 'Nhóm Khách VIP',
            'sender_uid'          => '7907651484552574851',
            'sender_name'         => 'Huệ - Malibu',
            'is_self'             => false,
            'message_type'        => 'text',
            'content'             => '@In Ấn Malibu Print tư vấn mẫu hộp & báo giá cho khách giúp chị nhé',
            'mentions'            => [['uid' => '617393004545834671', 'pos' => 0, 'len' => 19, 'type' => 0]],
            'external_message_id' => 'm_oc_3',
            'sent_at_ms'          => now()->getTimestampMs(),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        Queue::fake();

        $this->call('POST', '/api/v1/webhooks/omni-inbox/zalo_personal/zalo-owner-mention', [], [], [], [
            'CONTENT_TYPE'                => 'application/json',
            'HTTP_X_ZCA_BRIDGE_SIGNATURE' => 'sha256=' . hash_hmac('sha256', $ownerTag, 'owner-mention-secret'),
        ], $ownerTag)->assertOk()->assertJsonPath('persisted', 1);

        $conv->refresh();
        $this->assertNull($conv->ai_paused_until);
        $this->assertSame(ConversationAiMode::AiAuto->value, $conv->ai_mode);

        Queue::assertPushed(ProcessInboundDebounceJob::class, function (ProcessInboundDebounceJob $job) use ($conv): bool {
            return $job->conversationId === $conv->id && $job->analysisOnly === false;
        });

        // Kiểm tra Prompt đưa vào AI nhận biết Chủ shop vừa @tag gọi vào tư vấn cho khách
        $orch = app(ConversationAiOrchestrator::class);
        $windowMethod = new \ReflectionMethod($orch, 'resolveOfflineWindow');
        $windowMethod->setAccessible(true);
        $bundle = $windowMethod->invoke($orch, $conv);

        $promptMethod = new \ReflectionMethod($orch, 'buildPrompt');
        $promptMethod->setAccessible(true);
        $prompt = $promptMethod->invoke($orch, $channel, $conv, null, null, true, $bundle, false);

        $this->assertStringContainsString('Chủ shop - Huệ - Malibu: @In Ấn Malibu Print tư vấn mẫu hộp & báo giá cho khách giúp chị nhé', $prompt);
        $this->assertStringContainsString('Chủ shop vừa @tag gọi trực tiếp bạn vào nhóm', $prompt);

        // 4. Chủ shop dùng từ khóa @Trợ lý khi không có mảng mentions cũng kích hoạt tương tự
        Queue::fake();
        $ownerKeyword = json_encode([
            'event_id'            => 'zca_own_call_4',
            'event_type'          => 'message',
            'thread_id'           => 'g_summon_100',
            'thread_type'         => 'group',
            'thread_name'         => 'Nhóm Khách VIP',
            'sender_uid'          => '7907651484552574851',
            'sender_name'         => 'Huệ - Malibu',
            'is_self'             => false,
            'message_type'        => 'text',
            'content'             => '@Trợ lý gửi bảng giá gấp nhé',
            'external_message_id' => 'm_oc_4',
            'sent_at_ms'          => now()->addSecond()->getTimestampMs(),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $this->call('POST', '/api/v1/webhooks/omni-inbox/zalo_personal/zalo-owner-mention', [], [], [], [
            'CONTENT_TYPE'                => 'application/json',
            'HTTP_X_ZCA_BRIDGE_SIGNATURE' => 'sha256=' . hash_hmac('sha256', $ownerKeyword, 'owner-mention-secret'),
        ], $ownerKeyword)->assertOk()->assertJsonPath('persisted', 1);

        Queue::assertPushed(ProcessInboundDebounceJob::class, function (ProcessInboundDebounceJob $job) use ($conv): bool {
            return $job->conversationId === $conv->id && $job->analysisOnly === false;
        });
    }

    /**
     * CHỨC NĂNG: Kiểm chứng endpoint `GET /conversations/{id}/members` trả đầy đủ thành viên nhóm từ `zca-bridge`
     * kèm phân loại vai trò Trợ lý AI / Chủ shop / Khách hàng và fallback khi Bridge ngắt kết nối.
     * INPUT: không. OUTPUT: void.
     */
    public function test_group_members_endpoint_returns_live_members_with_roles(): void
    {
        $admin = User::query()->create([
            'name'     => 'Admin Members',
            'email'    => 'admin.members@makerting.local',
            'password' => bcrypt('secret123'),
        ]);
        Sanctum::actingAs($admin);
        Config::set('omniinbox.zca_bridge.url', 'http://127.0.0.1:3099');
        Config::set('omniinbox.zca_bridge.secret', 'members-bridge-secret');

        $channel = InboxChannel::query()->create([
            'code'                => 'zalo-members-test',
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'auth_type'           => ChannelAuthType::QrSession->value,
            'external_channel_id' => '617393004545834671',
            'name'                => 'In Ấn Malibu Print',
            'status'              => ChannelStatus::Active->value,
            'settings_json'       => [
                'owner_zalo_uids' => ['7907651484552574851'],
            ],
        ]);

        $contact = $channel->contacts()->create([
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'g_members_100',
            'display_name'     => 'Tư Vấn Khách Mới',
        ]);

        $conv = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'thread_type'      => 'group',
            'last_message_at'  => now(),
        ]);

        Http::fake([
            'http://127.0.0.1:3099/sessions/zalo-members-test/group-members' => Http::response([
                'ok'    => true,
                'group' => [
                    'id'           => 'g_members_100',
                    'name'         => 'Tư Vấn Khách Mới',
                    'avatar_url'   => null,
                    'total_member' => 3,
                ],
                'members' => [
                    [
                        'uid'          => '6583750047793799776',
                        'display_name' => 'Thiết Kế In Hoàng Kim',
                        'avatar_url'   => 'https://cdn.test/hk.jpg',
                        'group_role'   => 'creator',
                        'is_self'      => false,
                    ],
                    [
                        'uid'          => '7907651484552574851',
                        'display_name' => 'Huệ - Malibu',
                        'avatar_url'   => 'https://cdn.test/hue.jpg',
                        'group_role'   => 'member',
                        'is_self'      => false,
                    ],
                    [
                        'uid'          => '617393004545834671',
                        'display_name' => 'In Ấn Malibu Print',
                        'avatar_url'   => null,
                        'group_role'   => 'member',
                        'is_self'      => true,
                    ],
                ],
            ], 200),
        ]);

        $res = $this->getJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/members")
            ->assertOk()
            ->assertJsonPath('data.total', 3)
            ->assertJsonPath('data.source', 'live');

        $members = $res->json('data.members');
        $this->assertSame('617393004545834671', $members[0]['uid']);
        $this->assertTrue($members[0]['is_assistant']);
        $this->assertSame('7907651484552574851', $members[1]['uid']);
        $this->assertTrue($members[1]['is_owner']);
        $this->assertSame('6583750047793799776', $members[2]['uid']);
        $this->assertSame('Khách hàng', $members[2]['role_label']);
    }

    /**
     * CHỨC NĂNG: Danh thiếp Zalo (`chat.recommended`) không bị nhận nhầm là tệp tin thiết kế/logo
     * trong DB lẫn trong transcript đưa cho AI.
     */
    public function test_chat_recommended_contact_card_is_not_treated_as_file_and_summarized_for_ai(): void
    {
        $channel = $this->createZaloPersonalChannel([
            'settings_json' => [
                'bridge_session_code' => 'zalo-card-test',
                'own_zalo_uid'        => '617393004545834671',
                'owner_zalo_uids'     => ['6583750047793799776'],
            ],
        ]);

        $parser = app(\Modules\OmniInbox\Drivers\ZaloPersonal\ZaloPersonalWebhookParser::class);
        $ingest = app(InboundMessageIngestService::class);

        $dtos = $parser->parseWebhook($channel, \Illuminate\Http\Request::create(
            '/webhook',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode([
                'event_type'          => 'message',
                'session_code'        => 'zalo-card-test',
                'thread_type'         => 'group',
                'thread_id'           => 'g_card_100',
                'thread_name'         => 'Tư Vấn Khách Mới',
                'sender_uid'          => '7907651484552574851',
                'sender_name'         => 'Huệ - Malibu',
                'external_message_id' => 'card_msg_1',
                'message_type'        => 'contact_card',
                'raw_msg_type'        => 'chat.recommended',
                'content'             => 'Huệ - Malibu',
                'attachments'         => [
                    [
                        'type'        => 'contact_card',
                        'title'       => 'Huệ - Malibu',
                        'phone'       => '0901234567',
                        'contact_uid' => '7907651484552574851',
                        'url'         => 'https://zaloapp.com',
                        'thumb'       => 'https://cdn.test/hue.jpg',
                    ],
                ],
            ], JSON_UNESCAPED_UNICODE),
        ));

        $this->assertCount(1, $dtos);
        $this->assertSame('text', $dtos[0]->messageType);

        Queue::fake();
        $msg = $ingest->ingest($channel, $dtos[0]);

        $this->assertSame('text', $msg->message_type);
        $this->assertSame('contact_card', $msg->attachments_json[0]['type']);
        $this->assertSame('0901234567', $msg->attachments_json[0]['phone']);

        $capturedInput = null;
        $runner = \Mockery::mock(AgentStudioRunner::class);
        $runner->shouldReceive('runSync')
            ->once()
            ->andReturnUsing(function (AgentRunInputDto $input) use (&$capturedInput): AgentRunResultDto {
                $capturedInput = $input;

                return new AgentRunResultDto(
                    executionId: 'exec-card-1',
                    agentId: 1,
                    agentCode: 'omni_inbox.sales_consultant',
                    conversationId: null,
                    text: 'Dạ em đã nhận thông tin liên hệ của chị Huệ ạ.',
                    structuredData: [
                        'reply_text'        => 'Dạ em đã nhận thông tin liên hệ của chị Huệ ạ.',
                        'confidence'        => 0.9,
                        'escalate_to_human' => false,
                    ],
                );
            });
        $this->app->instance(AgentStudioRunner::class, $runner);

        Http::fake([
            'http://127.0.0.1:3099/*' => Http::response(['ok' => true, 'external_message_id' => 'zalo_reply_1'], 200),
        ]);

        app(ConversationAiOrchestrator::class)->handleConversation($msg->conversation_id);

        $this->assertNotNull($capturedInput);
        $prompt = (string) $capturedInput->prompt;
        $this->assertStringContainsString('Danh thiếp liên hệ Zalo: Huệ - Malibu (SĐT: 0901234567)', $prompt);
        $this->assertStringContainsString('KHÔNG phải tệp thiết kế hay logo', $prompt);
        $this->assertStringContainsString('tuyệt đối KHÔNG lấy SĐT từ danh thiếp hay chữ ký của Chủ shop', $prompt);
        $this->assertStringNotContainsString('tệp tin', $prompt);
    }

    /**
     * CHỨC NĂNG: Khi AI gateway ném lỗi tạm thời (`provider_error`/`timeout`), `ProcessInboundDebounceJob`
     * tự `release(2)` để worker thử lại thay vì im lặng bỏ qua tin nhắn khách/@tag.
     */
    public function test_debounce_job_releases_for_retry_on_transient_ai_gateway_error(): void
    {
        $job = new ProcessInboundDebounceJob(123, 'tok-retry');

        $queueJob = \Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
        $queueJob->shouldReceive('attempts')->andReturn(1);
        $queueJob->shouldReceive('isDeleted')->andReturn(false);
        $queueJob->shouldReceive('isReleased')->andReturn(false);
        $queueJob->shouldReceive('release')->once()->with(2);
        $job->setJob($queueJob);

        $orchestrator = \Mockery::mock(ConversationAiOrchestrator::class);
        $orchestrator->shouldReceive('handleConversation')
            ->once()
            ->with(123, 'tok-retry', false, null, false)
            ->andThrow(new AiGatewayException('Timeout connecting to provider', 'provider_error'));

        $job->handle($orchestrator);
        $this->addToAssertionCount(1);
    }

    /**
     * CHỨC NĂNG: Danh thiếp Zalo (`contact_card` lẫn dữ liệu cũ `https://zaloapp.com`)
     * không bị đưa vào Tab Media của hội thoại.
     */
    public function test_contact_card_messages_are_excluded_from_conversation_media_tab(): void
    {
        $user = User::query()->create([
            'name'     => 'Zalo Media Filter Admin',
            'email'    => 'zalo-media-filter@example.test',
            'password' => bcrypt('secret123'),
        ]);
        Sanctum::actingAs($user, ['*']);

        $channel = $this->createZaloPersonalChannel([
            'settings_json' => [
                'bridge_session_code' => 'zalo-media-filter',
            ],
        ]);

        $contact = \Modules\OmniInbox\Models\InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'g_media_1',
            'display_name'     => 'Nhóm Test Media',
        ]);

        $conv = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'thread_type'      => 'group',
            'last_message_at'  => now(),
        ]);

        InboxMessage::query()->create([
            'conversation_id'     => $conv->id,
            'direction'           => MessageDirection::Inbound->value,
            'sender_type'         => MessageSenderType::Customer->value,
            'external_message_id' => 'card_legacy_55',
            'message_type'        => 'file',
            'content'             => 'Huệ - Malibu',
            'attachments_json'    => [[
                'type'  => 'file',
                'url'   => 'https://zaloapp.com',
                'title' => 'Huệ - Malibu',
            ]],
            'sent_at'             => now(),
        ]);

        InboxMessage::query()->create([
            'conversation_id'     => $conv->id,
            'direction'           => MessageDirection::Inbound->value,
            'sender_type'         => MessageSenderType::Customer->value,
            'external_message_id' => 'card_new_73',
            'message_type'        => 'text',
            'content'             => 'Huệ - Malibu',
            'attachments_json'    => [[
                'type'  => 'contact_card',
                'url'   => 'https://zaloapp.com',
                'title' => 'Huệ - Malibu',
                'phone' => '0931948343',
            ]],
            'sent_at'             => now(),
        ]);

        $this->getJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/media")
            ->assertOk()
            ->assertJsonPath('data.counts.all', 0)
            ->assertJsonCount(0, 'data.items');
    }

    /**
     * CHỨC NĂNG: Parser giữ nguyên thông tin sticker động (`webp_url`, `sprite_url`, `total_frames`, `duration`)
     * từ `zca-bridge` để giao diện chat render hiệu ứng chuyển động.
     */
    public function test_parser_preserves_animated_sticker_metadata_fields(): void
    {
        $channel = $this->createZaloPersonalChannel([
            'settings_json' => [
                'bridge_session_code' => 'zalo-sticker-parser',
                'own_zalo_uid'        => '617393004545834671',
            ],
        ]);

        $parser = app(\Modules\OmniInbox\Drivers\ZaloPersonal\ZaloPersonalWebhookParser::class);
        $dtos = $parser->parseWebhook($channel, \Illuminate\Http\Request::create(
            '/webhook',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode([
                'event_type'          => 'message',
                'session_code'        => 'zalo-sticker-parser',
                'thread_type'         => 'group',
                'thread_id'           => 'g_st_1',
                'sender_uid'          => '7907651484552574851',
                'sender_name'         => 'Huệ - Malibu',
                'external_message_id' => 'st_meta_1',
                'message_type'        => 'sticker',
                'raw_msg_type'        => 'chat.sticker',
                'content'             => '',
                'attachments'         => [[
                    'type'         => 'sticker',
                    'sticker_id'   => '46984',
                    'url'          => 'https://zalo-api.test/sticker/46984.webp',
                    'thumb'        => 'https://zalo-api.test/sticker/46984.png',
                    'webp_url'     => 'https://zalo-api.test/sticker/46984.webp',
                    'sprite_url'   => 'https://zalo-api.test/sticker/46984_sprite.png',
                    'total_frames' => 12,
                    'duration'     => 1200,
                    'title'        => 'Vỗ tay',
                ]],
            ], JSON_UNESCAPED_UNICODE),
        ));

        $this->assertCount(1, $dtos);
        $this->assertSame('sticker', $dtos[0]->messageType);
        $att = $dtos[0]->attachments[0];
        $this->assertSame('46984', $att['sticker_id']);
        $this->assertSame('https://zalo-api.test/sticker/46984.webp', $att['webp_url']);
        $this->assertSame('https://zalo-api.test/sticker/46984_sprite.png', $att['sprite_url']);
        $this->assertSame(12, $att['total_frames']);
        $this->assertSame(1200, $att['duration']);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng `EnsureZcaSessionsJob` tự khôi phục kênh khi Bridge mất phiên trong RAM,
     * bỏ qua kênh ngắt thủ công hoặc đang quét QR, và dừng retry sau 3 lần thất bại liên tiếp.
     */
    public function test_ensure_zca_sessions_job_auto_restores_and_respects_manual_disconnect_and_retry_cap(): void
    {
        $tokens = app(ChannelTokenService::class);
        $driver = app(InboxDriverManager::class)->driver(InboxPlatform::ZaloPersonal->value);

        $activeMissing = InboxChannel::query()->create([
            'code'                => 'zca-auto-1',
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'auth_type'           => ChannelAuthType::QrSession->value,
            'external_channel_id' => '111000111',
            'name'                => 'Kênh Tự Nối Lại',
            'status'              => ChannelStatus::Active->value,
        ]);
        $tokens->writeCredentials($activeMissing, [
            'cookie'     => [['key' => 'zpw_sek', 'value' => 'alive']],
            'imei'       => 'imei-1',
            'user_agent' => 'Chrome/131',
            'own_uid'    => '111000111',
        ]);

        $manualOff = InboxChannel::query()->create([
            'code'                => 'zca-manual-off',
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'auth_type'           => ChannelAuthType::QrSession->value,
            'external_channel_id' => '222000222',
            'name'                => 'Kênh Ngắt Thủ Công',
            'status'              => ChannelStatus::Disconnected->value,
        ]);
        $tokens->writeCredentials($manualOff, [
            'cookie'     => [['key' => 'zpw_sek', 'value' => 'alive']],
            'imei'       => 'imei-2',
            'user_agent' => 'Chrome/131',
            'own_uid'    => '222000222',
        ]);

        $qrScanning = InboxChannel::query()->create([
            'code'                => 'zca-qr-scanning',
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'auth_type'           => ChannelAuthType::QrSession->value,
            'external_channel_id' => '333000333',
            'name'                => 'Kênh Đang Quét QR',
            'status'              => ChannelStatus::Disconnected->value,
        ]);
        $tokens->writeCredentials($qrScanning, [
            'cookie'     => [['key' => 'zpw_sek', 'value' => 'alive']],
            'imei'       => 'imei-3',
            'user_agent' => 'Chrome/131',
            'own_uid'    => '333000333',
        ]);

        $deadCookie = InboxChannel::query()->create([
            'code'                => 'zca-dead-cookie',
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'auth_type'           => ChannelAuthType::QrSession->value,
            'external_channel_id' => '444000444',
            'name'                => 'Kênh Cookie Hết Hạn',
            'status'              => ChannelStatus::Disconnected->value,
        ]);
        $tokens->writeCredentials($deadCookie, [
            'cookie'     => [['key' => 'zpw_sek', 'value' => 'expired']],
            'imei'       => 'imei-4',
            'user_agent' => 'Chrome/131',
            'own_uid'    => '444000444',
        ]);

        Http::fake([
            'http://127.0.0.1:3099/sessions/zca-manual-off/disconnect' => Http::response([
                'ok'           => true,
                'channel_code' => 'zca-manual-off',
                'state'        => 'disconnected',
            ], 200),
            'http://127.0.0.1:3099/health' => Http::response([
                'ok'       => true,
                'sessions' => [
                    ['channel_code' => 'zca-qr-scanning', 'state' => 'qr_pending'],
                ],
            ], 200),
            'http://127.0.0.1:3099/sessions/zca-auto-1/restore' => Http::response([
                'ok'           => true,
                'channel_code' => 'zca-auto-1',
                'state'        => 'connected',
                'own_uid'      => '111000111',
            ], 200),
            'http://127.0.0.1:3099/sessions/zca-dead-cookie/restore' => Http::response([
                'ok'      => false,
                'error'   => 'restore_failed',
                'message' => 'Khôi phục phiên Zalo thất bại: Đăng nhập thất bại',
            ], 502),
        ]);

        // Đánh dấu kênh ngắt thủ công qua driver
        $driver->disconnectSession($manualOff);
        $this->assertTrue((bool) data_get($manualOff->fresh()->settings_json, 'zca_manual_disconnect'));

        // Lần chạy 1: khôi phục zca-auto-1, tăng attempt=1 cho zca-dead-cookie, bỏ qua manual-off & qr-scanning
        app(\Modules\OmniInbox\Jobs\EnsureZcaSessionsJob::class)->handle(
            app(InboxDriverManager::class),
            $tokens,
            app(\Modules\OmniInbox\Drivers\ZaloPersonal\ZaloPersonalBridgeClient::class),
        );

        Http::assertNotSent(static fn (HttpClientRequest $req): bool => str_contains($req->url(), 'zca-manual-off/restore'));
        Http::assertNotSent(static fn (HttpClientRequest $req): bool => str_contains($req->url(), 'zca-qr-scanning/restore'));
        Http::assertSent(static fn (HttpClientRequest $req): bool => str_ends_with($req->url(), '/sessions/zca-auto-1/restore'));

        $this->assertSame(ChannelStatus::Active->value, $activeMissing->fresh()->status);
        $deadFresh = $deadCookie->fresh();
        $this->assertSame(1, (int) data_get($deadFresh->settings_json, 'zca_auto_restore_attempts'));
        $this->assertFalse((bool) data_get($deadFresh->settings_json, 'zca_auto_restore_stopped'));

        // Đưa zca-auto-1 lên connected trên /health và tua thời gian qua cooldown để thử lần 2 & lần 3 cho zca-dead-cookie
        Carbon::setTestNow(now()->addMinutes(3));
        app(\Modules\OmniInbox\Jobs\EnsureZcaSessionsJob::class)->handle(
            app(InboxDriverManager::class),
            $tokens,
            app(\Modules\OmniInbox\Drivers\ZaloPersonal\ZaloPersonalBridgeClient::class),
        );
        $this->assertSame(2, (int) data_get($deadCookie->fresh()->settings_json, 'zca_auto_restore_attempts'));

        Carbon::setTestNow(now()->addMinutes(6));
        app(\Modules\OmniInbox\Jobs\EnsureZcaSessionsJob::class)->handle(
            app(InboxDriverManager::class),
            $tokens,
            app(\Modules\OmniInbox\Drivers\ZaloPersonal\ZaloPersonalBridgeClient::class),
        );
        $deadFinal = $deadCookie->fresh();
        $this->assertSame(3, (int) data_get($deadFinal->settings_json, 'zca_auto_restore_attempts'));
        $this->assertTrue((bool) data_get($deadFinal->settings_json, 'zca_auto_restore_stopped'));

        Carbon::setTestNow();
    }

    /**
     * CHỨC NĂNG: Khi khách `@tag` AI trong Nhóm Zalo, AI tự `@tag` lại đúng `sender_uid` và truyền `mentions` sang `zca-bridge`,
     * đồng thời tôn trọng chế độ `when_mentioned` / `off`.
     */
    public function test_ai_group_reply_mentions_customer_back_when_customer_tagged_bot(): void
    {
        $channel = InboxChannel::query()->create([
            'code'                => 'zalo-tag-back',
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'auth_type'           => ChannelAuthType::QrSession->value,
            'external_channel_id' => '617393004545834671',
            'name'                => 'In Ấn Malibu Print',
            'default_ai_mode'     => ConversationAiMode::AiAuto->value,
            'status'              => ChannelStatus::Active->value,
            'settings_json'       => [
                'group_enabled'           => true,
                'group_reply_mode'        => 'away_auto',
                'group_tag_customer_mode' => 'when_mentioned',
                'owner_zalo_uids'         => ['owner_uid_1'],
            ],
        ]);

        $contact = $channel->contacts()->create([
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'g_salon_tag',
            'display_name'     => 'Thanh Khiêm Hair Salon',
        ]);

        $conv = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'thread_type'      => 'group',
            'ai_mode'          => ConversationAiMode::AiAuto->value,
            'debounce_token'   => 'tok-tag-1',
        ]);

        InboxMessage::query()->create([
            'conversation_id'       => $conv->id,
            'direction'             => MessageDirection::Inbound->value,
            'sender_type'           => MessageSenderType::Customer->value,
            'message_type'          => 'text',
            'content'               => '@In Ấn Malibu Print 500 cái nha',
            'sent_at'               => now(),
            'platform_payload_json' => [
                'sender_uid'  => '4295675035975401891',
                'sender_name' => 'Thanh Khiêm Hair Salon',
                'sender_role' => 'customer',
                'mentions'    => [['uid' => '617393004545834671', 'pos' => 0, 'len' => 19, 'type' => 0]],
            ],
        ]);

        $runnerMock = \Mockery::mock(AgentStudioRunner::class);
        $runnerMock->shouldReceive('runSync')->once()->andReturn(new AgentRunResultDto(
            executionId: 'exec-tag-1',
            agentId: 1,
            agentCode: SalesConsultantPreset::CODE,
            conversationId: null,
            text: (string) json_encode([
                'reply_text'    => 'Dạ 500 cái bên em nhận làm ạ, mình in card hay tem ạ?',
                'summary'       => 'Khách hỏi 500 cái.',
                'stage_updates' => [
                    'collect_customer_info' => false,
                    'consult_and_close'     => false,
                    'after_sales_care'      => false,
                ],
                'next_actions'  => [[
                    'title'     => 'Hỏi loại sản phẩm',
                    'stage_key' => 'consult_and_close',
                    'category'  => 'sales',
                    'priority'  => 'normal',
                ]],
            ], JSON_UNESCAPED_UNICODE),
            aiRunId: 'run-tag-1',
        ));
        $this->app->instance(AgentStudioRunner::class, $runnerMock);

        Http::fake([
            'http://127.0.0.1:3099/sessions/zalo-tag-back/typing' => Http::response(['ok' => true], 200),
            'http://127.0.0.1:3099/sessions/zalo-tag-back/send'   => Http::sequence()
                ->push([
                    'ok'                  => true,
                    'external_message_id' => '998877',
                    'sent_at_ms'          => 1733900000000,
                ], 200)
                ->push([
                    'ok'                  => true,
                    'external_message_id' => '998878',
                    'sent_at_ms'          => 1733900001000,
                ], 200),
        ]);

        $res = app(ConversationAiOrchestrator::class)->handleConversation(
            conversationId: $conv->id,
            expectedDebounceToken: 'tok-tag-1',
        );

        $this->assertSame('auto_sent', $res['status']);
        $outbound = InboxMessage::query()->findOrFail($res['message_id']);
        $this->assertSame(
            '@Thanh Khiêm Hair Salon Dạ 500 cái bên em nhận làm ạ, mình in card hay tem ạ?',
            $outbound->content
        );

        Http::assertSent(static function (HttpClientRequest $req): bool {
            if (! str_ends_with($req->url(), '/sessions/zalo-tag-back/send')) {
                return false;
            }
            $mentions = $req['mentions'] ?? [];

            return ($req['thread_type'] ?? null) === 'group'
                && is_array($mentions)
                && count($mentions) === 1
                && ($mentions[0]['uid'] ?? null) === '4295675035975401891'
                && ($mentions[0]['pos'] ?? null) === 0
                && ($mentions[0]['mention_text'] ?? null) === '@Thanh Khiêm Hair Salon';
        });

        // Kiểm tra chế độ 'off': dù khách có @tag bot thì AI cũng không gắn lại @tag
        $channel->forceFill([
            'settings_json' => array_merge($channel->settings_json ?? [], [
                'group_tag_customer_mode' => 'off',
            ]),
        ])->save();

        InboxMessage::query()->create([
            'conversation_id'       => $conv->id,
            'direction'             => MessageDirection::Inbound->value,
            'sender_type'           => MessageSenderType::Customer->value,
            'message_type'          => 'text',
            'content'               => '@In Ấn Malibu Print in card visit nha',
            'sent_at'               => now(),
            'platform_payload_json' => [
                'sender_uid'  => '4295675035975401891',
                'sender_name' => 'Thanh Khiêm Hair Salon',
                'sender_role' => 'customer',
                'mentions'    => [['uid' => '617393004545834671', 'pos' => 0, 'len' => 19, 'type' => 0]],
            ],
        ]);

        $conv->forceFill(['debounce_token' => 'tok-tag-off'])->save();
        $runnerOff = \Mockery::mock(AgentStudioRunner::class);
        $runnerOff->shouldReceive('runSync')->once()->andReturn(new AgentRunResultDto(
            executionId: 'exec-tag-2',
            agentId: 1,
            agentCode: SalesConsultantPreset::CODE,
            conversationId: null,
            text: (string) json_encode([
                'reply_text'    => 'Dạ card visit bên em có nhiều mẫu giấy ạ.',
                'summary'       => 'Khách hỏi in card.',
                'stage_updates' => [
                    'collect_customer_info' => false,
                    'consult_and_close'     => false,
                    'after_sales_care'      => false,
                ],
                'next_actions'  => [[
                    'title'     => 'Gửi báo giá card',
                    'stage_key' => 'consult_and_close',
                    'category'  => 'sales',
                    'priority'  => 'normal',
                ]],
            ], JSON_UNESCAPED_UNICODE),
            aiRunId: 'run-tag-2',
        ));
        $this->app->instance(AgentStudioRunner::class, $runnerOff);

        $resOff = app(ConversationAiOrchestrator::class)->handleConversation(
            conversationId: $conv->id,
            expectedDebounceToken: 'tok-tag-off',
        );
        $outboundOff = InboxMessage::query()->findOrFail($resOff['message_id']);
        $this->assertSame('Dạ card visit bên em có nhiều mẫu giấy ạ.', $outboundOff->content);
    }

    /**
     * CHỨC NĂNG: 1 lần gọi AI trả về nhiều đoạn `\n\n` tự tách thành tối đa 3 tin nhắn tuần tự,
     * chỉ gắn `@mention` ở tin đầu tiên, và giữ nguyên 1 tin khi `ai_split_bubbles = false`.
     */
    public function test_ai_group_reply_splits_into_sequential_bubbles_with_mention_only_on_first_bubble(): void
    {
        $channel = InboxChannel::query()->create([
            'code'                => 'zalo-split-1',
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'auth_type'           => ChannelAuthType::QrSession->value,
            'external_channel_id' => '617393004545834671',
            'name'                => 'In Ấn Malibu Print',
            'default_ai_mode'     => ConversationAiMode::AiAuto->value,
            'status'              => ChannelStatus::Active->value,
            'settings_json'       => [
                'group_enabled'           => true,
                'group_reply_mode'        => 'away_auto',
                'group_tag_customer_mode' => 'when_mentioned',
                'ai_split_bubbles'        => true,
                'owner_zalo_uids'         => ['owner_uid_1'],
            ],
        ]);

        $contact = $channel->contacts()->create([
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'g_split_1',
            'display_name'     => 'Thanh Khiêm Hair Salon',
        ]);

        $conv = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'thread_type'      => 'group',
            'ai_mode'          => ConversationAiMode::AiAuto->value,
            'debounce_token'   => 'tok-split-1',
        ]);

        InboxMessage::query()->create([
            'conversation_id'       => $conv->id,
            'direction'             => MessageDirection::Inbound->value,
            'sender_type'           => MessageSenderType::Customer->value,
            'message_type'          => 'text',
            'content'               => '@In Ấn Malibu Print 500 cái nha',
            'sent_at'               => now(),
            'platform_payload_json' => [
                'sender_uid'  => '4295675035975401891',
                'sender_name' => 'Thanh Khiêm Hair Salon',
                'sender_role' => 'customer',
                'mentions'    => [['uid' => '617393004545834671', 'pos' => 0, 'len' => 19, 'type' => 0]],
            ],
        ]);

        $runnerMock = \Mockery::mock(AgentStudioRunner::class);
        $runnerMock->shouldReceive('runSync')->once()->andReturn(new AgentRunResultDto(
            executionId: 'exec-split-1',
            agentId: 1,
            agentCode: SalesConsultantPreset::CODE,
            conversationId: null,
            text: (string) json_encode([
                'reply_text'    => "Dạ 500 cái bên em nhận làm được nha anh/chị.\n\nAnh/chị đang muốn in card visit hay thẻ tích điểm cho salon ạ?\n\nCó sẵn logo thì gửi qua đây để em lên mẫu trước nha.",
                'summary'       => 'Khách hỏi in 500 cái.',
                'stage_updates' => [
                    'collect_customer_info' => false,
                    'consult_and_close'     => false,
                    'after_sales_care'      => false,
                ],
                'next_actions'  => [[
                    'title'     => 'Xác nhận loại sản phẩm',
                    'stage_key' => 'consult_and_close',
                    'category'  => 'sales',
                    'priority'  => 'normal',
                ]],
            ], JSON_UNESCAPED_UNICODE),
            aiRunId: 'run-split-1',
        ));
        $this->app->instance(AgentStudioRunner::class, $runnerMock);

        $sentPayloads = [];
        Http::fake([
            'http://127.0.0.1:3099/sessions/zalo-split-1/typing' => Http::response(['ok' => true], 200),
            'http://127.0.0.1:3099/sessions/zalo-split-1/send'   => function (HttpClientRequest $req) use (&$sentPayloads) {
                $sentPayloads[] = $req->data();

                return Http::response([
                    'ok'                  => true,
                    'external_message_id' => 'split_msg_' . count($sentPayloads),
                    'sent_at_ms'          => 1733901000000 + count($sentPayloads),
                ], 200);
            },
        ]);

        $res = app(ConversationAiOrchestrator::class)->handleConversation(
            conversationId: $conv->id,
            expectedDebounceToken: 'tok-split-1',
        );

        $this->assertSame('auto_sent', $res['status']);
        $this->assertCount(3, $res['message_ids']);
        $this->assertCount(3, $sentPayloads);

        // Tin 1 có @tag + mentions
        $this->assertSame('@Thanh Khiêm Hair Salon Dạ 500 cái bên em nhận làm được nha anh/chị.', $sentPayloads[0]['content']);
        $this->assertCount(1, $sentPayloads[0]['mentions'] ?? []);
        $this->assertSame('4295675035975401891', $sentPayloads[0]['mentions'][0]['uid']);

        // Tin 2 & Tin 3 KHÔNG lặp @tag
        $this->assertSame('Anh/chị đang muốn in card visit hay thẻ tích điểm cho salon ạ?', $sentPayloads[1]['content']);
        $this->assertArrayNotHasKey('mentions', $sentPayloads[1]);
        $this->assertSame('Có sẵn logo thì gửi qua đây để em lên mẫu trước nha.', $sentPayloads[2]['content']);
        $this->assertArrayNotHasKey('mentions', $sentPayloads[2]);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng `ConversationAiOrchestrator` đọc DNA field `bubble_split_strategy` từ `WritingProfile`
     * và áp dụng ngưỡng tách thông minh (câu ngắn giữ 1 tin, `single_message` không tách, `quick_chat_bubbles` tách nhạy hơn).
     */
    public function test_bubble_split_respects_writing_profile_dna_strategy_and_length_thresholds(): void
    {
        $blueprint = app(DnaBlueprintService::class);
        $salesType = WritingContentType::SalesConsultation->value;

        $makeProfile = static function (string $name, string $strategy) use ($blueprint, $salesType): WritingProfile {
            $dna = $blueprint->emptyDna($salesType);
            $dna['syntax_cadence']['bubble_split_strategy'] = [
                'value'        => $strategy,
                'state'        => DnaBlueprintService::STATE_OBSERVED,
                'scope'        => DnaBlueprintService::SCOPE_SINGLE,
                'evidence_ids' => [],
            ];

            return WritingProfile::query()->create([
                'name'               => $name,
                'slug'               => \Illuminate\Support\Str::slug($name) . '-' . \Illuminate\Support\Str::random(4),
                'content_type'       => $salesType,
                'language'           => 'vi',
                'status'             => WritingProfileStatus::Active->value,
                'dna_schema_version' => 1,
                'dna_json'           => $dna,
            ]);
        };

        $naturalProfile = $makeProfile('Natural Chat', 'natural_by_intent');
        $singleProfile = $makeProfile('Single Message Chat', 'single_message');
        $quickProfile = $makeProfile('Quick Chat', 'quick_chat_bubbles');

        $channel = InboxChannel::query()->create([
            'code'                       => 'zalo-dna-split',
            'platform'                   => InboxPlatform::ZaloPersonal->value,
            'auth_type'                  => ChannelAuthType::QrSession->value,
            'external_channel_id'        => '617393004545834671',
            'name'                       => 'Zalo DNA Split',
            'default_ai_mode'            => ConversationAiMode::AiAuto->value,
            'default_writing_profile_id' => $naturalProfile->id,
            'status'                     => ChannelStatus::Active->value,
            'settings_json'              => ['ai_split_bubbles' => true],
        ]);
        $contact = $channel->contacts()->create([
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'u_dna_split_1',
            'display_name'     => 'Khách Test DNA',
        ]);
        $conv = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'thread_type'      => 'user',
            'ai_mode'          => ConversationAiMode::AiAuto->value,
        ]);

        $msgSeq = 0;
        Http::fake([
            'http://127.0.0.1:3099/sessions/zalo-dna-split/typing' => Http::response(['ok' => true], 200),
            'http://127.0.0.1:3099/sessions/zalo-dna-split/send'   => function () use (&$msgSeq) {
                $msgSeq++;

                return Http::response([
                    'ok'                  => true,
                    'external_message_id' => 'dna_msg_' . $msgSeq,
                    'sent_at_ms'          => 1733902000000 + $msgSeq,
                ], 200);
            },
        ]);

        $shortTwoPara = "Dạ bên em có nhận in ạ.\n\nAnh/chị cần in kích thước và số lượng bao nhiêu ạ?";
        $longTwoPara = "Dạ 500 hộp giấy bên em nhận in trực tiếp tại xưởng, có cán mờ và ép kim theo yêu cầu của anh/chị ạ.\n\nAnh/chị cho em xin kích thước hộp và thời gian cần nhận để em báo giá chi tiết nhé?";

        $mockRun = function (string $replyText): void {
            $runner = \Mockery::mock(AgentStudioRunner::class);
            $runner->shouldReceive('runSync')->once()->andReturn(new AgentRunResultDto(
                executionId: 'exec-dna-' . \Illuminate\Support\Str::random(4),
                agentId: 1,
                agentCode: SalesConsultantPreset::CODE,
                conversationId: null,
                text: (string) json_encode([
                    'reply_text'    => $replyText,
                    'summary'       => 'Test DNA split.',
                    'stage_updates' => [
                        'collect_customer_info' => false,
                        'consult_and_close'     => false,
                        'after_sales_care'      => false,
                    ],
                    'next_actions'  => [],
                ], JSON_UNESCAPED_UNICODE),
                aiRunId: 'run-dna-' . \Illuminate\Support\Str::random(4),
            ));
            $this->app->instance(AgentStudioRunner::class, $runner);
        };

        // 1. natural_by_intent + câu ngắn (< 120 ký tự) -> giữ gọn 1 tin, không tách vụn
        $mockRun($shortTwoPara);
        $resNaturalShort = app(ConversationAiOrchestrator::class)->handleConversation($conv->id);
        $this->assertCount(1, $resNaturalShort['message_ids']);

        // 2. quick_chat_bubbles + cùng câu ~75 ký tự -> tách thành 2 tin ngắn
        $channel->forceFill(['default_writing_profile_id' => $quickProfile->id])->save();
        $mockRun($shortTwoPara);
        $resQuick = app(ConversationAiOrchestrator::class)->handleConversation($conv->id);
        $this->assertCount(2, $resQuick['message_ids']);

        // 3. single_message + câu dài 2 đoạn -> luôn giữ 1 tin duy nhất
        $channel->forceFill(['default_writing_profile_id' => $singleProfile->id])->save();
        $mockRun($longTwoPara);
        $resSingle = app(ConversationAiOrchestrator::class)->handleConversation($conv->id);
        $this->assertCount(1, $resSingle['message_ids']);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng `typing_on` liên tục:
     * - Zalo Cá nhân bật `keepalive: true` trên `/typing` trước khi gọi AI và gọi `typing_off` nếu AI rơi về nháp/rỗng.
     * - Facebook Messenger dispatch `TypingHeartbeatJob` khi queue bất đồng bộ và job chỉ gửi `typing_on` khi token Cache còn hợp lệ.
     */
    public function test_continuous_typing_keepalive_for_zalo_and_heartbeat_for_facebook(): void
    {
        // A. Zalo Personal: gửi keepalive=true trước runSync, và gửi action=typing_off khi kết quả rỗng (không auto-send)
        $zaloChannel = InboxChannel::query()->create([
            'code'                => 'zalo-typing-keepalive',
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'auth_type'           => ChannelAuthType::QrSession->value,
            'external_channel_id' => '617393004545834671',
            'name'                => 'Zalo Keepalive',
            'default_ai_mode'     => ConversationAiMode::AiAuto->value,
            'status'              => ChannelStatus::Active->value,
        ]);
        $zaloContact = $zaloChannel->contacts()->create([
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'u_typing_zalo_1',
            'display_name'     => 'Khách Zalo Typing',
        ]);
        $zaloConv = InboxConversation::query()->create([
            'inbox_channel_id' => $zaloChannel->id,
            'inbox_contact_id' => $zaloContact->id,
            'thread_type'      => 'user',
            'ai_mode'          => ConversationAiMode::AiAuto->value,
        ]);

        $typingCalls = [];
        Http::fake([
            'http://127.0.0.1:3099/sessions/zalo-typing-keepalive/typing' => function (HttpClientRequest $req) use (&$typingCalls) {
                $typingCalls[] = $req->data();

                return Http::response(['ok' => true], 200);
            },
        ]);

        $runnerEmpty = \Mockery::mock(AgentStudioRunner::class);
        $runnerEmpty->shouldReceive('runSync')->once()->andReturn(new AgentRunResultDto(
            executionId: 'exec-typing-empty',
            agentId: 1,
            agentCode: SalesConsultantPreset::CODE,
            conversationId: null,
            text: (string) json_encode([
                'reply_text'    => '',
                'summary'       => 'Không cần phản hồi.',
                'stage_updates' => [
                    'collect_customer_info' => false,
                    'consult_and_close'     => false,
                    'after_sales_care'      => false,
                ],
                'next_actions'  => [],
            ], JSON_UNESCAPED_UNICODE),
            aiRunId: 'run-typing-empty',
        ));
        $this->app->instance(AgentStudioRunner::class, $runnerEmpty);

        $resZalo = app(ConversationAiOrchestrator::class)->handleConversation($zaloConv->id);
        $this->assertSame('skipped', $resZalo['status']);
        $this->assertSame('ai_decided_no_reply', $resZalo['reason'] ?? null);
        $this->assertCount(2, $typingCalls);
        $this->assertTrue((bool) ($typingCalls[0]['keepalive'] ?? false));
        $this->assertSame('typing_on', $typingCalls[0]['action'] ?? null);
        $this->assertSame('typing_off', $typingCalls[1]['action'] ?? null);

        // B. Facebook Messenger: Queue::fake -> dispatch TypingHeartbeatJob; trực tiếp gọi handle() kiểm chứng token Cache
        Queue::fake();
        $fbChannel = InboxChannel::query()->create([
            'code'                => 'fb-typing-hb',
            'platform'            => InboxPlatform::FacebookMessenger->value,
            'external_channel_id' => 'PAGE_HB',
            'name'                => 'FB Heartbeat',
            'default_ai_mode'     => ConversationAiMode::AiAuto->value,
            'status'              => ChannelStatus::Active->value,
        ]);
        app(ChannelTokenService::class)->writeCredentials($fbChannel, [
            'page_access_token' => 'FB_TOK_HB',
        ]);
        $fbContact = $fbChannel->contacts()->create([
            'platform'         => InboxPlatform::FacebookMessenger->value,
            'external_user_id' => 'PSID_HB_1',
            'display_name'     => 'Khách FB Heartbeat',
        ]);
        $fbConv = InboxConversation::query()->create([
            'inbox_channel_id'         => $fbChannel->id,
            'inbox_contact_id'         => $fbContact->id,
            'ai_mode'                  => ConversationAiMode::AiAuto->value,
            'last_customer_message_at' => now()->subMinutes(2),
        ]);

        $fbRequests = [];
        Http::fake([
            'https://graph.facebook.com/v21.0/me/messages*' => function (HttpClientRequest $req) use (&$fbRequests) {
                $fbRequests[] = $req->data();

                return Http::response(['recipient_id' => 'PSID_HB_1', 'message_id' => 'fb_hb_1'], 200);
            },
        ]);

        $runnerFb = \Mockery::mock(AgentStudioRunner::class);
        $runnerFb->shouldReceive('runSync')->once()->andReturn(new AgentRunResultDto(
            executionId: 'exec-fb-hb',
            agentId: 1,
            agentCode: SalesConsultantPreset::CODE,
            conversationId: null,
            text: 'Dạ em chào anh ạ!',
            aiRunId: 'run-fb-hb',
        ));
        $this->app->instance(AgentStudioRunner::class, $runnerFb);

        app(ConversationAiOrchestrator::class)->handleConversation($fbConv->id);

        Queue::assertPushed(TypingHeartbeatJob::class, static function (TypingHeartbeatJob $job) use ($fbConv): bool {
            return $job->conversationId === $fbConv->id && $job->beatIndex === 1;
        });

        // Sau khi handleConversation xong, token Cache phải đã bị xóa nên TypingHeartbeatJob chạy trễ sẽ tự dừng (không gửi thêm typing_on).
        $this->assertNull(Cache::get(TypingHeartbeatJob::cacheKey($fbConv->id)));

        $fbRequests = [];
        Cache::put(TypingHeartbeatJob::cacheKey($fbConv->id), 'tok-live', 60);
        (new TypingHeartbeatJob($fbConv->id, 'tok-live', intervalSeconds: 10, maxBeats: 2, beatIndex: 1))
            ->handle(app(InboxDriverManager::class));

        $this->assertCount(1, $fbRequests);
        $this->assertSame('typing_on', $fbRequests[0]['sender_action'] ?? null);
        Queue::assertPushed(TypingHeartbeatJob::class, static fn (TypingHeartbeatJob $j): bool => $j->beatIndex === 2);

        // Xóa token Cache -> nhịp 2 không được gửi thêm typing_on nữa
        Cache::forget(TypingHeartbeatJob::cacheKey($fbConv->id));
        (new TypingHeartbeatJob($fbConv->id, 'tok-live', intervalSeconds: 10, maxBeats: 2, beatIndex: 2))
            ->handle(app(InboxDriverManager::class));
        $this->assertCount(1, $fbRequests);
    }
}
