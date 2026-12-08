<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Modules\Media\Actions\UploadMediaAssetAction;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Models\MediaAssetUsage;
use Modules\Media\Registries\MediaSlotRegistry;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\ConversationStatus;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\ConversationMediaService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test Tab Media của mỗi hội thoại OmniInbox.
 * =====================================================================
 *
 * Kiểm chứng:
 * - Đăng ký 3 slot đa hình `inbox_conversation.ai_design`, `sent`, `customer`.
 * - Gửi tin nhắn có `media_asset_id` tự động gắn `media_asset_usages`.
 * - API `GET /conversations/{id}/media` gom đủ ảnh AI (kèm prompt/nháp), nhân viên,
 *   khách gửi và lọc bỏ sticker biểu cảm.
 * - API `POST /conversations/{id}/media/attach` & `save-inbound` (kèm chặn SSRF).
 * =====================================================================
 */
class ConversationMediaTabTest extends TestCase
{
    use RefreshDatabase;

    private function adminUser(): User
    {
        static $seq = 0;
        $seq++;

        return User::query()->create([
            'name'     => "Omni Media Admin {$seq}",
            'email'    => "omni-media-admin-{$seq}@example.test",
            'password' => Hash::make('secret123'),
        ]);
    }

    private function seedConversation(): array
    {
        $channel = InboxChannel::query()->create([
            'name'                => 'Fanpage Demo',
            'code'                => 'fp-demo-' . uniqid(),
            'platform'            => InboxPlatform::FacebookMessenger->value,
            'external_channel_id' => '99112233',
            'status'              => 'active',
            'default_ai_mode'     => ConversationAiMode::AiDraft->value,
        ]);

        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::FacebookMessenger->value,
            'external_user_id' => 'psid-' . uniqid(),
            'display_name'     => 'Anh Minh',
        ]);

        $conversation = InboxConversation::query()->create([
            'inbox_channel_id'         => $channel->id,
            'inbox_contact_id'         => $contact->id,
            'status'                   => ConversationStatus::Open->value,
            'ai_mode'                  => ConversationAiMode::AiDraft->value,
            'last_customer_message_at' => now(),
        ]);

        return [$channel, $contact, $conversation];
    }

    private function createTestImageAsset(string $title = 'Sample Image', ?int $userId = null): MediaAsset
    {
        Storage::fake('media_public');
        $file = UploadedFile::fake()->image(uniqid('img_') . '.png', 400, 400);

        return app(UploadMediaAssetAction::class)->execute($file, [
            'folder'     => 'omni-inbox',
            'visibility' => MediaAsset::VISIBILITY_PUBLIC,
            'title'      => $title,
            'created_by' => $userId,
            'dedupe'     => false,
        ]);
    }

    public function test_registers_polymorphic_conversation_media_slots(): void
    {
        $registry = app(MediaSlotRegistry::class);

        $this->assertNotNull($registry->resolve('inbox_conversation.ai_design'));
        $this->assertNotNull($registry->resolve('inbox_conversation.sent'));
        $this->assertNotNull($registry->resolve('inbox_conversation.customer'));
    }

    public function test_staff_send_message_with_media_attaches_polymorphic_usage_and_lists_all_sources(): void
    {
        Queue::fake();
        $user = $this->adminUser();
        Sanctum::actingAs($user, ['*']);

        [, , $conversation] = $this->seedConversation();
        $staffAsset = $this->createTestImageAsset('Ảnh nhân viên gửi', $user->id);
        $aiAsset = $this->createTestImageAsset('Ảnh AI thiết kế', $user->id);

        // Gắn metadata AI vào file của $aiAsset giống StoreGeneratedMediaAction.
        $mediaFile = $aiAsset->mediaFile();
        $mediaFile->setCustomProperty('ai_generation', [
            'source' => 'agent_tool',
            'prompt' => 'Minimalist matte black gift box mockup',
        ]);
        $mediaFile->save();

        // Gắn slot ai_design và đặt ở bản nháp AI.
        app(ConversationMediaService::class)->attachAsset($conversation, $aiAsset->id, 'ai_design');
        $conversation->forceFill([
            'pending_ai_draft_text'      => 'Em gửi anh mẫu thiết kế hộp quà ạ',
            'pending_ai_draft_meta_json' => [
                'generated_at' => now()->toIso8601String(),
                'attachments'  => [
                    [
                        'type'           => 'image',
                        'media_asset_id' => $aiAsset->id,
                        'url'            => 'https://example.test/ai.png',
                        'name'           => $aiAsset->title,
                    ],
                ],
            ],
        ])->save();

        // Tin nhắn khách gửi gồm 1 ảnh thật + 1 sticker (phải loại bỏ sticker).
        InboxMessage::query()->create([
            'conversation_id'  => $conversation->id,
            'direction'        => MessageDirection::Inbound->value,
            'sender_type'      => MessageSenderType::Customer->value,
            'message_type'     => MessageType::Image->value,
            'attachments_json' => [
                ['type' => 'image', 'url' => 'https://cdn.example.test/customer-ref.jpg', 'name' => 'Mẫu khách chụp'],
            ],
            'delivery_status'  => MessageDeliveryStatus::Delivered->value,
            'sent_at'          => now()->subMinutes(5),
        ]);

        InboxMessage::query()->create([
            'conversation_id'  => $conversation->id,
            'direction'        => MessageDirection::Inbound->value,
            'sender_type'      => MessageSenderType::Customer->value,
            'message_type'     => MessageType::Sticker->value,
            'attachments_json' => [
                ['type' => 'image', 'url' => 'https://cdn.example.test/sticker-like.png', 'sticker_id' => '369239263222822'],
            ],
            'delivery_status'  => MessageDeliveryStatus::Delivered->value,
            'sent_at'          => now()->subMinutes(4),
        ]);

        // Nhân viên gửi tin kèm media_asset_id.
        $this->postJson("/api/v1/admin/omni-inbox/conversations/{$conversation->id}/messages", [
            'content'        => 'Bên em gửi anh bảng màu mới',
            'media_asset_id' => $staffAsset->id,
        ])->assertStatus(202);

        $this->assertDatabaseHas('media_asset_usages', [
            'media_asset_id' => $staffAsset->id,
            'linkable_type'  => $conversation->getMorphClass(),
            'linkable_id'    => $conversation->id,
            'slot'           => 'inbox_conversation.sent',
        ]);

        $res = $this->getJson("/api/v1/admin/omni-inbox/conversations/{$conversation->id}/media")
            ->assertOk();

        $res->assertJsonPath('data.counts.all', 3)
            ->assertJsonPath('data.counts.ai', 1)
            ->assertJsonPath('data.counts.staff', 1)
            ->assertJsonPath('data.counts.customer', 1);

        $items = $res->json('data.items');
        $urls = array_column($items, 'url');
        $this->assertNotContains('https://cdn.example.test/sticker-like.png', $urls);
        $this->assertContains('https://cdn.example.test/customer-ref.jpg', $urls);

        $aiItem = collect($items)->firstWhere('media_asset_id', $aiAsset->id);
        $this->assertSame('ai', $aiItem['origin']);
        $this->assertTrue($aiItem['is_draft']);
        $this->assertSame('Minimalist matte black gift box mockup', $aiItem['ai_prompt']);

        // Duyệt nháp AI -> gắn slot + đánh dấu đã gửi, không bị trùng item.
        $this->postJson("/api/v1/admin/omni-inbox/conversations/{$conversation->id}/ai-draft/approve")
            ->assertStatus(202);

        $resAfter = $this->getJson("/api/v1/admin/omni-inbox/conversations/{$conversation->id}/media")
            ->assertOk();
        $resAfter->assertJsonPath('data.counts.all', 3);

        $aiItemAfter = collect($resAfter->json('data.items'))->firstWhere('media_asset_id', $aiAsset->id);
        $this->assertTrue($aiItemAfter['is_sent']);
        $this->assertFalse($aiItemAfter['is_draft']);
    }

    public function test_can_save_inbound_customer_photo_to_media_library_and_block_ssrf(): void
    {
        Storage::fake('media_public');
        $user = $this->adminUser();
        Sanctum::actingAs($user, ['*']);

        [, , $conversation] = $this->seedConversation();

        $msg = InboxMessage::query()->create([
            'conversation_id'  => $conversation->id,
            'direction'        => MessageDirection::Inbound->value,
            'sender_type'      => MessageSenderType::Customer->value,
            'message_type'     => MessageType::Image->value,
            'attachments_json' => [
                ['type' => 'image', 'url' => 'https://cdn.example.test/logo-khach.png'],
            ],
            'delivery_status'  => MessageDeliveryStatus::Delivered->value,
            'sent_at'          => now(),
        ]);

        // Tạo bytes ảnh PNG hợp lệ qua UploadedFile::fake (giữ biến để tránh GC xóa file tạm).
        $fakeImg = UploadedFile::fake()->image('logo.png', 120, 120);
        $pngBytes = file_get_contents($fakeImg->getRealPath());

        Http::fake([
            'https://cdn.example.test/logo-khach.png' => Http::response($pngBytes, 200, ['Content-Type' => 'image/png']),
        ]);

        $res = $this->postJson("/api/v1/admin/omni-inbox/conversations/{$conversation->id}/media/save-inbound", [
            'message_id' => $msg->id,
            'url'        => 'https://cdn.example.test/logo-khach.png',
        ])->assertOk();

        $savedId = (int) $res->json('data.item.media_asset_id');
        $this->assertGreaterThan(0, $savedId);
        $this->assertDatabaseHas('media_assets', [
            'id'     => $savedId,
            'folder' => 'omni-inbox/customer',
        ]);
        $this->assertDatabaseHas('media_asset_usages', [
            'media_asset_id' => $savedId,
            'linkable_type'  => $conversation->getMorphClass(),
            'linkable_id'    => $conversation->id,
            'slot'           => 'inbox_conversation.customer',
        ]);

        // Kiểm tra guard chặn SSRF URL nội bộ.
        $this->postJson("/api/v1/admin/omni-inbox/conversations/{$conversation->id}/media/save-inbound", [
            'message_id' => $msg->id,
            'url'        => 'http://127.0.0.1/secret.png',
        ])->assertStatus(422);

        $usageCount = MediaAssetUsage::query()->where('media_asset_id', $savedId)->count();
        $this->assertSame(1, $usageCount);
    }
}
