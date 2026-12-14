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
use Modules\AiAgentStudio\Services\AgentStudioRunner;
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
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\Executive\ExecutiveZaloBridgeService;
use Modules\OmniInbox\Services\InboundMessageIngestService;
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
}
