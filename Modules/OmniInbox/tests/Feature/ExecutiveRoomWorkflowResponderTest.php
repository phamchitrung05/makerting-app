<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Modules\Core\Contracts\OwnerRoomMessengerContract;
use Modules\Core\Contracts\WorkflowChannelResponderRegistryContract;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Jobs\SendOutboundMessageJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\Executive\ExecutiveRoomWorkflowResponder;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử `OwnerRoomMessengerContract::listRooms()`,
 * `sendToRoom()` và bộ phản hồi workflow `ExecutiveRoomWorkflowResponder`
 * (`executive_room`) đã đăng ký trong `WorkflowChannelResponderRegistryContract`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - seedExecutiveConversation(): dựng nhanh bộ kênh/liên hệ/hội thoại Điều hành.
 * - test_list_rooms_returns_eligible_rooms_newest_first_and_excludes_stranger(): kiểm tra thứ tự, `admin_user_id` và lọc người lạ.
 * - test_send_to_room_sends_to_older_selected_room_and_dispatches_job(): kiểm tra gửi đúng phòng cũ hơn và dispatch job.
 * - test_send_to_room_rejects_stranger_customer_and_nonexistent_room(): kiểm tra từ chối phòng không hợp lệ, không tạo tin.
 * - test_executive_room_responder_is_registered_and_handles_workflow_actions(): kiểm tra đăng ký registry, `sendReply`, `saveDraftForApproval`, `escalate`, `isPausedForHuman`.
 * =====================================================================
 */
class ExecutiveRoomWorkflowResponderTest extends TestCase
{
    use RefreshDatabase;

    /**
     * CHỨC NĂNG: Tạo nhanh cặp kênh, liên hệ và hội thoại phục vụ các kịch bản phòng Điều hành.
     * INPUT : Mảng ghi đè cấu hình kênh, liên hệ và hội thoại.
     * OUTPUT: array{channel: InboxChannel, contact: InboxContact, conversation: InboxConversation}.
     *
     * @param  array<string, mixed>  $channelOverrides
     * @param  array<string, mixed>  $contactOverrides
     * @param  array<string, mixed>  $conversationOverrides
     * @return array{channel: InboxChannel, contact: InboxContact, conversation: InboxConversation}
     */
    private function seedExecutiveConversation(
        array $channelOverrides = [],
        array $contactOverrides = [],
        array $conversationOverrides = [],
    ): array {
        $platform = $channelOverrides['platform'] ?? InboxPlatform::ZaloPersonal->value;

        $channel = InboxChannel::query()->create(array_merge([
            'code'                => 'exec_wf_' . uniqid(),
            'name'                => 'Zalo Điều Hành',
            'platform'            => $platform,
            'external_channel_id' => 'ext_exec_wf_' . uniqid(),
            'status'              => ChannelStatus::Active->value,
            'default_ai_mode'     => ConversationAiMode::AiAuto->value,
            'settings_json'       => [
                'is_executive_channel' => true,
                'owner_zalo_uids'      => ['owner_uid_1'],
            ],
        ], $channelOverrides));

        $contact = InboxContact::query()->create(array_merge([
            'inbox_channel_id' => $channel->id,
            'platform'         => $platform,
            'external_user_id' => 'uid_' . uniqid(),
            'display_name'     => 'Phòng Sếp',
        ], $contactOverrides));

        $conversation = InboxConversation::query()->create(array_merge([
            'inbox_channel_id'  => $channel->id,
            'inbox_contact_id'  => $contact->id,
            'thread_type'       => 'user',
            'ai_mode'           => ConversationAiMode::AiAuto->value,
            'is_training'       => false,
            'is_executive_room' => true,
            'last_message_at'   => now()->subMinutes(10),
        ], $conversationOverrides));

        return compact('channel', 'contact', 'conversation');
    }

    /**
     * CHỨC NĂNG: Xác nhận `listRooms()` trả hai phòng hợp lệ theo thứ tự mới nhất trước,
     * kèm `admin_user_id` của phòng bật tay và loại bỏ phòng chat riêng của người lạ.
     */
    public function test_list_rooms_returns_eligible_rooms_newest_first_and_excludes_stranger(): void
    {
        /** @var OwnerRoomMessengerContract $messenger */
        $messenger = app(OwnerRoomMessengerContract::class);

        ['conversation' => $olderOwnerDm] = $this->seedExecutiveConversation(
            channelOverrides: ['name' => 'Zalo Chủ Shop'],
            contactOverrides: [
                'external_user_id' => 'owner_uid_1',
                'display_name'     => 'Anh Chủ Xưởng',
            ],
            conversationOverrides: [
                'thread_type'     => 'user',
                'context_json'    => null,
                'last_message_at' => now()->subMinutes(20),
            ],
        );

        ['conversation' => $newerManualGroup] = $this->seedExecutiveConversation(
            channelOverrides: [
                'name'          => 'Zalo Xưởng Chính',
                'settings_json' => ['owner_zalo_uids' => []],
            ],
            contactOverrides: ['display_name' => 'Nhóm Điều Hành Chính'],
            conversationOverrides: [
                'thread_type'     => 'group',
                'context_json'    => ['executive_admin_user_id' => 7],
                'last_message_at' => now()->subMinutes(5),
            ],
        );

        ['conversation' => $strangerDm] = $this->seedExecutiveConversation(
            contactOverrides: [
                'external_user_id' => 'stranger_uid_999',
                'display_name'     => 'Người Lạ Nhắn Nhầm',
            ],
            conversationOverrides: [
                'thread_type'     => 'user',
                'context_json'    => null,
                'last_message_at' => now(),
            ],
        );

        $rooms = $messenger->listRooms();

        $this->assertCount(2, $rooms);
        $this->assertSame([
            [
                'id'            => $newerManualGroup->id,
                'label'         => 'Nhóm Điều Hành Chính',
                'channel_name'  => 'Zalo Xưởng Chính',
                'admin_user_id' => 7,
            ],
            [
                'id'            => $olderOwnerDm->id,
                'label'         => 'Anh Chủ Xưởng',
                'channel_name'  => 'Zalo Chủ Shop',
                'admin_user_id' => null,
            ],
        ], $rooms);
        $this->assertNotContains($strangerDm->id, array_column($rooms, 'id'));
    }

    /**
     * CHỨC NĂNG: Xác nhận `sendToRoom()` gửi đúng phòng cũ hơn được chỉ định
     * (không phải phòng mới nhất), tạo 1 `InboxMessage` đúng `conversation_id` và dispatch job.
     */
    public function test_send_to_room_sends_to_older_selected_room_and_dispatches_job(): void
    {
        Bus::fake([SendOutboundMessageJob::class]);
        Event::fake([ConversationUpdated::class]);

        /** @var OwnerRoomMessengerContract $messenger */
        $messenger = app(OwnerRoomMessengerContract::class);

        ['conversation' => $olderRoom] = $this->seedExecutiveConversation(
            contactOverrides: [
                'external_user_id' => 'owner_uid_1',
                'display_name'     => 'Phòng Báo Cáo Cũ Hơn',
            ],
            conversationOverrides: [
                'thread_type'     => 'user',
                'last_message_at' => now()->subMinutes(30),
            ],
        );

        ['conversation' => $newerRoom] = $this->seedExecutiveConversation(
            contactOverrides: ['display_name' => 'Phòng Mới Nhất'],
            conversationOverrides: [
                'thread_type'     => 'group',
                'context_json'    => ['executive_admin_user_id' => 11],
                'last_message_at' => now()->subMinute(),
            ],
        );

        $reportText = 'Báo cáo doanh thu cuối ngày: 42.500.000đ.';
        $result = $messenger->sendToRoom($olderRoom->id, $reportText);

        $this->assertTrue($result['ok']);
        $this->assertNotNull($result['message_id']);
        $this->assertNull($result['reason']);
        $this->assertNull($result['message']);

        $this->assertSame(1, InboxMessage::query()->count());

        $msg = InboxMessage::query()->findOrFail($result['message_id']);
        $this->assertSame($olderRoom->id, (int) $msg->conversation_id);
        $this->assertSame(MessageDirection::Outbound->value, $msg->direction);
        $this->assertSame(MessageSenderType::AiAuto->value, $msg->sender_type);
        $this->assertSame(MessageType::Text->value, $msg->message_type);
        $this->assertSame($reportText, $msg->content);
        $this->assertSame(MessageDeliveryStatus::Pending->value, $msg->delivery_status);
        $this->assertSame(0, InboxMessage::query()->where('conversation_id', $newerRoom->id)->count());

        Bus::assertDispatched(SendOutboundMessageJob::class, 1);
        Bus::assertDispatched(
            SendOutboundMessageJob::class,
            static fn (SendOutboundMessageJob $job): bool => $job->afterCommit === true,
        );
        Event::assertDispatched(ConversationUpdated::class, static function (ConversationUpdated $event) use ($olderRoom, $msg): bool {
            return (int) $event->conversation->id === (int) $olderRoom->id
                && (int) $event->message?->id === (int) $msg->id
                && $event->reason === 'owner_alert_queued';
        });
    }

    /**
     * CHỨC NĂNG: Xác nhận `sendToRoom()` từ chối phòng người lạ, hội thoại khách thường
     * và ID không tồn tại bằng mã `owner_room_missing`, tuyệt đối không tạo tin nhắn hay chuyển phòng.
     */
    public function test_send_to_room_rejects_stranger_customer_and_nonexistent_room(): void
    {
        Bus::fake([SendOutboundMessageJob::class]);
        Event::fake([ConversationUpdated::class]);

        /** @var OwnerRoomMessengerContract $messenger */
        $messenger = app(OwnerRoomMessengerContract::class);

        // Tạo sẵn một phòng hợp lệ để chắc chắn `sendToRoom()` không tự chuyển sang phòng khác.
        $this->seedExecutiveConversation(
            contactOverrides: [
                'external_user_id' => 'owner_uid_1',
                'display_name'     => 'Phòng Hợp Lệ Khác',
            ],
            conversationOverrides: ['thread_type' => 'user'],
        );

        ['conversation' => $strangerRoom] = $this->seedExecutiveConversation(
            contactOverrides: [
                'external_user_id' => 'stranger_uid_999',
                'display_name'     => 'Người Lạ',
            ],
            conversationOverrides: [
                'thread_type'  => 'user',
                'context_json' => null,
            ],
        );

        ['conversation' => $customerRoom] = $this->seedExecutiveConversation(
            contactOverrides: [
                'external_user_id' => 'customer_uid_123',
                'display_name'     => 'Khách Hàng Thường',
            ],
            conversationOverrides: [
                'is_executive_room' => false,
                'thread_type'       => 'user',
                'context_json'      => null,
            ],
        );

        $expectedMessage = 'Phòng Điều hành đã chọn không còn nhận tin được.';

        foreach ([$strangerRoom->id, $customerRoom->id, 999999] as $invalidRoomId) {
            $result = $messenger->sendToRoom($invalidRoomId, 'Báo cáo nội bộ');

            $this->assertFalse($result['ok']);
            $this->assertNull($result['message_id']);
            $this->assertSame('owner_room_missing', $result['reason']);
            $this->assertSame($expectedMessage, $result['message']);
        }

        $this->assertSame(0, InboxMessage::query()->count());
        Bus::assertNotDispatched(SendOutboundMessageJob::class);
        Event::assertNotDispatched(ConversationUpdated::class);
    }

    /**
     * CHỨC NĂNG: Xác nhận `ExecutiveRoomWorkflowResponder` đã đăng ký dưới key `executive_room`,
     * `sendReply()` trả `auto_sent` khi hợp lệ hoặc `skipped` kèm lý do khi lỗi,
     * `saveDraftForApproval()` trả `draft_not_supported` và `isPausedForHuman()` luôn `false`.
     */
    public function test_executive_room_responder_is_registered_and_handles_workflow_actions(): void
    {
        Bus::fake([SendOutboundMessageJob::class]);
        Event::fake([ConversationUpdated::class]);

        /** @var WorkflowChannelResponderRegistryContract $registry */
        $registry = app(WorkflowChannelResponderRegistryContract::class);
        $responder = $registry->get(ExecutiveRoomWorkflowResponder::CHANNEL_TYPE);

        $this->assertInstanceOf(ExecutiveRoomWorkflowResponder::class, $responder);
        $this->assertSame('executive_room', $responder->channelType());

        ['conversation' => $validRoom] = $this->seedExecutiveConversation(
            contactOverrides: ['display_name' => 'Phòng Nhận Báo Cáo'],
            conversationOverrides: [
                'thread_type'  => 'group',
                'context_json' => ['executive_admin_user_id' => 5],
            ],
        );

        ['conversation' => $strangerRoom] = $this->seedExecutiveConversation(
            contactOverrides: [
                'external_user_id' => 'stranger_uid_888',
                'display_name'     => 'Người Lạ Không Hợp Lệ',
            ],
            conversationOverrides: [
                'thread_type'  => 'user',
                'context_json' => null,
            ],
        );

        $sent = $responder->sendReply(
            $validRoom->id,
            'Báo cáo lịch sáng: 12 đơn hàng mới.',
            [['type' => 'image', 'url' => 'https://example.test/ignored.png']],
            ['source' => 'scheduled_workflow'],
        );

        $this->assertTrue($sent['ok']);
        $this->assertSame('auto_sent', $sent['status']);
        $this->assertNotNull($sent['message_id']);
        $this->assertSame(1, InboxMessage::query()->where('conversation_id', $validRoom->id)->count());
        Bus::assertDispatched(SendOutboundMessageJob::class, 1);

        $skippedInvalid = $responder->sendReply($strangerRoom->id, 'Không gửi phòng lỗi');
        $this->assertSame([
            'ok'     => false,
            'status' => 'skipped',
            'reason' => 'owner_room_missing',
        ], $skippedInvalid);

        $skippedEmpty = $responder->sendReply($validRoom->id, "  \n\t  ");
        $this->assertSame([
            'ok'     => false,
            'status' => 'skipped',
            'reason' => 'empty_message',
        ], $skippedEmpty);

        $draft = $responder->saveDraftForApproval($validRoom->id, 'Nháp báo cáo');
        $this->assertSame([
            'ok'     => false,
            'status' => 'skipped',
            'reason' => 'draft_not_supported',
        ], $draft);

        $responder->escalate($validRoom->id, 'ignored_for_owner_room');

        $this->assertFalse($responder->isPausedForHuman($validRoom->id));
        $this->assertFalse($responder->isPausedForHuman(999999));
        $this->assertSame(1, InboxMessage::query()->count());
    }
}
