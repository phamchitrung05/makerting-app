<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Modules\Identity\Models\User;
use Modules\Core\Contracts\SafeRemoteFetcherContract;
use Modules\Core\DTOs\RemoteFetchResultDto;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Modules\CoreAi\DTOs\AiStructuredResponse;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Models\AiProvider;
use Modules\OmniInbox\Ai\Learning\QaDistillationPromptBuilder;
use Modules\OmniInbox\Ai\Memory\ConversationWindowMemory;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Enums\QaExampleSourceType;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\InboundImageVisionService;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Modules\OmniInbox\Settings\OmniInboxSettings;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử luồng 2 chặng Đọc ảnh (Vision -> Consultation LLM)
 * và cấu hình `vision_ai_model_id` trong module OmniInbox.
 * =====================================================================
 */
class OmniInboxVisionTest extends TestCase
{
    use RefreshDatabase;

    private function seedAiModels(): array
    {
        $provider = AiProvider::query()->create([
            'key'                  => 'vision-provider',
            'driver'               => 'openai',
            'name'                 => 'Vision Provider Test',
            'base_url'             => 'https://api.example.test/v1',
            'api_key_encrypted'    => 'sk-test-vision-key',
            'extra_keys_encrypted' => [],
            'is_active'            => true,
            'config_json'          => [],
        ]);

        $textOnlyModel = AiModel::query()->create([
            'ai_provider_id'    => $provider->id,
            'remote_model_id'   => 'claude-sonnet-5-5',
            'label'             => 'Claude Sonnet 5.5 (Text Only)',
            'capabilities_json' => [AiModel::CAP_TEXT_GENERATION, AiModel::CAP_STRUCTURED_OUTPUT],
            'is_enabled'        => true,
            'is_available'      => true,
        ]);

        $visionModel = AiModel::query()->create([
            'ai_provider_id'    => $provider->id,
            'remote_model_id'   => 'gpt-6.2-astra',
            'label'             => 'GPT 6.2 Astra (Vision)',
            'capabilities_json' => [AiModel::CAP_TEXT_GENERATION, AiModel::CAP_STRUCTURED_OUTPUT, AiModel::CAP_VISION],
            'is_enabled'        => true,
            'is_available'      => true,
        ]);

        return compact('provider', 'textOnlyModel', 'visionModel');
    }

    public function test_vision_model_setting_only_resolves_models_with_vision_capability(): void
    {
        ['textOnlyModel' => $textOnly, 'visionModel' => $vision] = $this->seedAiModels();

        /** @var OmniInboxSettings $settings */
        $settings = app(OmniInboxSettings::class);
        $settings->vision_ai_model_id = $textOnly->id;
        $settings->save();

        $config = app(OmniInboxConfigService::class);
        $rejected = $config->resolveVisionAiModelTarget();
        $this->assertNull($rejected['provider_key']);
        $this->assertNull($rejected['model_id']);

        $settings->vision_ai_model_id = $vision->id;
        $settings->save();

        $resolved = $config->resolveVisionAiModelTarget();
        $this->assertSame($vision->id, $resolved['model_db_id']);
        $this->assertSame('vision-provider', $resolved['provider_key']);
        $this->assertSame('gpt-6.2-astra', $resolved['model_id']);
    }

    public function test_inbound_image_vision_analyzes_once_caches_skips_stickers_and_feeds_memory_and_learning(): void
    {
        ['visionModel' => $vision] = $this->seedAiModels();

        /** @var OmniInboxSettings $settings */
        $settings = app(OmniInboxSettings::class);
        $settings->vision_ai_model_id = $vision->id;
        $settings->save();

        $channel = InboxChannel::query()->create([
            'code'                => 'vision_ch_1',
            'name'                => 'Kênh Vision Test',
            'platform'            => InboxPlatform::FacebookMessenger->value,
            'external_channel_id' => 'vision_page_1',
            'status'              => ChannelStatus::Active->value,
            'ai_mode'             => ConversationAiMode::AiAuto->value,
            'settings_json'       => [],
        ]);

        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::FacebookMessenger->value,
            'external_user_id' => 'vision_psid_1',
            'display_name'     => 'Chị Hoa',
            'phone'            => '0909123456',
        ]);

        $conversation = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'ai_mode'          => ConversationAiMode::AiAuto->value,
            'context_json'     => [],
        ]);
        $conversation->setRelation('channel', $channel);
        $conversation->setRelation('contact', $contact);

        // Tin 1: Sticker biểu cảm — KHÔNG được gọi Vision.
        InboxMessage::query()->create([
            'conversation_id'  => $conversation->id,
            'direction'        => MessageDirection::Inbound->value,
            'sender_type'      => MessageSenderType::Customer->value,
            'message_type'     => MessageType::Sticker->value,
            'content'          => null,
            'attachments_json' => [
                ['type' => 'sticker', 'sticker_id' => 'fb-stk-99', 'url' => 'https://cdn.example.test/sticker.png'],
            ],
            'delivery_status'  => MessageDeliveryStatus::Sent->value,
            'sent_at'          => now()->subMinutes(5),
        ]);

        // Tin 2: Danh thiếp Zalo — KHÔNG được gọi Vision.
        InboxMessage::query()->create([
            'conversation_id'  => $conversation->id,
            'direction'        => MessageDirection::Inbound->value,
            'sender_type'      => MessageSenderType::Customer->value,
            'message_type'     => MessageType::Image->value,
            'content'          => 'Danh thiếp',
            'attachments_json' => [
                ['type' => 'contact_card', 'title' => 'Chị Hoa', 'url' => 'https://zaloapp.com'],
            ],
            'delivery_status'  => MessageDeliveryStatus::Sent->value,
            'sent_at'          => now()->subMinutes(3),
        ]);

        // Tin 3: Ảnh thật khách gửi — PHẢI gọi Vision đúng 1 lần rồi cache.
        $imageMessage = InboxMessage::query()->create([
            'conversation_id'  => $conversation->id,
            'direction'        => MessageDirection::Inbound->value,
            'sender_type'      => MessageSenderType::Customer->value,
            'message_type'     => MessageType::Image->value,
            'content'          => 'Báo giá giúp em mẫu túi này nhé',
            'attachments_json' => [
                ['type' => 'image', 'url' => 'https://cdn.example.test/sample-bag.png'],
            ],
            'delivery_status'  => MessageDeliveryStatus::Sent->value,
            'sent_at'          => now()->subMinute(),
        ]);

        // 1x1 PNG hợp lệ.
        $pngBinary = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
        $this->assertIsString($pngBinary);

        $mockFetcher = Mockery::mock(SafeRemoteFetcherContract::class);
        $mockFetcher->shouldReceive('fetch')
            ->once()
            ->with('https://cdn.example.test/sample-bag.png', Mockery::type('array'))
            ->andReturn(new RemoteFetchResultDto(
                status: 200,
                body: $pngBinary,
                headers: ['content-type' => 'image/png'],
                finalUrl: 'https://cdn.example.test/sample-bag.png',
                contentType: 'image/png',
            ));
        $this->app->instance(SafeRemoteFetcherContract::class, $mockFetcher);

        $capturedRequest = null;
        $mockGateway = Mockery::mock(CoreAiGatewayContract::class);
        $mockGateway->shouldReceive('executeStructured')
            ->once()
            ->andReturnUsing(function (AiStructuredRequest $req) use (&$capturedRequest): AiStructuredResponse {
                $capturedRequest = $req;

                return new AiStructuredResponse(
                    text: 'Ảnh mẫu túi giấy kraft nâu in logo Malibu Coffee, SĐT 0909123456, quai dây xoắn kích thước 20x25cm.',
                    remoteModelId: 'gpt-6.2-astra',
                    providerKey: 'vision-provider',
                );
            });
        $this->app->instance(CoreAiGatewayContract::class, $mockGateway);

        $windowMemory = app(ConversationWindowMemory::class);
        $windowBundle = $windowMemory->resolve($conversation);

        $visionService = app(InboundImageVisionService::class);

        // Lần 1: Phân tích ảnh thật và lưu cache vào DB.
        $countFirst = $visionService->enrichMessages($windowBundle['all']);
        $this->assertSame(1, $countFirst);

        $this->assertInstanceOf(AiStructuredRequest::class, $capturedRequest);
        $this->assertSame(AiModel::CAP_VISION, $capturedRequest->requiredCapability());
        $this->assertSame('vision-provider', $capturedRequest->providerKey);
        $this->assertSame('gpt-6.2-astra', $capturedRequest->modelId);
        $this->assertSame('omniinbox', $capturedRequest->module);
        $this->assertSame('inbox_image_vision', $capturedRequest->operation);
        $this->assertSame('image/png', $capturedRequest->attachments[0]['mime']);
        $this->assertSame(base64_encode($pngBinary), $capturedRequest->attachments[0]['data']);

        // Kiểm tra đã lưu cache xuống DB.
        $imageMessage->refresh();
        $cachedAtt = $imageMessage->attachments_json[0];
        $this->assertStringContainsString('túi giấy kraft nâu', (string) ($cachedAtt['ai_vision_summary'] ?? ''));
        $this->assertSame('gpt-6.2-astra', $cachedAtt['ai_vision_model'] ?? null);
        $this->assertNotEmpty($cachedAtt['ai_vision_at'] ?? null);

        // Lần 2: Đã có cache -> KHÔNG gọi fetcher hay Vision thêm lần nào (Mockery ->once() sẽ bắt nếu gọi lại).
        $countSecond = $visionService->enrichMessages($windowBundle['all']);
        $this->assertSame(0, $countSecond);

        // Chặng 2: Prompt bộ nhớ hội thoại cho Model Tư vấn giữ nguyên prefix `[Khách gửi 1 hình ảnh]` và nối mô tả ảnh.
        $section = $windowMemory->formatSection($conversation, $windowBundle);
        $this->assertStringContainsString('[Khách gửi 1 hình ảnh]', $section);
        $this->assertStringContainsString('(Nội dung ảnh: Ảnh mẫu túi giấy kraft nâu', $section);

        // AI Tự Học cũng nhận mô tả ảnh đã được ẩn danh SĐT!
        $learningPrompt = app(QaDistillationPromptBuilder::class)->buildForConversation(
            conversation: $conversation,
            messages: $windowBundle['all'],
            sourceType: QaExampleSourceType::Manual->value,
        );
        $this->assertStringContainsString('[Nội dung ảnh:', $learningPrompt['prompt']);
        $this->assertStringContainsString('túi giấy kraft nâu', $learningPrompt['prompt']);
        $this->assertStringNotContainsString('0909123456', $learningPrompt['prompt']);
    }

    /**
     * CHỨC NĂNG: Chùm album outbound >= 5 ảnh liên tiếp trong 30s chỉ đọc tối đa 1 ảnh đại diện,
     * gắn `ai_vision_skipped = 'bulk_album'` cho phần dư để các lượt sau không tốn Vision lặp lại,
     * trong khi chùm nhỏ 2 ảnh bảng giá vẫn đọc đầy đủ.
     */
    public function test_bulk_outbound_photo_album_analyzes_only_representative_while_small_batch_reads_all(): void
    {
        ['visionModel' => $visionModel] = $this->seedAiModels();

        $settings = app(OmniInboxSettings::class);
        $settings->vision_ai_model_id = $visionModel->id;
        $settings->save();

        $channel = InboxChannel::query()->create([
            'code'                => 'zalo-album-vision',
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'external_channel_id' => '617393004545834671',
            'name'                => 'Malibu Print',
            'default_ai_mode'     => ConversationAiMode::AiAuto->value,
        ]);
        $contact = $channel->contacts()->create([
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'cust_album_1',
            'display_name'     => 'Anh Phúc',
        ]);
        $conversation = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'ai_mode'          => ConversationAiMode::AiAuto->value,
        ]);

        $baseTime = now()->subMinutes(5);
        $albumMessages = [];
        for ($i = 1; $i <= 6; $i++) {
            $albumMessages[] = InboxMessage::query()->create([
                'conversation_id'  => $conversation->id,
                'direction'        => MessageDirection::Outbound->value,
                'sender_type'      => MessageSenderType::Staff->value,
                'message_type'     => MessageType::Image->value,
                'content'          => '',
                'attachments_json' => [[
                    'type' => 'image',
                    'url'  => "https://cdn.example.test/album-sample-{$i}.png",
                ]],
                'sent_at'          => $baseTime->copy()->addSeconds($i),
            ]);
        }

        // Nhóm nhỏ 2 ảnh bảng giá cách chùm album > 2 phút -> phải đọc đủ cả 2.
        $priceMessages = [];
        for ($j = 1; $j <= 2; $j++) {
            $priceMessages[] = InboxMessage::query()->create([
                'conversation_id'  => $conversation->id,
                'direction'        => MessageDirection::Outbound->value,
                'sender_type'      => MessageSenderType::Staff->value,
                'message_type'     => MessageType::Image->value,
                'content'          => '',
                'attachments_json' => [[
                    'type' => 'image',
                    'url'  => "https://cdn.example.test/price-table-{$j}.png",
                ]],
                'sent_at'          => $baseTime->copy()->addMinutes(3)->addSeconds($j),
            ]);
        }

        $pngBinary = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');

        $fetcher = $this->mock(SafeRemoteFetcherContract::class);
        $fetcher->shouldReceive('fetch')
            ->times(3)
            ->andReturn(new RemoteFetchResultDto(
                status: 200,
                body: $pngBinary,
                headers: ['content-type' => 'image/png'],
                finalUrl: 'https://cdn.example.test/ok.png',
                contentType: 'image/png',
            ));

        $gateway = $this->mock(CoreAiGatewayContract::class);
        $gateway->shouldReceive('executeStructured')
            ->times(3)
            ->andReturn(new AiStructuredResponse(
                text: '{"summary":"Ảnh mẫu thực tế ly nhựa in logo."}',
                data: ['summary' => 'Ảnh mẫu thực tế ly nhựa in logo.'],
                providerKey: 'vision-provider',
                remoteModelId: 'gpt-6.2-astra',
            ));

        $visionService = app(InboundImageVisionService::class);
        $all = InboxMessage::query()->where('conversation_id', $conversation->id)->orderBy('id')->get();

        // Lượt 1: đọc tối đa 2 ảnh mới nhất (2 ảnh bảng giá) + đánh dấu bulk_album cho 5/6 ảnh chùm album.
        $this->assertSame(2, $visionService->enrichMessages($all));

        // Lượt 2: chỉ còn đúng 1 ảnh đại diện của chùm album (5 ảnh dư đã có `bulk_album`).
        $allReloaded = InboxMessage::query()->where('conversation_id', $conversation->id)->orderBy('id')->get();
        $this->assertSame(1, $visionService->enrichMessages($allReloaded));

        // Lượt 3: 0 ảnh phải đọc thêm nữa.
        $allFinal = InboxMessage::query()->where('conversation_id', $conversation->id)->orderBy('id')->get();
        $this->assertSame(0, $visionService->enrichMessages($allFinal));

        $skippedCount = 0;
        foreach ($albumMessages as $m) {
            $m->refresh();
            if (($m->attachments_json[0]['ai_vision_skipped'] ?? null) === 'bulk_album') {
                $skippedCount++;
            }
        }
        $this->assertSame(5, $skippedCount);
    }

    /**
     * Kiểm tra endpoint `POST /conversations/{conversation}/messages/{message}/analyze-image`:
     * - Đọc được ảnh từng bị bỏ qua (`ai_vision_skipped = bulk_album`) và gỡ cờ bỏ qua.
     * - Gọi lại khi `force = false` trả kết quả cache (không gọi Vision lần 2).
     * - Gọi lại khi `force = true` ép đọc lại và cập nhật mô tả mới.
     * - Chặn sticker/index sai (422) và chặn tin nhắn khác hội thoại (404).
     */
    public function test_manual_analyze_image_endpoint_reads_skipped_image_respects_cache_and_force(): void
    {
        ['visionModel' => $vision] = $this->seedAiModels();

        /** @var OmniInboxSettings $settings */
        $settings = app(OmniInboxSettings::class);
        $settings->vision_ai_model_id = $vision->id;
        $settings->save();

        $user = User::query()->create([
            'name'      => 'Vision Test Admin',
            'email'     => 'vision-test-' . uniqid() . '@example.com',
            'password'  => Hash::make('secret123'),
            'is_active' => true,
        ]);
        Sanctum::actingAs($user, ['*']);

        $channel = InboxChannel::query()->create([
            'code'                => 'vision_manual_ch',
            'name'                => 'Kênh Vision Manual',
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'external_channel_id' => 'zalo_manual_1',
            'status'              => ChannelStatus::Active->value,
            'ai_mode'             => ConversationAiMode::AiAuto->value,
            'settings_json'       => [],
        ]);

        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'zalo_u_manual_1',
            'display_name'     => 'Anh Tiến',
        ]);

        $conversation = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'ai_mode'          => ConversationAiMode::AiAuto->value,
            'context_json'     => [],
        ]);

        $otherContact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'zalo_u_manual_2',
            'display_name'     => 'Khách khác',
        ]);

        $otherConversation = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $otherContact->id,
            'ai_mode'          => ConversationAiMode::AiAuto->value,
            'context_json'     => [],
        ]);

        $message = InboxMessage::query()->create([
            'conversation_id'  => $conversation->id,
            'direction'        => MessageDirection::Outbound->value,
            'sender_type'      => MessageSenderType::Staff->value,
            'message_type'     => MessageType::Image->value,
            'content'          => 'Bảng giá ly in logo',
            'attachments_json' => [
                [
                    'type'              => 'image',
                    'url'               => 'https://cdn.example.test/banggia-ly.png',
                    'ai_vision_skipped' => 'bulk_album',
                ],
                [
                    'type'       => 'sticker',
                    'sticker_id' => 'stk-1',
                    'url'        => 'https://cdn.example.test/stk.png',
                ],
            ],
            'delivery_status'  => MessageDeliveryStatus::Sent->value,
            'sent_at'          => now()->subMinute(),
        ]);

        $pngBinary = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');

        $fetcher = $this->mock(SafeRemoteFetcherContract::class);
        $fetcher->shouldReceive('fetch')
            ->twice()
            ->andReturn(new RemoteFetchResultDto(
                status: 200,
                body: $pngBinary,
                headers: ['content-type' => 'image/png'],
                finalUrl: 'https://cdn.example.test/banggia-ly.png',
                contentType: 'image/png',
            ));

        $gateway = $this->mock(CoreAiGatewayContract::class);
        $gateway->shouldReceive('executeStructured')
            ->twice()
            ->andReturn(
                new AiStructuredResponse(
                    text: 'Bảng báo giá 1.000 ly nhựa 500ml in 1 màu giá 950đ/ly.',
                    data: null,
                    providerKey: 'vision-provider',
                    remoteModelId: 'gpt-6.2-astra',
                ),
                new AiStructuredResponse(
                    text: 'Bảng báo giá cập nhật: 1.000 ly kèm nắp cầu giá 1.050đ/ly.',
                    data: null,
                    providerKey: 'vision-provider',
                    remoteModelId: 'gpt-6.2-astra',
                ),
            );

        $endpoint = "/api/v1/admin/omni-inbox/conversations/{$conversation->id}/messages/{$message->id}/analyze-image";

        // 1. Đọc ảnh từng bị `bulk_album`: thành công và gỡ `ai_vision_skipped`.
        $res1 = $this->postJson($endpoint, ['attachment_index' => 0]);
        $res1->assertOk()
            ->assertJsonPath('data.attachments_json.0.ai_vision_summary', 'Bảng báo giá 1.000 ly nhựa 500ml in 1 màu giá 950đ/ly.')
            ->assertJsonPath('data.attachments_json.0.ai_vision_model', 'gpt-6.2-astra');

        $message->refresh();
        $this->assertArrayNotHasKey('ai_vision_skipped', $message->attachments_json[0]);
        $this->assertNotEmpty($message->attachments_json[0]['ai_vision_at'] ?? null);

        // 2. Gọi lại không force: dùng lại cache (gateway KHÔNG bị gọi thêm).
        $res2 = $this->postJson($endpoint, ['attachment_index' => 0, 'force' => false]);
        $res2->assertOk()
            ->assertJsonPath('data.attachments_json.0.ai_vision_summary', 'Bảng báo giá 1.000 ly nhựa 500ml in 1 màu giá 950đ/ly.');

        // 3. Gọi lại với `force = true`: đọc lại và cập nhật mô tả mới.
        $res3 = $this->postJson($endpoint, ['attachment_index' => 0, 'force' => true]);
        $res3->assertOk()
            ->assertJsonPath('data.attachments_json.0.ai_vision_summary', 'Bảng báo giá cập nhật: 1.000 ly kèm nắp cầu giá 1.050đ/ly.');

        // 4. Sticker (index 1) bị từ chối 422.
        $this->postJson($endpoint, ['attachment_index' => 1])->assertStatus(422);

        // 5. Tin nhắn không thuộc hội thoại bị từ chối 404.
        $wrongEndpoint = "/api/v1/admin/omni-inbox/conversations/{$otherConversation->id}/messages/{$message->id}/analyze-image";
        $this->postJson($wrongEndpoint, ['attachment_index' => 0])->assertStatus(404);
    }
}
