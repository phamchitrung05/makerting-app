<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\OmniInbox\Enums\ChannelAuthType;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Jobs\RefreshChannelTokensJob;
use Modules\OmniInbox\Jobs\SendOutboundMessageJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\ChannelTokenService;
use Modules\Settings\Settings\GeneralSettings;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test tích hợp Zalo OA hoàn chỉnh cho Phase 2
 * module OmniInbox (`ZaloOaDriver`, OAuth v4 PKCE, Webhook & Scheduler).
 * =====================================================================
 *
 * Kiểm chứng:
 * - Đăng ký `ZaloOaDriver` và trạng thái `is_ready = true` từ `/options`.
 * - Luồng OAuth v4 PKCE: `POST /channels/{channel}/oauth/redirect` tạo
 *   URL `https://oauth.zaloapp.com/v4/oa/permission` kèm `code_challenge`,
 *   và `GET /channels/oauth/zalo_oa/callback` đổi `code` -> token + đồng bộ OA profile.
 * - Xác thực chữ ký `X-ZEvent-Signature` (`sha256(app_id + rawBody + timestamp + oa_secret_key)`),
 *   lưu sự kiện `user_send_text` & `user_send_image`, làm giàu profile `/v3.0/oa/user/detail`,
 *   chống trùng `msg_id` và bỏ qua echo `oa_send_text`.
 * - Gửi tin CS `/v3.0/oa/message/cs`: tự xoay vòng Access Token sắp hết hạn dưới
 *   `Cache::lock()`, cho phép trả lời trong cửa sổ 48h và chặn ngoài 48h.
 * - `RefreshChannelTokensJob` và `POST /channels/{channel}/refresh-token` xoay vòng
 *   Refresh Token single-use và đánh dấu `token_expired` khi bị từ chối.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - adminUser(): tạo tài khoản quản trị phục vụ Sanctum test.
 * - createZaloChannel(): helper tạo kênh Zalo OA + cấu hình `app_id` & `oa_secret_key`.
 * - signZaloPayload(): tạo header `X-ZEvent-Signature` theo đúng thuật toán Zalo.
 * - test_registers_zalo_oa_driver_and_marks_zalo_ready_in_options()
 * - test_zalo_oa_oauth_pkce_redirect_and_callback_stores_encrypted_tokens_and_oa_profile()
 * - test_zalo_webhook_verifies_zevent_signature_ingests_messages_and_ignores_oa_echo()
 * - test_zalo_outbound_send_auto_refreshes_expiring_token_and_enforces_48h_window()
 * - test_refresh_channel_tokens_job_and_manual_refresh_endpoint_handle_rotation_and_expiry()
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP requests giả lập (`Http::fake`, `Queue::fake`, Sanctum user).
 * - OUTPUT: PHPUnit assertions xác minh toàn bộ luồng Zalo OA Phase 2.
 * =====================================================================
 */
class ZaloOaPhase2Test extends TestCase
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
            'name'     => "Zalo Admin {$seq}",
            'email'    => "zalo-admin-{$seq}@example.test",
            'password' => Hash::make('secret123'),
        ]);
    }

    /**
     * CHỨC NĂNG: Tạo nhanh kênh Zalo OA kèm credentials mã hóa phục vụ test.
     * INPUT: array<string, mixed> $creds, array<string, mixed> $attrs.
     * OUTPUT: InboxChannel.
     *
     * @param  array<string, mixed>  $creds
     * @param  array<string, mixed>  $attrs
     */
    private function createZaloChannel(array $creds = [], array $attrs = []): InboxChannel
    {
        /** @var InboxChannel $channel */
        $channel = InboxChannel::query()->create(array_merge([
            'code'                => 'zalo-demo-' . uniqid(),
            'platform'            => InboxPlatform::ZaloOa->value,
            'auth_type'           => ChannelAuthType::OAuth->value,
            'external_channel_id' => '998877665544',
            'name'                => 'Zalo OA Demo',
            'default_ai_mode'     => ConversationAiMode::HumanTakeover->value,
            'status'              => ChannelStatus::Active->value,
        ], $attrs));

        app(ChannelTokenService::class)->writeCredentials($channel, array_merge([
            'app_id'        => '123456789012345',
            'oa_secret_key' => 'ZALO_OA_SECRET_KEY',
            'app_secret'    => 'ZALO_OA_SECRET_KEY',
        ], $creds), false);

        return $channel->fresh();
    }

    /**
     * CHỨC NĂNG: Tạo header `X-ZEvent-Signature` hợp lệ theo công thức `sha256(app_id + rawBody + timestamp + oa_secret_key)`.
     * INPUT: string $appId, string $rawBody, string $timestamp, string $oaSecretKey. OUTPUT: string.
     */
    private function signZaloPayload(string $appId, string $rawBody, string $timestamp, string $oaSecretKey): string
    {
        return 'mac=' . hash('sha256', $appId . $rawBody . $timestamp . $oaSecretKey);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng module đăng ký `ZaloOaDriver` và `/options` đánh dấu `zalo_oa` sẵn sàng (`is_ready = true`).
     * INPUT: không. OUTPUT: void.
     */
    public function test_registers_zalo_oa_driver_and_marks_zalo_ready_in_options(): void
    {
        $manager = app(InboxDriverManager::class);
        $this->assertTrue($manager->supports(InboxPlatform::ZaloOa->value));

        Sanctum::actingAs($this->adminUser(), ['*']);

        $res = $this->getJson('/api/v1/admin/omni-inbox/options')
            ->assertOk();

        $platforms = collect($res->json('data.platforms'));
        $zalo = $platforms->firstWhere('value', InboxPlatform::ZaloOa->value);

        $this->assertNotNull($zalo);
        $this->assertTrue((bool) $zalo['is_ready']);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng luồng OAuth v4 PKCE redirect -> callback đổi code lấy token và đồng bộ hồ sơ OA.
     * INPUT: không. OUTPUT: void.
     */
    public function test_zalo_oa_oauth_pkce_redirect_and_callback_stores_encrypted_tokens_and_oa_profile(): void
    {
        Sanctum::actingAs($this->adminUser(), ['*']);
        $channel = $this->createZaloChannel([], ['external_channel_id' => null]);

        // 1. Lấy OAuth redirect URL (PKCE code_challenge)
        $redirectRes = $this->postJson("/api/v1/admin/omni-inbox/channels/{$channel->id}/oauth/redirect")
            ->assertOk();

        $redirectUrl = (string) $redirectRes->json('data.redirect_url');
        $state = (string) $redirectRes->json('data.state');

        $this->assertStringStartsWith('https://oauth.zaloapp.com/v4/oa/permission?', $redirectUrl);
        $this->assertStringContainsString('app_id=123456789012345', $redirectUrl);
        $this->assertStringContainsString('code_challenge=', $redirectUrl);
        $this->assertStringContainsString("state={$state}", $redirectUrl);

        // 2. Giả lập Zalo trả Access Token + Refresh Token & hồ sơ OA /v2.0/oa/getoa
        Http::fake([
            'https://oauth.zaloapp.com/v4/oa/access_token' => Http::response([
                'access_token'  => 'ZALO_ACCESS_TOKEN_V4_NEW',
                'refresh_token' => 'ZALO_REFRESH_TOKEN_V4_NEW',
                'expires_in'    => '90000',
            ], 200),
            'https://openapi.zalo.me/v2.0/oa/getoa' => Http::response([
                'error'   => 0,
                'message' => 'Success',
                'data'    => [
                    'oa_id'  => '2456789012345',
                    'name'   => 'PrintPro Official Zalo',
                    'avatar' => 'https://example.com/zalo-oa-avatar.jpg',
                ],
            ], 200),
        ]);

        // 3. Gọi callback (trình duyệt redirect không cần Bearer header)
        $callbackRes = $this->getJson(
            "/api/v1/admin/omni-inbox/channels/oauth/zalo_oa/callback?code=AUTH_CODE_999&state={$state}&oa_id=2456789012345",
        )->assertOk();

        $callbackRes->assertJsonPath('data.channel.external_channel_id', '2456789012345');
        $callbackRes->assertJsonPath('data.channel.has_refresh_token', true);
        $callbackRes->assertJsonMissing(['access_token' => 'ZALO_ACCESS_TOKEN_V4_NEW']);

        $channel->refresh();
        $tokens = app(ChannelTokenService::class);
        $this->assertSame('ZALO_ACCESS_TOKEN_V4_NEW', $tokens->getCredential($channel, 'access_token'));
        $this->assertSame('ZALO_REFRESH_TOKEN_V4_NEW', $tokens->getCredential($channel, 'refresh_token'));
        $this->assertSame('2456789012345', $channel->external_channel_id);
        $this->assertSame('https://example.com/zalo-oa-avatar.jpg', $channel->avatar_url);
        $this->assertNotNull($channel->token_expires_at);
        $this->assertNotNull($channel->refresh_token_expires_at);

        Http::assertSent(fn ($req) => str_contains($req->url(), '/v4/oa/access_token')
            && $req->header('secret_key')[0] === 'ZALO_OA_SECRET_KEY'
            && ($req->data()['grant_type'] ?? null) === 'authorization_code'
            && ($req->data()['code'] ?? null) === 'AUTH_CODE_999'
            && ! empty($req->data()['code_verifier']));
    }

    /**
     * CHỨC NĂNG: Kiểm chứng Webhook Zalo OA xác thực `X-ZEvent-Signature`, lưu tin nhắn + đính kèm,
     *            làm giàu profile `/v3.0/oa/user/detail`, chống trùng và bỏ qua echo `oa_send_text`.
     * INPUT: không. OUTPUT: void.
     */
    public function test_zalo_webhook_verifies_zevent_signature_ingests_messages_and_ignores_oa_echo(): void
    {
        Queue::fake();

        $channel = $this->createZaloChannel([
            'access_token'  => 'ZALO_TOKEN_ABC',
            'refresh_token' => 'ZALO_REFRESH_ABC',
        ]);

        Http::fake([
            'https://openapi.zalo.me/v3.0/oa/user/detail*' => Http::response([
                'error'   => 0,
                'message' => 'Success',
                'data'    => [
                    'user_id'      => '845123456789012345',
                    'display_name' => 'Anh Minh Zalo',
                    'avatar'       => 'https://example.com/minh-zalo.jpg',
                ],
            ], 200),
        ]);

        $timestamp = (string) (now()->getTimestampMs());
        $textPayload = [
            'app_id'     => '123456789012345',
            'sender'     => ['id' => '845123456789012345'],
            'recipient'  => ['id' => '998877665544'],
            'event_name' => 'user_send_text',
            'timestamp'  => $timestamp,
            'message'    => [
                'msg_id' => 'zalo_msg_001',
                'text'   => 'Báo giá giúp mình 1000 túi giấy kraft nhé!',
            ],
        ];
        $rawBody = json_encode($textPayload, JSON_THROW_ON_ERROR);

        // Chữ ký sai -> 403
        $this->postJson(
            "/api/v1/webhooks/omni-inbox/zalo_oa/{$channel->code}",
            $textPayload,
            ['X-ZEvent-Signature' => 'mac=invalid'],
        )->assertStatus(403);

        // Chữ ký đúng -> 200 + lưu DB + enrich profile
        $validSig = $this->signZaloPayload('123456789012345', $rawBody, $timestamp, 'ZALO_OA_SECRET_KEY');
        $this->call(
            'POST',
            "/api/v1/webhooks/omni-inbox/zalo_oa/{$channel->code}",
            [],
            [],
            [],
            [
                'CONTENT_TYPE'            => 'application/json',
                'HTTP_X_ZEVENT_SIGNATURE' => $validSig,
            ],
            $rawBody,
        )->assertOk()->assertJsonPath('status', 'EVENT_RECEIVED');

        $this->assertDatabaseHas('inbox_contacts', [
            'inbox_channel_id' => $channel->id,
            'external_user_id' => '845123456789012345',
            'display_name'     => 'Anh Minh Zalo',
        ]);
        $this->assertDatabaseHas('inbox_messages', [
            'external_message_id' => 'zalo_msg_001',
            'content'             => 'Báo giá giúp mình 1000 túi giấy kraft nhé!',
        ]);

        // Gửi lại cùng msg_id -> không nhân đôi
        $this->call(
            'POST',
            "/api/v1/webhooks/omni-inbox/zalo_oa/{$channel->code}",
            [],
            [],
            [],
            [
                'CONTENT_TYPE'            => 'application/json',
                'HTTP_X_ZEVENT_SIGNATURE' => $validSig,
            ],
            $rawBody,
        )->assertOk();
        $this->assertSame(1, InboxMessage::query()->where('external_message_id', 'zalo_msg_001')->count());

        // Gửi ảnh `user_send_image` -> lưu message type image
        $imagePayload = [
            'app_id'     => '123456789012345',
            'sender'     => ['id' => '845123456789012345'],
            'recipient'  => ['id' => '998877665544'],
            'event_name' => 'user_send_image',
            'timestamp'  => $timestamp,
            'message'    => [
                'msg_id'      => 'zalo_img_002',
                'attachments' => [
                    [
                        'type'    => 'image',
                        'payload' => [
                            'url'         => 'https://example.com/sample-design.jpg',
                            'description' => 'Mẫu hộp giấy',
                        ],
                    ],
                ],
            ],
        ];
        $imageRaw = json_encode($imagePayload, JSON_THROW_ON_ERROR);
        $this->call(
            'POST',
            "/api/v1/webhooks/omni-inbox/zalo_oa/{$channel->code}",
            [],
            [],
            [],
            [
                'CONTENT_TYPE'            => 'application/json',
                'HTTP_X_ZEVENT_SIGNATURE' => $this->signZaloPayload('123456789012345', $imageRaw, $timestamp, 'ZALO_OA_SECRET_KEY'),
            ],
            $imageRaw,
        )->assertOk();

        $this->assertDatabaseHas('inbox_messages', [
            'external_message_id' => 'zalo_img_002',
            'message_type'        => MessageType::Image->value,
        ]);

        // Echo từ OA (`oa_send_text`) khi nhân viên nhắn trên Zalo OA -> lưu thành tin outbound (staff) + chống trùng
        $echoPayload = [
            'app_id'     => '123456789012345',
            'sender'     => ['id' => '998877665544', 'admin_id' => '3253944929875622323'],
            'recipient'  => ['id' => '845123456789012345'],
            'event_name' => 'oa_send_text',
            'timestamp'  => $timestamp,
            'message'    => [
                'msg_id' => 'zalo_echo_003',
                'text'   => 'Tin echo từ OA app',
            ],
        ];
        $echoRaw = json_encode($echoPayload, JSON_THROW_ON_ERROR);
        $this->call(
            'POST',
            "/api/v1/webhooks/omni-inbox/zalo_oa/{$channel->code}",
            [],
            [],
            [],
            [
                'CONTENT_TYPE'            => 'application/json',
                'HTTP_X_ZEVENT_SIGNATURE' => $this->signZaloPayload('123456789012345', $echoRaw, $timestamp, 'ZALO_OA_SECRET_KEY'),
            ],
            $echoRaw,
        )->assertOk()
            ->assertJsonPath('received', 1)
            ->assertJsonPath('persisted', 1);

        $this->assertDatabaseHas('inbox_messages', [
            'external_message_id' => 'zalo_echo_003',
            'direction'           => MessageDirection::Outbound->value,
            'sender_type'         => MessageSenderType::Staff->value,
            'delivery_status'     => MessageDeliveryStatus::Sent->value,
            'content'             => 'Tin echo từ OA app',
        ]);

        // Gửi lại echo trùng `msg_id` -> idempotent, persisted = 0
        $this->call(
            'POST',
            "/api/v1/webhooks/omni-inbox/zalo_oa/{$channel->code}",
            [],
            [],
            [],
            [
                'CONTENT_TYPE'            => 'application/json',
                'HTTP_X_ZEVENT_SIGNATURE' => $this->signZaloPayload('123456789012345', $echoRaw, $timestamp, 'ZALO_OA_SECRET_KEY'),
            ],
            $echoRaw,
        )->assertOk()
            ->assertJsonPath('persisted', 0);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng gửi tin CS `/v3.0/oa/message/cs` tự gia hạn token sắp hết hạn và tuân thủ cửa sổ 48 giờ.
     * INPUT: không. OUTPUT: void.
     */
    public function test_zalo_outbound_send_auto_refreshes_expiring_token_and_enforces_48h_window(): void
    {
        Sanctum::actingAs($this->adminUser(), ['*']);

        // Access Token chỉ còn 30 phút -> phải tự refresh trước khi gọi /v3.0/oa/message/cs
        $channel = $this->createZaloChannel([
            'access_token'  => 'OLD_EXPIRING_ZALO_TOKEN',
            'refresh_token' => 'OLD_SINGLE_USE_REFRESH',
        ], [
            'token_expires_at' => now()->addMinutes(30),
        ]);

        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloOa->value,
            'external_user_id' => 'ZALO_USER_777',
            'display_name'     => 'Chị Hương',
        ]);

        // Khách nhắn cách đây 30 giờ -> vượt 24h Meta nhưng vẫn TRONG 48h Zalo OA!
        $conv = InboxConversation::query()->create([
            'inbox_channel_id'         => $channel->id,
            'inbox_contact_id'         => $contact->id,
            'status'                   => 'open',
            'ai_mode'                  => ConversationAiMode::HumanTakeover->value,
            'last_customer_message_at' => now()->subHours(30),
            'last_message_at'          => now()->subHours(30),
        ]);

        Http::fake([
            'https://oauth.zaloapp.com/v4/oa/access_token' => Http::response([
                'access_token'  => 'FRESH_ZALO_ACCESS_TOKEN',
                'refresh_token' => 'ROTATED_ZALO_REFRESH_TOKEN',
                'expires_in'    => '90000',
            ], 200),
            'https://openapi.zalo.me/v3.0/oa/message/cs' => Http::response([
                'error'   => 0,
                'message' => 'Success',
                'data'    => ['message_id' => 'zalo_sent_mid_555'],
            ], 200),
        ]);

        $replyRes = $this->postJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/messages", [
            'content' => 'Dạ chị Hương ơi, bên em gửi mẫu hộp in offset ạ!',
        ])->assertStatus(202);

        $sentMsg = InboxMessage::query()->findOrFail((int) $replyRes->json('data.id'));
        $this->assertSame(MessageDeliveryStatus::Sent->value, $sentMsg->delivery_status);
        $this->assertSame('zalo_sent_mid_555', $sentMsg->external_message_id);

        $tokens = app(ChannelTokenService::class);
        $channel->refresh();
        $this->assertSame('FRESH_ZALO_ACCESS_TOKEN', $tokens->getCredential($channel, 'access_token'));
        $this->assertSame('ROTATED_ZALO_REFRESH_TOKEN', $tokens->getCredential($channel, 'refresh_token'));

        Http::assertSent(fn ($req) => str_contains($req->url(), '/v3.0/oa/message/cs')
            && $req->header('access_token')[0] === 'FRESH_ZALO_ACCESS_TOKEN'
            && data_get($req->data(), 'recipient.user_id') === 'ZALO_USER_777');

        // Khách nhắn cách đây 49 giờ -> quá 48h Zalo OA -> job gửi tin thất bại có lý do rõ ràng
        $conv->forceFill(['last_customer_message_at' => now()->subHours(49)])->save();
        Queue::fake();

        $expiredRes = $this->postJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/messages", [
            'content' => 'Tin nhắn ngoài cửa sổ 48h',
        ])->assertStatus(202);

        $expiredMsgId = (int) $expiredRes->json('data.id');
        app()->call([new SendOutboundMessageJob($expiredMsgId), 'handle']);

        $expiredMsg = InboxMessage::query()->findOrFail($expiredMsgId);
        $this->assertSame(MessageDeliveryStatus::Failed->value, $expiredMsg->delivery_status);
        $this->assertStringContainsString('48 giờ', (string) $expiredMsg->error_message);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng `RefreshChannelTokensJob` và endpoint `POST /channels/{channel}/refresh-token`
     *            xoay vòng token và đánh dấu `token_expired` khi Zalo từ chối refresh.
     * INPUT: không. OUTPUT: void.
     */
    public function test_refresh_channel_tokens_job_and_manual_refresh_endpoint_handle_rotation_and_expiry(): void
    {
        Sanctum::actingAs($this->adminUser(), ['*']);

        $expiringChannel = $this->createZaloChannel([
            'access_token'  => 'EXPIRING_SOON_TOKEN',
            'refresh_token' => 'REFRESH_1',
        ], [
            'token_expires_at' => now()->addMinutes(90),
        ]);

        Http::fake([
            'https://oauth.zaloapp.com/v4/oa/access_token' => Http::sequence()
                ->push([
                    'access_token'  => 'JOB_REFRESHED_ACCESS',
                    'refresh_token' => 'REFRESH_2',
                    'expires_in'    => '90000',
                ], 200)
                ->push([
                    'error'       => -14014,
                    'error_name'  => 'Invalid refresh token',
                    'message'     => 'Refresh token đã hết hạn hoặc đã sử dụng',
                ], 400),
        ]);

        // 1. Job định kỳ xoay vòng token sắp hết hạn
        app()->call([new RefreshChannelTokensJob(), 'handle']);

        $expiringChannel->refresh();
        $tokens = app(ChannelTokenService::class);
        $this->assertSame('JOB_REFRESHED_ACCESS', $tokens->getCredential($expiringChannel, 'access_token'));
        $this->assertSame('REFRESH_2', $tokens->getCredential($expiringChannel, 'refresh_token'));
        $this->assertSame(ChannelStatus::Active->value, $expiringChannel->status);

        // 2. Manual refresh bị Zalo từ chối -> đánh dấu token_expired & trả 422
        $this->postJson("/api/v1/admin/omni-inbox/channels/{$expiringChannel->id}/refresh-token")
            ->assertStatus(422);

        $expiringChannel->refresh();
        $this->assertSame(ChannelStatus::TokenExpired->value, $expiringChannel->status);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng endpoint test Zalo OA luôn trả HTTP 200 kể cả khi chưa khớp chữ ký, và không lưu DB.
     * INPUT: không. OUTPUT: void.
     */
    public function test_zalo_webhook_test_ping_endpoint_forces_http_200_without_persisting_messages(): void
    {
        $channel = $this->createZaloChannel();

        $this->get("/api/v1/webhooks/omni-inbox/zalo_oa/{$channel->code}/test")
            ->assertOk()
            ->assertSeeText('OK');

        $this->postJson(
            "/api/v1/webhooks/omni-inbox/zalo_oa/{$channel->code}/test",
            [
                'app_id'     => '123456789012345',
                'event_name' => 'user_send_text',
                'timestamp'  => (string) now()->getTimestampMs(),
                'message'    => ['msg_id' => 'test_ping_1', 'text' => 'This is testing message'],
            ],
            ['X-ZEvent-Signature' => 'mac=invalid_for_test'],
        )->assertOk()
            ->assertJsonPath('status', 'EVENT_RECEIVED')
            ->assertJsonPath('mode', 'test_ping');

        $this->postJson('/api/v1/webhooks/omni-inbox/zalo_oa/any-unknown-code/test', [])
            ->assertOk()
            ->assertJsonPath('status', 'EVENT_RECEIVED');

        $this->assertDatabaseCount('inbox_messages', 0);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng khi chưa có `oa_secret_key`, webhook chính trả 200 PENDING_OA_SECRET (không lưu DB),
     *            và sau khi cập nhật `oa_secret_key` thì tự động bật lại xác thực chữ ký X-ZEvent-Signature.
     * INPUT: không. OUTPUT: void.
     */
    public function test_zalo_webhook_returns_200_pending_when_oa_secret_missing_then_enforces_signature_once_saved(): void
    {
        Sanctum::actingAs($this->adminUser(), ['*']);

        // 1. Kênh chỉ có app_id & app_secret, chưa có oa_secret_key
        $channel = $this->createZaloChannel([
            'app_id'        => '123456789012345',
            'app_secret'    => 'OAUTH_APP_SECRET_ONLY',
            'oa_secret_key' => null,
        ]);

        $timestamp = (string) now()->getTimestampMs();
        $payload = [
            'app_id'     => '123456789012345',
            'sender'     => ['id' => '845123456789012345'],
            'recipient'  => ['id' => '998877665544'],
            'event_name' => 'user_send_text',
            'timestamp'  => $timestamp,
            'message'    => ['msg_id' => 'pending_msg_1', 'text' => 'Test setup webhook'],
        ];
        $rawBody = json_encode($payload, JSON_THROW_ON_ERROR);

        // Chưa có oa_secret_key -> trả 200 PENDING_OA_SECRET nhưng tuyệt đối không lưu tin nhắn
        $this->postJson(
            "/api/v1/webhooks/omni-inbox/zalo_oa/{$channel->code}",
            $payload,
            ['X-ZEvent-Signature' => 'mac=anything'],
        )->assertOk()
            ->assertJsonPath('status', 'PENDING_OA_SECRET')
            ->assertJsonPath('persisted', 0);

        $this->assertDatabaseCount('inbox_messages', 0);

        // 2. Sau khi lấy được OA Secret Key từ Zalo và lưu vào kênh -> bắt buộc đúng chữ ký
        $this->putJson("/api/v1/admin/omni-inbox/channels/{$channel->id}", [
            'credentials' => ['oa_secret_key' => 'REAL_WEBHOOK_OA_SECRET'],
        ])->assertOk();

        // Sai chữ ký (hoặc ký bằng app_secret OAuth cũ) -> 403
        $this->postJson(
            "/api/v1/webhooks/omni-inbox/zalo_oa/{$channel->code}",
            $payload,
            ['X-ZEvent-Signature' => $this->signZaloPayload('123456789012345', $rawBody, $timestamp, 'OAUTH_APP_SECRET_ONLY')],
        )->assertStatus(403);

        // Đúng chữ ký bằng oa_secret_key -> 200 EVENT_RECEIVED và lưu DB
        Http::fake([
            'https://openapi.zalo.me/v3.0/oa/user/detail*' => Http::response(['error' => 0, 'data' => ['display_name' => 'Khách Zalo']], 200),
        ]);
        $this->call(
            'POST',
            "/api/v1/webhooks/omni-inbox/zalo_oa/{$channel->code}",
            [],
            [],
            [],
            [
                'CONTENT_TYPE'            => 'application/json',
                'HTTP_X_ZEVENT_SIGNATURE' => $this->signZaloPayload('123456789012345', $rawBody, $timestamp, 'REAL_WEBHOOK_OA_SECRET'),
            ],
            $rawBody,
        )->assertOk()
            ->assertJsonPath('status', 'EVENT_RECEIVED')
            ->assertJsonPath('persisted', 1);

        $this->assertDatabaseHas('inbox_messages', ['external_message_id' => 'pending_msg_1']);

        // 3. Xóa oa_secret_key (gửi null) -> quay lại chế độ chờ HTTP 200
        $this->putJson("/api/v1/admin/omni-inbox/channels/{$channel->id}", [
            'credentials' => ['oa_secret_key' => null],
        ])->assertOk();

        $this->postJson(
            "/api/v1/webhooks/omni-inbox/zalo_oa/{$channel->code}",
            $payload,
        )->assertOk()
            ->assertJsonPath('status', 'PENDING_OA_SECRET');
    }

    /** CHỨC NĂNG: Kết nối kênh xong trả về đúng địa chỉ quản trị đã đổi tên. */
    public function test_oauth_callback_returns_to_renamed_admin_path(): void
    {
        $settings = app(GeneralSettings::class);
        $settings->admin_path = 'quan-ly';
        $settings->save();

        $location = (string) $this->get('/api/v1/admin/omni-inbox/channels/oauth/zalo_oa/callback?code=x&state=het-han')->assertRedirect()->headers->get('Location');
        $this->assertStringContainsString('/quan-ly/omni-inbox/channels?oauth_status=error', $location);
        $this->assertStringNotContainsString('/admin/', $location);
    }
}
