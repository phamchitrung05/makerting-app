<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Tools\Request as ToolRequest;
use Mockery;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\Tools\AuthorizedSdkToolWrapper;
use Modules\AiAgentStudio\Tools\ToolTraceCollector;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\SafeRemoteFetcherContract;
use Modules\Core\DTOs\RemoteFetchResultDto;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Modules\CoreAi\DTOs\AiStructuredResponse;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Models\AiProvider;
use Modules\Identity\Models\User;
use Modules\Media\Models\MediaAsset;
use Modules\OmniInbox\Ai\Tools\ArchiveMessageMediaTool;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Jobs\ArchiveInboundImageJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\Config\PromptPolicyConfigResolver;
use Modules\OmniInbox\Services\InboundImageVisionService;
use Modules\OmniInbox\Services\Media\ConversationMediaListingBuilder;
use Modules\OmniInbox\Services\Media\InboundMediaDownloader;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Modules\OmniInbox\Settings\OmniInboxSettings;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử toàn bộ Step 2 — Tự động lưu ảnh khách gửi
 * về thư viện Media theo quy tắc AI Vision (`[SAVE_RULE: N]`), Job nền,
 * `InboundMediaDownloader`, private signed preview và tool Center Agent
 * `omni_inbox.archive_message_media`.
 * =====================================================================
 */
class OmniInboxMediaArchiveTest extends TestCase
{
    use RefreshDatabase;

    private string $pngBinary;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::findOrCreate('omni_inbox.view', 'admin');
        Permission::findOrCreate('media.manage', 'admin');

        $decoded = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            true
        );
        $this->assertIsString($decoded);
        $this->pngBinary = $decoded;
    }

    private function makeUser(array $perms = []): User
    {
        $user = User::query()->create([
            'name'     => 'Owner Archive Test',
            'email'    => 'archive-' . uniqid() . '@example.test',
            'password' => Hash::make('secret123'),
        ]);

        if ($perms !== []) {
            $user->givePermissionTo($perms);
        }

        return $user;
    }

    /** @return array{channel: InboxChannel, contact: InboxContact, conversation: InboxConversation} */
    private function seedConversation(): array
    {
        $channel = InboxChannel::query()->create([
            'code'                => 'archive_ch_' . uniqid(),
            'name'                => 'Kênh Lưu Ảnh Test',
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'external_channel_id' => 'ext_' . uniqid(),
            'status'              => ChannelStatus::Active->value,
            'ai_mode'             => ConversationAiMode::AiAuto->value,
            'settings_json'       => [],
        ]);

        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'uid_' . uniqid(),
            'display_name'     => 'Vui Coffe',
        ]);

        $conversation = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'ai_mode'          => ConversationAiMode::AiAuto->value,
            'context_json'     => [],
        ]);
        $conversation->setRelation('channel', $channel);
        $conversation->setRelation('contact', $contact);

        return compact('channel', 'contact', 'conversation');
    }

    private function seedVisionModel(): AiModel
    {
        $provider = AiProvider::query()->create([
            'key'                  => 'vision-archive-provider',
            'driver'               => 'openai',
            'name'                 => 'Vision Archive Provider',
            'base_url'             => 'https://api.example.test/v1',
            'api_key_encrypted'    => 'sk-test-key',
            'extra_keys_encrypted' => [],
            'is_active'            => true,
            'config_json'          => [],
        ]);

        return AiModel::query()->create([
            'ai_provider_id'    => $provider->id,
            'remote_model_id'   => 'gpt-vision-archive',
            'label'             => 'GPT Vision Archive',
            'capabilities_json' => [AiModel::CAP_VISION],
            'is_enabled'        => true,
            'is_available'      => true,
        ]);
    }

    public function test_config_resolver_normalizes_active_rules_and_sanitizes_folders(): void
    {
        /** @var OmniInboxSettings $settings */
        $settings = app(OmniInboxSettings::class);
        $settings->media_archive_enabled = true;
        $settings->media_archive_rules = [
            ['description' => 'Bill chuyển khoản', 'folder' => '../omni-inbox/bills/', 'visibility' => 'private', 'is_active' => true],
            ['description' => 'Quy tắc đang tắt', 'folder' => 'omni-inbox/off', 'visibility' => 'public', 'is_active' => false],
            ['description' => '   ', 'folder' => 'omni-inbox/empty', 'visibility' => 'public', 'is_active' => true],
            ['description' => 'Logo & mẫu in', 'folder' => 'omni-inbox/customer', 'visibility' => 'invalid', 'is_active' => true],
        ];
        $settings->save();

        $config = app(OmniInboxConfigService::class);
        $this->assertTrue($config->mediaArchiveEnabled());
        $rules = $config->mediaArchiveRules();

        $this->assertCount(2, $rules);
        $this->assertSame(1, $rules[0]['index']);
        $this->assertSame('omni-inbox/bills', $rules[0]['folder']);
        $this->assertSame('private', $rules[0]['visibility']);

        $this->assertSame(2, $rules[1]['index']);
        $this->assertSame('omni-inbox/customer', $rules[1]['folder']);
        $this->assertSame('public', $rules[1]['visibility']);

        $this->assertSame('omni-inbox/customer', PromptPolicyConfigResolver::sanitizeMediaFolder('../../..'));
        $this->assertSame('Ảnh Bill', PromptPolicyConfigResolver::sanitizeMediaFolder(' /Ảnh Bill/ '));
        $this->assertSame('Ảnh Thiết Kế/Khách VIP', PromptPolicyConfigResolver::sanitizeMediaFolder('../Ảnh Thiết Kế//Khách VIP/'));
    }

    public function test_vision_appends_rules_strips_save_tag_and_dispatches_archive_job_only_when_matched(): void
    {
        Queue::fake();

        $vision = $this->seedVisionModel();
        /** @var OmniInboxSettings $settings */
        $settings = app(OmniInboxSettings::class);
        $settings->vision_ai_model_id = $vision->id;
        $settings->media_archive_enabled = true;
        $settings->media_archive_rules = [
            ['description' => 'Ảnh bill chuyển khoản ngân hàng', 'folder' => 'omni-inbox/bills', 'visibility' => 'private', 'is_active' => true],
            ['description' => 'Ảnh logo hoặc mẫu in ấn', 'folder' => 'omni-inbox/customer', 'visibility' => 'public', 'is_active' => true],
        ];
        $settings->save();

        ['conversation' => $conversation] = $this->seedConversation();

        $billMsg = InboxMessage::query()->create([
            'conversation_id'  => $conversation->id,
            'direction'        => MessageDirection::Inbound->value,
            'sender_type'      => MessageSenderType::Customer->value,
            'message_type'     => MessageType::Image->value,
            'content'          => 'Em CK rồi ạ',
            'attachments_json' => [['type' => 'image', 'url' => 'https://cdn.example.test/bill-1188.png']],
            'delivery_status'  => MessageDeliveryStatus::Sent->value,
            'sent_at'          => now()->subMinutes(2),
        ]);

        $otherMsg = InboxMessage::query()->create([
            'conversation_id'  => $conversation->id,
            'direction'        => MessageDirection::Inbound->value,
            'sender_type'      => MessageSenderType::Customer->value,
            'message_type'     => MessageType::Image->value,
            'content'          => 'Ảnh chụp đường phố',
            'attachments_json' => [['type' => 'image', 'url' => 'https://cdn.example.test/street.png']],
            'delivery_status'  => MessageDeliveryStatus::Sent->value,
            'sent_at'          => now()->subMinute(),
        ]);

        $mockFetcher = Mockery::mock(SafeRemoteFetcherContract::class);
        $mockFetcher->shouldReceive('fetch')
            ->twice()
            ->andReturn(new RemoteFetchResultDto(
                status: 200,
                body: $this->pngBinary,
                headers: ['content-type' => 'image/png'],
                finalUrl: 'https://cdn.example.test/ok.png',
                contentType: 'image/png',
            ));
        $this->app->instance(SafeRemoteFetcherContract::class, $mockFetcher);

        $capturedPrompts = [];
        $mockGateway = Mockery::mock(CoreAiGatewayContract::class);
        $mockGateway->shouldReceive('executeStructured')
            ->twice()
            ->andReturnUsing(function (AiStructuredRequest $req) use (&$capturedPrompts): AiStructuredResponse {
                $sys = (string) ($req->messages[0]['content'] ?? '');
                $capturedPrompts[] = $sys;
                $isBill = str_contains((string) ($req->messages[1]['content'] ?? ''), 'CK');

                return new AiStructuredResponse(
                    text: $isBill
                        ? "Biên lai VietinBank chuyển 1,370,000 VND tới BIDV 8607377666.\n[SAVE_RULE: 1]"
                        : "Ảnh chụp cảnh đường phố không liên quan đơn hàng.\n[SAVE_RULE: 0]",
                    remoteModelId: 'gpt-vision-archive',
                    providerKey: 'vision-archive-provider',
                );
            });
        $this->app->instance(CoreAiGatewayContract::class, $mockGateway);

        $count = app(InboundImageVisionService::class)->enrichMessages(collect([$billMsg, $otherMsg]), 5);
        $this->assertSame(2, $count);

        foreach ($capturedPrompts as $sys) {
            $this->assertStringContainsString('1. Ảnh bill chuyển khoản ngân hàng', $sys);
            $this->assertStringContainsString('2. Ảnh logo hoặc mẫu in ấn', $sys);
            $this->assertStringContainsString('[SAVE_RULE: <số>]', $sys);
        }

        $billMsg->refresh();
        $otherMsg->refresh();

        $this->assertSame('Biên lai VietinBank chuyển 1,370,000 VND tới BIDV 8607377666.', $billMsg->attachments_json[0]['ai_vision_summary']);
        $this->assertStringNotContainsString('SAVE_RULE', (string) $billMsg->attachments_json[0]['ai_vision_summary']);
        $this->assertSame(1, $billMsg->attachments_json[0]['ai_vision_archive_rule']);

        $this->assertStringNotContainsString('SAVE_RULE', (string) $otherMsg->attachments_json[0]['ai_vision_summary']);
        $this->assertArrayNotHasKey('ai_vision_archive_rule', $otherMsg->attachments_json[0]);

        Queue::assertPushed(ArchiveInboundImageJob::class, 1);
        Queue::assertPushed(ArchiveInboundImageJob::class, function (ArchiveInboundImageJob $job) use ($billMsg): bool {
            return $job->messageId === $billMsg->id
                && $job->folder === 'omni-inbox/bills'
                && $job->visibility === 'private'
                && $job->ruleIndex === 1;
        });
    }

    public function test_archive_job_stores_private_asset_dedupes_and_exposes_signed_preview_url(): void
    {
        Http::fake([
            'https://cdn.example.test/bill-private.png' => Http::response($this->pngBinary, 200, ['Content-Type' => 'image/png']),
        ]);

        ['conversation' => $conversation] = $this->seedConversation();
        $billMsg = InboxMessage::query()->create([
            'conversation_id'  => $conversation->id,
            'direction'        => MessageDirection::Inbound->value,
            'sender_type'      => MessageSenderType::Customer->value,
            'message_type'     => MessageType::Image->value,
            'content'          => 'Bill cọc',
            'attachments_json' => [['type' => 'image', 'url' => 'https://cdn.example.test/bill-private.png']],
            'delivery_status'  => MessageDeliveryStatus::Sent->value,
            'sent_at'          => now(),
        ]);

        $job = new ArchiveInboundImageJob(
            conversationId: $conversation->id,
            messageId: $billMsg->id,
            url: 'https://cdn.example.test/bill-private.png',
            folder: 'omni-inbox/bills',
            visibility: 'private',
            ruleIndex: 1,
        );
        $job->handle(app(InboundMediaDownloader::class));

        $billMsg->refresh();
        $att = $billMsg->attachments_json[0];
        $this->assertNotEmpty($att['media_asset_id']);
        $this->assertSame('private', $att['saved_visibility']);
        $this->assertSame('omni-inbox/bills', $att['saved_folder']);
        $this->assertSame("/api/v1/admin/media/assets/{$att['media_asset_id']}/stream", $att['saved_url']);

        $asset = MediaAsset::query()->findOrFail($att['media_asset_id']);
        $this->assertSame('omni-inbox/bills', $asset->folder);
        $this->assertSame(MediaAsset::VISIBILITY_PRIVATE, $asset->visibility);

        // Chạy lại job: không tạo MediaAsset trùng.
        $job->handle(app(InboundMediaDownloader::class));
        $this->assertSame(1, MediaAsset::query()->count());

        // ConversationMediaListingBuilder sinh relative signed share-stream URL cho ảnh private.
        $item = app(ConversationMediaListingBuilder::class)->formatAssetItem(
            asset: $asset,
            origin: 'customer',
            isDraft: false,
            isSent: true,
            messageId: $billMsg->id,
            createdAt: now()->toIso8601String(),
        );
        $this->assertStringStartsWith("/api/v1/admin/media/assets/{$asset->id}/share-stream?", (string) $item['url']);
    }

    public function test_archive_message_media_tool_enforces_permissions_and_archives_by_rule_or_folder(): void
    {
        /** @var AgentToolRegistryContract $registry */
        $registry = app(AgentToolRegistryContract::class);
        $this->assertTrue($registry->has(ArchiveMessageMediaTool::KEY));

        $tool = $registry->get(ArchiveMessageMediaTool::KEY);
        $this->assertSame('omni_inbox.view', $tool->requiredPermission());

        // Thiếu omni_inbox.view -> wrapper chặn.
        $noViewUser = $this->makeUser(['media.manage']);
        $wrapper = new AuthorizedSdkToolWrapper(
            $tool,
            new AgentExecutionContext(userId: $noViewUser->id),
            new ToolTraceCollector(),
        );
        $deniedView = json_decode((string) $wrapper->handle(new ToolRequest(['message_id' => 1])), true);
        $this->assertFalse($deniedView['ok'] ?? true);
        $this->assertSame('permission_denied', $deniedView['error'] ?? null);

        // Có omni_inbox.view nhưng thiếu media.manage -> tool chặn.
        $noManageUser = $this->makeUser(['omni_inbox.view']);
        $deniedManage = json_decode($tool->execute(['message_id' => 1], new AgentExecutionContext(userId: $noManageUser->id)), true);
        $this->assertFalse($deniedManage['ok'] ?? true);
        $this->assertSame('permission_denied', $deniedManage['error'] ?? null);

        // Có đủ quyền: lưu theo rule_index và lưu trực tiếp bằng folder/visibility.
        $owner = $this->makeUser(['omni_inbox.view', 'media.manage']);

        /** @var OmniInboxSettings $settings */
        $settings = app(OmniInboxSettings::class);
        $settings->media_archive_enabled = true;
        $settings->media_archive_rules = [
            ['description' => 'Ảnh bill CK', 'folder' => 'omni-inbox/bills', 'visibility' => 'private', 'is_active' => true],
        ];
        $settings->save();

        Http::fake([
            'https://cdn.example.test/tool-bill.png' => Http::response($this->pngBinary, 200, ['Content-Type' => 'image/png']),
        ]);

        ['conversation' => $conversation] = $this->seedConversation();
        $msg = InboxMessage::query()->create([
            'conversation_id'  => $conversation->id,
            'direction'        => MessageDirection::Inbound->value,
            'sender_type'      => MessageSenderType::Customer->value,
            'message_type'     => MessageType::Image->value,
            'content'          => 'Bill CK 1tr37',
            'attachments_json' => [['type' => 'image', 'url' => 'https://cdn.example.test/tool-bill.png']],
            'delivery_status'  => MessageDeliveryStatus::Sent->value,
            'sent_at'          => now(),
        ]);

        $res = json_decode($tool->execute([
            'message_id' => $msg->id,
            'rule_index' => 1,
        ], new AgentExecutionContext(userId: $owner->id)), true);

        $this->assertTrue($res['ok'] ?? false);
        $this->assertSame('omni-inbox/bills', $res['folder'] ?? null);
        $this->assertSame('private', $res['visibility'] ?? null);
        $this->assertSame(1, $res['rule_index'] ?? null);

        // Tin nhắn outbound phải bị từ chối rõ ràng.
        $outboundMsg = InboxMessage::query()->create([
            'conversation_id'  => $conversation->id,
            'direction'        => MessageDirection::Outbound->value,
            'sender_type'      => MessageSenderType::Staff->value,
            'message_type'     => MessageType::Image->value,
            'content'          => 'Mẫu shop gửi',
            'attachments_json' => [['type' => 'image', 'url' => 'https://cdn.example.test/shop.png']],
            'delivery_status'  => MessageDeliveryStatus::Sent->value,
            'sent_at'          => now(),
        ]);
        $outRes = json_decode($tool->execute(['message_id' => $outboundMsg->id], new AgentExecutionContext(userId: $owner->id)), true);
        $this->assertFalse($outRes['ok'] ?? true);
        $this->assertSame('not_inbound_message', $outRes['error'] ?? null);
    }
}
