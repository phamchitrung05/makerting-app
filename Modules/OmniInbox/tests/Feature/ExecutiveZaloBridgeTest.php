<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Modules\AiAgentStudio\Ai\Presets\CentralAssistantPreset;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\DTOs\AgentRunResultDto;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Services\AgentPresetSyncService;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\Core\Services\CredentialVault;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Models\AiProvider;
use Modules\Identity\Models\User;
use Modules\OmniInbox\DTOs\InboundMessageDto;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Jobs\ProcessExecutiveZaloJob;
use Modules\OmniInbox\Jobs\ProcessInboundDebounceJob;
use Modules\OmniInbox\Jobs\SendOutboundMessageJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\Executive\ExecutiveZaloBridgeService;
use Modules\OmniInbox\Services\InboundMessageIngestService;
use Modules\OmniInbox\Settings\OmniInboxSettings;
use Modules\WritingStyle\Enums\WritingContentType;
use Modules\WritingStyle\Enums\WritingProfileStatus;
use Modules\WritingStyle\Models\WritingProfile;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử Task 4.2 — Cổng Zalo cho Center Agent
 * hỗ trợ song song cả Cách A (Group trên kênh thường) và Cách B (Kênh Zalo
 * phụ 1-1 chuyên làm Trợ lý cho Chủ shop).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - makeOwnerAdmin(): Tạo User chủ shop và đăng nhập Sanctum phục vụ gọi API.
 * - test_executive_room_toggle_isolates_from_customer_stats_and_runs_way_a_group(): Kiểm tra bật Cách A, tách khỏi thống kê khách, chặn người lạ, gọi Center Agent và xử lý lệnh `/reset`.
 * - test_way_a_group_require_mention_respects_center_alias(): Kiểm tra chế độ bắt buộc `@tag` trong Group bỏ qua chat thường và kích hoạt khi gõ `@center agent`.
 * - test_executive_channel_way_b_handles_owner_1on1_and_blocks_outsiders(): Kiểm tra tạo kênh Cách B, im lặng với người lạ và trả lời 1-1 khi đúng UID chủ shop.
 * - test_center_agent_prioritizes_dedicated_model_and_applies_way_b_persona_and_writing_style(): Kiểm tra ưu tiên Model LLM riêng của Center Agent, tên xưng hô & WritingStyle kênh Cách B.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - Input: API requests, InboundMessageDto giả lập và AgentStudioRunner mock.
 * - Output: PHPUnit assertions xác nhận điều phối Queue, bảo mật UID chủ shop và cách ly thống kê.
 * =====================================================================
 */
class ExecutiveZaloBridgeTest extends TestCase
{
    use RefreshDatabase;

    protected function makeOwnerAdmin(): User
    {
        $user = User::query()->create([
            'name'      => 'Chủ shop Test',
            'email'     => 'owner-zalo-' . uniqid() . '@example.com',
            'password'  => Hash::make('secret123'),
            'is_active' => true,
        ]);

        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    public function test_executive_room_toggle_isolates_from_customer_stats_and_runs_way_a_group(): void
    {
        Queue::fake();
        $owner = $this->makeOwnerAdmin();

        $this->assertTrue(Schema::hasColumn('inbox_conversations', 'is_executive_room'));

        $channel = InboxChannel::query()->create([
            'code'                => 'zalo-shop-' . uniqid(),
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'external_channel_id' => 'own_shop_uid',
            'name'                => 'In Ấn Malibu Print',
            'default_ai_mode'     => ConversationAiMode::AiAuto->value,
            'status'              => ChannelStatus::Active->value,
            'settings_json'       => [
                'owner_zalo_uids' => ['owner_uid_1'],
            ],
            'created_by'          => $owner->id,
        ]);

        $groupContact = $channel->contacts()->create([
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'grp_exec_1',
            'display_name'     => 'Nhóm Sếp Điều Hành',
        ]);

        $conv = InboxConversation::query()->create([
            'inbox_channel_id'      => $channel->id,
            'inbox_contact_id'      => $groupContact->id,
            'thread_type'           => 'group',
            'status'                => 'open',
            'ai_mode'               => ConversationAiMode::AiAuto->value,
            'unread_count'          => 5,
            'needs_human_attention' => true,
            'is_training'           => true,
        ]);

        // Bật Cách A qua API PATCH -> tự xóa `is_training`, `unread_count`, `needs_human_attention`, lưu admin userId.
        $this->patchJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}", [
            'is_executive_room' => true,
        ])->assertOk()
            ->assertJsonPath('data.is_executive_room', true)
            ->assertJsonPath('data.is_training', false)
            ->assertJsonPath('data.unread_count', 0);

        $conv->refresh();
        $this->assertSame($owner->id, data_get($conv->context_json, 'executive_admin_user_id'));
        $this->assertSame(0, InboxConversation::query()->nonTraining()->where('id', $conv->id)->count());

        /** @var InboundMessageIngestService $ingest */
        $ingest = app(InboundMessageIngestService::class);

        // 1. Người ngoài UID chủ shop nhắn vào nhóm -> KHÔNG trigger Center Agent và KHÔNG chạy chatbot khách.
        $ingest->ingest($channel, new InboundMessageDto(
            externalUserId: 'grp_exec_1',
            externalMessageId: 'ext_stranger_1',
            messageType: MessageType::Text->value,
            content: 'Báo cáo doanh thu hôm nay đi em',
            rawPayload: ['sender_uid' => 'stranger_uid_999'],
            isEcho: false,
            threadType: 'group',
            senderRole: 'customer',
            senderUid: 'stranger_uid_999',
        ));
        Queue::assertNotPushed(ProcessExecutiveZaloJob::class);
        Queue::assertNotPushed(ProcessInboundDebounceJob::class);

        // 2. Chính nick chủ shop (isEcho = true, senderRole = owner, sender_uid = owner_uid_1) nhắn hỏi báo cáo -> chạy Center Agent.
        $ownerMsg = $ingest->ingest($channel, new InboundMessageDto(
            externalUserId: 'grp_exec_1',
            externalMessageId: 'ext_owner_1',
            messageType: MessageType::Text->value,
            content: 'Hôm nay mấy đơn rồi em?',
            rawPayload: ['sender_uid' => 'owner_uid_1', 'sender_role' => 'owner'],
            isEcho: true,
            threadType: 'group',
            senderRole: 'owner',
            senderUid: 'owner_uid_1',
        ));
        $this->assertNotNull($ownerMsg);
        Queue::assertPushed(ProcessExecutiveZaloJob::class, 1);
        Queue::assertNotPushed(ProcessInboundDebounceJob::class);

        // Chạy ExecutiveZaloBridgeService::handleMessage với AgentStudioRunner fake.
        $capturedInputs = [];
        $runner = $this->mock(AgentStudioRunner::class);
        $runner->shouldReceive('runSync')
            ->once()
            ->andReturnUsing(function (AgentRunInputDto $input) use (&$capturedInputs): AgentRunResultDto {
                $capturedInputs[] = $input;

                return new AgentRunResultDto(
                    executionId: 'exec-center-zalo-a',
                    agentId: 99,
                    agentCode: CentralAssistantPreset::CODE,
                    conversationId: null,
                    text: 'Dạ hôm nay có 12 đơn mới, doanh thu 18.500.000đ ạ.',
                    structuredData: [],
                    aiRunId: 'run-center-zalo-a',
                );
            });

        $result = app(ExecutiveZaloBridgeService::class)->handleMessage($conv->fresh(), $ownerMsg);
        $this->assertSame('ok', $result['status']);
        $this->assertCount(1, $capturedInputs);
        $this->assertSame(CentralAssistantPreset::CODE, $capturedInputs[0]->agentCodeOrId);
        $this->assertSame($owner->id, $capturedInputs[0]->context->userId);
        $this->assertTrue((bool) $capturedInputs[0]->context->variable('allow_knowledge_write'));
        $this->assertTrue((bool) $capturedInputs[0]->context->variable('is_executive_room'));

        Queue::assertPushed(SendOutboundMessageJob::class, 1);

        // Kiểm tra lệnh /reset và /help không gọi LLM (0 tốn token).
        $resetMsg = InboxMessage::query()->create([
            'conversation_id'       => $conv->id,
            'direction'             => MessageDirection::Outbound->value,
            'sender_type'           => MessageSenderType::Staff->value,
            'message_type'          => MessageType::Text->value,
            'content'               => '/reset',
            'platform_payload_json' => ['sender_uid' => 'owner_uid_1', 'sender_role' => 'owner'],
            'sent_at'               => now(),
        ]);
        $resetRes = app(ExecutiveZaloBridgeService::class)->handleMessage($conv->fresh(), $resetMsg);
        $this->assertSame('reset', $resetRes['command']);
        $this->assertSame($resetMsg->id, data_get($conv->fresh()->context_json, 'executive_reset_after_message_id'));
    }

    public function test_executive_channel_way_b_handles_owner_1on1_and_blocks_outsiders(): void
    {
        Queue::fake();
        $owner = $this->makeOwnerAdmin();

        $createRes = $this->postJson('/api/v1/admin/omni-inbox/channels', [
            'name'          => 'Zalo Trợ Lý Sếp (Nội bộ)',
            'platform'      => InboxPlatform::ZaloPersonal->value,
            'auth_type'     => 'qr_session',
            'status'        => ChannelStatus::Active->value,
            'settings_json' => [
                'is_executive_channel'    => true,
                'executive_admin_user_id' => $owner->id,
                'owner_zalo_uids'         => ['boss_personal_uid'],
            ],
        ])->assertStatus(201);

        $this->assertTrue((bool) $createRes->json('data.settings_json.is_executive_channel'));
        $this->assertSame($owner->id, $createRes->json('data.settings_json.executive_admin_user_id'));

        /** @var InboxChannel $execChannel */
        $execChannel = InboxChannel::query()->findOrFail((int) $createRes->json('data.id'));

        /** @var InboundMessageIngestService $ingest */
        $ingest = app(InboundMessageIngestService::class);

        // 1. Người lạ nhắn 1-1 vào nick Zalo Trợ lý Sếp -> auto đánh dấu is_executive_room = true, 0 unread, im lặng 100%.
        $strangerMsg = $ingest->ingest($execChannel, new InboundMessageDto(
            externalUserId: 'random_stranger_888',
            externalMessageId: 'ext_s1',
            messageType: MessageType::Text->value,
            content: 'Cho hỏi giá sản phẩm?',
            rawPayload: ['sender_uid' => 'random_stranger_888'],
            isEcho: false,
            threadType: 'user',
            senderRole: 'customer',
            senderUid: 'random_stranger_888',
        ));
        $this->assertNotNull($strangerMsg);
        $this->assertTrue((bool) $strangerMsg->conversation->fresh()->is_executive_room);
        $this->assertSame(0, (int) $strangerMsg->conversation->fresh()->unread_count);
        Queue::assertNotPushed(ProcessExecutiveZaloJob::class);
        Queue::assertNotPushed(ProcessInboundDebounceJob::class);

        // 2. Chủ shop (boss_personal_uid) nhắn 1-1 vào nick Trợ lý Sếp -> kích hoạt Center Agent ngay.
        $bossMsg = $ingest->ingest($execChannel, new InboundMessageDto(
            externalUserId: 'boss_personal_uid',
            externalMessageId: 'ext_boss_1',
            messageType: MessageType::Text->value,
            content: 'Nhớ giúp anh từ nay báo công nợ trước nhé',
            rawPayload: ['sender_uid' => 'boss_personal_uid', 'sender_role' => 'owner'],
            isEcho: true,
            threadType: 'user',
            senderRole: 'owner',
            senderUid: 'boss_personal_uid',
        ));
        $this->assertNotNull($bossMsg);
        Queue::assertPushed(ProcessExecutiveZaloJob::class, 1);

        $runner = $this->mock(AgentStudioRunner::class);
        $runner->shouldReceive('runSync')
            ->once()
            ->andReturn(new AgentRunResultDto(
                executionId: 'exec-center-zalo-b',
                agentId: 99,
                agentCode: CentralAssistantPreset::CODE,
                conversationId: null,
                text: 'Dạ em đã ghi nhớ quy tắc ưu tiên báo công nợ vào kho noi_bo_quan_ly cho anh rồi ạ.',
                structuredData: [],
                aiRunId: 'run-center-zalo-b',
            ));

        $res = app(ExecutiveZaloBridgeService::class)->handleMessage($bossMsg->conversation->fresh(), $bossMsg);
        $this->assertSame('ok', $res['status']);
        Queue::assertPushed(SendOutboundMessageJob::class, 1);
    }

    public function test_way_a_group_require_mention_respects_center_alias(): void
    {
        Queue::fake();
        $owner = $this->makeOwnerAdmin();

        $channel = InboxChannel::query()->create([
            'code'                => 'zalo-mention-' . uniqid(),
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'external_channel_id' => 'own_shop_uid_2',
            'name'                => 'Kênh Test Mention',
            'default_ai_mode'     => ConversationAiMode::AiAuto->value,
            'status'              => ChannelStatus::Active->value,
            'settings_json'       => [
                'owner_zalo_uids' => ['owner_uid_mention'],
            ],
            'created_by'          => $owner->id,
        ]);

        $groupContact = $channel->contacts()->create([
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'grp_exec_mention',
            'display_name'     => 'Nhóm Điều Hành Có Nhân Viên',
        ]);

        $conv = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $groupContact->id,
            'thread_type'      => 'group',
            'status'           => 'open',
            'ai_mode'          => ConversationAiMode::AiAuto->value,
        ]);

        // Bật Phòng Điều hành kèm chế độ bắt buộc @tag.
        $this->patchJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}", [
            'is_executive_room'         => true,
            'executive_require_mention' => true,
        ])->assertOk()
            ->assertJsonPath('data.is_executive_room', true)
            ->assertJsonPath('data.executive_require_mention', true);

        /** @var InboundMessageIngestService $ingest */
        $ingest = app(InboundMessageIngestService::class);

        // 1. Chủ shop nhắn trao đổi nội bộ trong nhóm nhưng không @tag -> bỏ qua không đẩy job.
        $ingest->ingest($channel, new InboundMessageDto(
            externalUserId: 'grp_exec_mention',
            externalMessageId: 'ext_plain_group_1',
            messageType: MessageType::Text->value,
            content: 'Em An kiểm tra lại đơn khách Duyên nha',
            rawPayload: ['sender_uid' => 'owner_uid_mention', 'sender_role' => 'owner'],
            isEcho: true,
            threadType: 'group',
            senderRole: 'owner',
            senderUid: 'owner_uid_mention',
        ));
        Queue::assertNotPushed(ProcessExecutiveZaloJob::class);

        // 2. Chủ shop gõ @center agent -> kích hoạt Center Agent bình thường.
        $ingest->ingest($channel, new InboundMessageDto(
            externalUserId: 'grp_exec_mention',
            externalMessageId: 'ext_tagged_group_1',
            messageType: MessageType::Text->value,
            content: '@center agent tổng hợp doanh thu hôm nay đi em',
            rawPayload: ['sender_uid' => 'owner_uid_mention', 'sender_role' => 'owner'],
            isEcho: true,
            threadType: 'group',
            senderRole: 'owner',
            senderUid: 'owner_uid_mention',
        ));
        Queue::assertPushed(ProcessExecutiveZaloJob::class, 1);
    }

    public function test_center_agent_prioritizes_dedicated_model_and_applies_way_b_persona_and_writing_style(): void
    {
        Queue::fake();
        $owner = $this->makeOwnerAdmin();

        $vault = app(CredentialVault::class);
        $provider = AiProvider::query()->create([
            'key'               => 'exec-test-provider',
            'name'              => 'Exec Test Provider',
            'kind'              => AiProvider::KIND_OFFICIAL,
            'driver'            => AiProvider::DRIVER_OPENAI,
            'base_url'          => 'https://api.openai.com/v1',
            'api_key_encrypted' => $vault->encrypt('sk-exec-test'),
            'is_active'         => true,
        ]);

        $omniChatModel = AiModel::query()->create([
            'ai_provider_id'    => $provider->id,
            'remote_model_id'   => 'gpt-4o-mini',
            'label'             => 'Omni Chat Cheap Model',
            'capabilities_json' => [AiModel::CAP_TEXT_GENERATION, AiModel::CAP_TOOL_CALLING],
            'is_enabled'        => true,
            'is_available'      => true,
        ]);

        $centerDedicatedModel = AiModel::query()->create([
            'ai_provider_id'    => $provider->id,
            'remote_model_id'   => 'gpt-5-executive',
            'label'             => 'Center Agent Smart Model',
            'capabilities_json' => [AiModel::CAP_TEXT_GENERATION, AiModel::CAP_TOOL_CALLING],
            'is_enabled'        => true,
            'is_available'      => true,
        ]);

        // Gắn chat_ai_model_id chung cho OmniInbox.
        /** @var OmniInboxSettings $settings */
        $settings = app(OmniInboxSettings::class);
        $settings->chat_ai_model_id = $omniChatModel->id;
        $settings->save();

        // Đồng bộ Center Agent và gắn model riêng cho Center Agent.
        app(AgentPresetSyncService::class)->syncOne(new CentralAssistantPreset(), false);
        $centerAgent = AiAgent::query()->where('code', CentralAssistantPreset::CODE)->firstOrFail();
        $centerAgent->forceFill([
            'ai_provider_id' => $provider->id,
            'ai_model_id'    => $centerDedicatedModel->id,
        ])->save();

        // Tạo Writing Style riêng cho kênh Điều hành Cách B.
        $execWritingProfile = WritingProfile::query()->create([
            'name'                   => 'Văn phong Trợ lý Giám đốc',
            'content_type'           => WritingContentType::SocialPost->value,
            'language'               => 'vi',
            'status'                 => WritingProfileStatus::Active->value,
            'is_active'              => true,
            'compiled_system_prompt' => 'Báo cáo thẳng số liệu đầu dòng, ngắn gọn tối đa 5 dòng.',
            'dna_json'               => [
                'schema_version' => 2,
                'persona_stance' => [
                    'self_pronouns'     => ['value' => ['em'], 'state' => 'confirmed'],
                    'audience_pronouns' => ['value' => ['Sếp'], 'state' => 'confirmed'],
                ],
                'guardrails_anchors' => [
                    'style_anchors' => [
                        ['role' => 'Mở đầu', 'excerpt' => 'Dạ báo cáo nhanh Sếp tình hình sáng nay:'],
                    ],
                ],
            ],
        ]);

        $execChannel = InboxChannel::query()->create([
            'code'                       => 'zalo-exec-style-' . uniqid(),
            'platform'                   => InboxPlatform::ZaloPersonal->value,
            'external_channel_id'        => 'exec_bot_uid',
            'name'                       => 'Zalo Trợ Lý Sếp',
            'default_ai_mode'            => ConversationAiMode::AiAuto->value,
            'default_writing_profile_id' => $execWritingProfile->id,
            'status'                     => ChannelStatus::Active->value,
            'settings_json'              => [
                'is_executive_channel'    => true,
                'executive_admin_user_id' => $owner->id,
                'ai_persona_name'         => 'Minh Thư',
                'owner_zalo_uids'         => ['boss_uid_style'],
            ],
            'created_by'                 => $owner->id,
        ]);

        $bossMsg = app(InboundMessageIngestService::class)->ingest($execChannel, new InboundMessageDto(
            externalUserId: 'boss_uid_style',
            externalMessageId: 'ext_style_1',
            messageType: MessageType::Text->value,
            content: 'Báo cáo nhanh đơn tồn sáng nay đi em',
            rawPayload: ['sender_uid' => 'boss_uid_style', 'sender_role' => 'owner'],
            isEcho: true,
            threadType: 'user',
            senderRole: 'owner',
            senderUid: 'boss_uid_style',
        ));
        $this->assertNotNull($bossMsg);

        $captured = [];
        $runner = $this->mock(AgentStudioRunner::class);
        $runner->shouldReceive('runSync')
            ->twice()
            ->andReturnUsing(function (AgentRunInputDto $input) use (&$captured): AgentRunResultDto {
                $captured[] = $input;

                return new AgentRunResultDto(
                    executionId: 'exec-style-' . count($captured),
                    agentId: 99,
                    agentCode: CentralAssistantPreset::CODE,
                    conversationId: null,
                    text: 'Dạ em Minh Thư gửi anh báo cáo ngắn gọn ạ.',
                    structuredData: [],
                    aiRunId: 'run-style-' . count($captured),
                );
            });

        $bridge = app(ExecutiveZaloBridgeService::class);
        $bridge->handleMessage($bossMsg->conversation->fresh(), $bossMsg);

        // Lần 1: Center Agent có model riêng -> KHÔNG bị OmniInbox chat_ai_model_id ghi đè (override = null).
        $this->assertNull($captured[0]->overrideProviderKey);
        $this->assertNull($captured[0]->overrideModelId);
        $this->assertStringContainsString('Minh Thư', $captured[0]->prompt);
        $this->assertStringContainsString('Văn phong Trợ lý Giám đốc', $captured[0]->prompt);
        $this->assertStringContainsString('Dạ báo cáo nhanh Sếp tình hình sáng nay:', $captured[0]->prompt);

        // Lần 2: Nếu Center Agent chưa chọn model riêng -> fallback về chat_ai_model_id của OmniInbox.
        $centerAgent->forceFill(['ai_provider_id' => null, 'ai_model_id' => null])->save();
        $bridge->handleMessage($bossMsg->conversation->fresh(), $bossMsg);

        $this->assertSame('exec-test-provider', $captured[1]->overrideProviderKey);
        $this->assertSame('gpt-4o-mini', $captured[1]->overrideModelId);
    }

    public function test_executive_bridge_persists_and_clears_pending_delegation_context_across_turns(): void
    {
        Queue::fake();
        $owner = $this->makeOwnerAdmin();

        $execChannel = InboxChannel::query()->create([
            'code'                => 'zalo-exec-pending-del',
            'name'                => 'Mai - Báo Cáo Malibu',
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'auth_type'           => 'qr_session',
            'external_channel_id' => 'exec_pending_uid',
            'status'              => ChannelStatus::Active->value,
            'settings_json'       => [
                'is_executive_channel'    => true,
                'executive_admin_user_id' => $owner->id,
                'ai_persona_name'         => 'Mai',
                'owner_zalo_uids'         => ['boss_uid_del'],
            ],
            'created_by'          => $owner->id,
        ]);

        $msg1 = app(InboundMessageIngestService::class)->ingest($execChannel, new InboundMessageDto(
            externalUserId: 'boss_uid_del',
            externalMessageId: 'ext_del_1',
            messageType: MessageType::Text->value,
            content: 'Khách Vui Coffe chị nhận tiền rồi, kêu Hoa trả lời đi',
            rawPayload: ['sender_uid' => 'boss_uid_del', 'sender_role' => 'owner'],
            isEcho: true,
            threadType: 'group',
            senderRole: 'owner',
            senderUid: 'boss_uid_del',
        ));
        $this->assertNotNull($msg1);

        $captured = [];
        $runner = $this->mock(AgentStudioRunner::class);
        $runner->shouldReceive('runSync')
            ->twice()
            ->andReturnUsing(function (AgentRunInputDto $input) use (&$captured): AgentRunResultDto {
                $captured[] = $input;
                $turn = count($captured);

                if ($turn === 1) {
                    return new AgentRunResultDto(
                        executionId: 'exec-del-1',
                        agentId: 99,
                        agentCode: CentralAssistantPreset::CODE,
                        conversationId: null,
                        text: 'Hoa đã soạn nháp xong, anh duyệt giúp em nhé.',
                        structuredData: [],
                        toolTraces: [[
                            'tool_key'    => 'studio.delegate_agent',
                            'status'      => 'ok',
                            'result_data' => [
                                'ok'         => true,
                                'status'     => 'draft_ready',
                                'agent_code' => 'omni_inbox.sales_consultant',
                                'data'       => [
                                    'conversation_id' => 18,
                                    'customer_name'   => 'KHÁCH VUI COFFE',
                                    'channel_name'    => 'In Ấn Malibu Print',
                                    'ai_persona_name' => 'Hoa',
                                    'draft_text'      => 'Dạ em cảm ơn chị nhiều ạ!',
                                ],
                            ],
                        ]],
                        aiRunId: 'run-del-1',
                    );
                }

                return new AgentRunResultDto(
                    executionId: 'exec-del-2',
                    agentId: 99,
                    agentCode: CentralAssistantPreset::CODE,
                    conversationId: null,
                    text: 'Em đã nhờ Hoa gửi xác nhận cho khách rồi ạ.',
                    structuredData: [],
                    toolTraces: [[
                        'tool_key'    => 'studio.delegate_agent',
                        'status'      => 'ok',
                        'result_data' => [
                            'ok'         => true,
                            'status'     => 'executed',
                            'agent_code' => 'omni_inbox.sales_consultant',
                            'data'       => ['conversation_id' => 18],
                        ],
                    ]],
                    aiRunId: 'run-del-2',
                );
            });

        $bridge = app(ExecutiveZaloBridgeService::class);
        $conv = $msg1->conversation->fresh();
        $bridge->handleMessage($conv, $msg1);

        $conv->refresh();
        $pending = data_get($conv->context_json, 'last_delegation_pending');
        $this->assertIsArray($pending);
        $this->assertSame(18, $pending['target_id']);
        $this->assertSame('KHÁCH VUI COFFE', $pending['customer_name']);

        // Lượt 2: Chủ shop chỉ nhắn ngắn "oke" -> prompt phải mang sẵn target_id=18 + draft_text!
        $msg2 = app(InboundMessageIngestService::class)->ingest($execChannel, new InboundMessageDto(
            externalUserId: 'boss_uid_del',
            externalMessageId: 'ext_del_2',
            messageType: MessageType::Text->value,
            content: 'oke',
            rawPayload: ['sender_uid' => 'boss_uid_del', 'sender_role' => 'owner'],
            isEcho: true,
            threadType: 'group',
            senderRole: 'owner',
            senderUid: 'boss_uid_del',
        ));
        $bridge->handleMessage($conv->fresh(), $msg2);

        $this->assertStringContainsString('[TÁC VỤ ỦY QUYỀN ĐANG CHỜ SẾP DUYỆT GỬI]:', $captured[1]->prompt);
        $this->assertStringContainsString('target_id = 18', $captured[1]->prompt);
        $this->assertStringContainsString('Dạ em cảm ơn chị nhiều ạ!', $captured[1]->prompt);

        // Sau khi executed -> xóa last_delegation_pending.
        $conv->refresh();
        $this->assertNull(data_get($conv->context_json, 'last_delegation_pending'));
    }

    public function test_conversations_index_separates_customer_and_special_room_scopes_with_stats(): void
    {
        $owner = $this->makeOwnerAdmin();

        $shopChannel = InboxChannel::query()->create([
            'code'                => 'ch-shop-scope',
            'name'                => 'Kênh Bán Hàng',
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'auth_type'           => 'qr_session',
            'external_channel_id' => 'ext_shop_scope',
            'status'              => ChannelStatus::Active->value,
            'created_by'          => $owner->id,
        ]);

        $execChannel = InboxChannel::query()->create([
            'code'                => 'ch-exec-scope',
            'name'                => 'Mai - Phòng Điều Hành',
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'auth_type'           => 'qr_session',
            'external_channel_id' => 'ext_exec_scope',
            'status'              => ChannelStatus::Active->value,
            'settings_json'       => [
                'is_executive_channel'    => true,
                'executive_admin_user_id' => $owner->id,
            ],
            'created_by'          => $owner->id,
        ]);

        $makeConv = static function (InboxChannel $ch, string $name, bool $isTraining, bool $isExec, int $unread = 0): InboxConversation {
            $contact = InboxContact::query()->create([
                'inbox_channel_id' => $ch->id,
                'platform'         => InboxPlatform::ZaloPersonal->value,
                'external_user_id' => 'u_' . uniqid(),
                'display_name'     => $name,
            ]);

            return InboxConversation::query()->create([
                'inbox_channel_id'  => $ch->id,
                'inbox_contact_id'  => $contact->id,
                'ai_mode'           => ConversationAiMode::AiAuto->value,
                'is_training'       => $isTraining,
                'is_executive_room' => $isExec,
                'unread_count'      => $unread,
                'last_message_at'   => now(),
            ]);
        };

        $custConv = $makeConv($shopChannel, 'Khách A', false, false, 3);
        $trainConv = $makeConv($shopChannel, 'Phòng Train AI', true, false, 1);
        $execWayA = $makeConv($shopChannel, 'Phòng Điều Hành Cách A', false, true, 2);
        $execWayB = $makeConv($execChannel, 'Sếp Trên Kênh Mai', false, false, 4);

        $custRes = $this->getJson('/api/v1/admin/omni-inbox/conversations?room_scope=customer')->assertOk();
        $custIds = collect($custRes->json('data.items'))->pluck('id')->all();
        $this->assertSame([$custConv->id], $custIds);
        $this->assertSame(1, $custRes->json('data.stats.customer_total'));
        $this->assertSame(3, $custRes->json('data.stats.unread_total'));
        $this->assertSame(3, $custRes->json('data.stats.special_total'));

        $specialRes = $this->getJson('/api/v1/admin/omni-inbox/conversations?room_scope=special')->assertOk();
        $specialIds = collect($specialRes->json('data.items'))->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$trainConv->id, $execWayA->id, $execWayB->id], $specialIds);
    }
}
