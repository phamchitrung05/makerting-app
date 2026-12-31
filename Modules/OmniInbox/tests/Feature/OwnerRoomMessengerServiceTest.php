<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Modules\Core\Contracts\OwnerRoomMessengerContract;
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
use Modules\OmniInbox\Services\Executive\OwnerRoomMessengerService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử `OwnerRoomMessengerService` và binding
 * `OwnerRoomMessengerContract` về cơ chế chọn phòng Điều hành an toàn
 * (không gửi nhầm cho người lạ) và luồng gửi tin cảnh báo nội bộ.
 * =====================================================================
 */
class OwnerRoomMessengerServiceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * CHỨC NĂNG: Tạo nhanh cặp kênh, liên hệ và hội thoại phục vụ các kịch bản chọn phòng Điều hành.
     * INPUT: mảng cấu hình ghi đè cho kênh, liên hệ và hội thoại.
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
            'code'                => 'exec_ch_' . uniqid(),
            'name'                => 'Zalo Điều Hành',
            'platform'            => $platform,
            'external_channel_id' => 'ext_exec_' . uniqid(),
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
     * CHỨC NĂNG: Xác nhận container bind `OwnerRoomMessengerContract` sang `OwnerRoomMessengerService` dạng singleton.
     */
    public function test_contract_is_bound_as_singleton_service(): void
    {
        $resolvedA = app(OwnerRoomMessengerContract::class);
        $resolvedB = app(OwnerRoomMessengerContract::class);

        $this->assertInstanceOf(OwnerRoomMessengerService::class, $resolvedA);
        $this->assertSame($resolvedA, $resolvedB);
    }

    /**
     * CHỨC NĂNG: Xác nhận phòng được quản trị viên bật tay (`executive_admin_user_id`) được chọn
     * và fallback label sang `Phòng Điều hành #<id>` khi tên liên hệ trống.
     */
    public function test_selects_manually_enabled_executive_room_and_handles_blank_label(): void
    {
        /** @var OwnerRoomMessengerContract $messenger */
        $messenger = app(OwnerRoomMessengerContract::class);

        ['conversation' => $namedRoom] = $this->seedExecutiveConversation(
            channelOverrides: [
                'name'          => 'Zalo Xưởng Chính',
                'settings_json' => ['owner_zalo_uids' => []],
            ],
            contactOverrides: ['display_name' => 'Nhóm Quản Trị Xưởng'],
            conversationOverrides: [
                'thread_type'     => 'group',
                'context_json'    => ['executive_admin_user_id' => 7],
                'last_message_at' => now()->subMinutes(5),
            ],
        );

        $this->assertSame([
            'id'           => $namedRoom->id,
            'label'        => 'Nhóm Quản Trị Xưởng',
            'channel_name' => 'Zalo Xưởng Chính',
        ], $messenger->describeRoom());

        ['conversation' => $blankLabelRoom] = $this->seedExecutiveConversation(
            channelOverrides: ['name' => 'Zalo Dự Phòng'],
            contactOverrides: ['display_name' => '   '],
            conversationOverrides: [
                'thread_type'     => 'group',
                'context_json'    => ['executive_admin_user_id' => 9],
                'last_message_at' => now(),
            ],
        );

        $this->assertSame([
            'id'           => $blankLabelRoom->id,
            'label'        => 'Phòng Điều hành #' . $blankLabelRoom->id,
            'channel_name' => 'Zalo Dự Phòng',
        ], $messenger->describeRoom());
    }

    /**
     * CHỨC NĂNG: Xác nhận nhóm ở kênh Điều hành có ít nhất một tin nhắn của chủ shop
     * (`platform_payload_json->sender_uid` thuộc `owner_zalo_uids`) được chọn.
     */
    public function test_selects_group_room_with_owner_message(): void
    {
        /** @var OwnerRoomMessengerContract $messenger */
        $messenger = app(OwnerRoomMessengerContract::class);

        ['conversation' => $groupRoom] = $this->seedExecutiveConversation(
            channelOverrides: [
                'name'          => 'Kênh Sếp',
                'settings_json' => [
                    'is_executive_channel' => true,
                    'owner_zalo_uids'      => ['owner_uid_1', 'owner_uid_2'],
                ],
            ],
            contactOverrides: ['display_name' => 'Nhóm Báo Cáo Công Nợ'],
            conversationOverrides: [
                'thread_type'  => 'group',
                'context_json' => null,
            ],
        );

        InboxMessage::query()->create([
            'conversation_id'       => $groupRoom->id,
            'direction'             => MessageDirection::Inbound->value,
            'sender_type'           => MessageSenderType::Customer->value,
            'message_type'          => MessageType::Text->value,
            'content'               => 'Báo cáo doanh thu hôm nay đi em',
            'platform_payload_json' => ['sender_uid' => 'owner_uid_2'],
            'delivery_status'       => MessageDeliveryStatus::Sent->value,
            'sent_at'               => now(),
        ]);

        $this->assertSame([
            'id'           => $groupRoom->id,
            'label'        => 'Nhóm Báo Cáo Công Nợ',
            'channel_name' => 'Kênh Sếp',
        ], $messenger->describeRoom());
    }

    /**
     * CHỨC NĂNG: Xác nhận người lạ nhắn riêng ở kênh Điều hành (dù có `is_executive_room = true`)
     * TUYỆT ĐỐI không được chọn, còn chính chủ shop nhắn riêng thì được chọn.
     */
    public function test_rejects_stranger_direct_message_on_executive_channel(): void
    {
        /** @var OwnerRoomMessengerContract $messenger */
        $messenger = app(OwnerRoomMessengerContract::class);

        $this->seedExecutiveConversation(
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

        $this->assertNull($messenger->describeRoom());

        ['conversation' => $ownerDm] = $this->seedExecutiveConversation(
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

        $room = $messenger->describeRoom();
        $this->assertNotNull($room);
        $this->assertSame($ownerDm->id, $room['id']);
        $this->assertSame('Anh Chủ Xưởng', $room['label']);
    }

    /**
     * CHỨC NĂNG: Xác nhận nhóm không có tin nhắn nào của chủ shop không được chọn.
     */
    public function test_rejects_group_without_any_owner_message(): void
    {
        /** @var OwnerRoomMessengerContract $messenger */
        $messenger = app(OwnerRoomMessengerContract::class);

        ['conversation' => $emptyGroup] = $this->seedExecutiveConversation(
            contactOverrides: ['display_name' => 'Nhóm Chưa Có Tin'],
            conversationOverrides: ['thread_type' => 'group', 'context_json' => null],
        );

        ['conversation' => $strangerGroup] = $this->seedExecutiveConversation(
            contactOverrides: ['display_name' => 'Nhóm Chỉ Có Người Lạ'],
            conversationOverrides: ['thread_type' => 'group', 'context_json' => null],
        );

        InboxMessage::query()->create([
            'conversation_id'       => $strangerGroup->id,
            'direction'             => MessageDirection::Inbound->value,
            'sender_type'           => MessageSenderType::Customer->value,
            'message_type'          => MessageType::Text->value,
            'content'               => 'Xin chào nhóm',
            'platform_payload_json' => ['sender_uid' => 'stranger_uid_1'],
            'delivery_status'       => MessageDeliveryStatus::Sent->value,
            'sent_at'               => now(),
        ]);

        $this->assertNotNull($emptyGroup->id);
        $this->assertNull($messenger->describeRoom());
    }

    /**
     * CHỨC NĂNG: Xác nhận phòng thuộc kênh đã tắt hoặc bị đánh dấu `is_training` không được chọn.
     */
    public function test_rejects_inactive_channel_and_training_room(): void
    {
        /** @var OwnerRoomMessengerContract $messenger */
        $messenger = app(OwnerRoomMessengerContract::class);

        $this->seedExecutiveConversation(
            channelOverrides: ['status' => ChannelStatus::Disconnected->value],
            contactOverrides: ['external_user_id' => 'owner_uid_1'],
            conversationOverrides: [
                'thread_type'  => 'user',
                'context_json' => ['executive_admin_user_id' => 1],
            ],
        );

        $this->seedExecutiveConversation(
            contactOverrides: ['external_user_id' => 'owner_uid_1'],
            conversationOverrides: [
                'thread_type'  => 'user',
                'is_training'  => true,
                'context_json' => ['executive_admin_user_id' => 1],
            ],
        );

        $this->assertNull($messenger->describeRoom());
    }

    /**
     * CHỨC NĂNG: Xác nhận khi có nhiều phòng hợp lệ thì luôn chọn phòng có `last_message_at` mới nhất.
     */
    public function test_picks_most_recent_eligible_room_among_multiple_candidates(): void
    {
        /** @var OwnerRoomMessengerContract $messenger */
        $messenger = app(OwnerRoomMessengerContract::class);

        $this->seedExecutiveConversation(
            contactOverrides: ['external_user_id' => 'owner_uid_1', 'display_name' => 'Phòng Cũ'],
            conversationOverrides: [
                'thread_type'     => 'user',
                'last_message_at' => now()->subHours(3),
            ],
        );

        ['conversation' => $newestEligible] = $this->seedExecutiveConversation(
            contactOverrides: ['display_name' => 'Phòng Bật Tay Mới Nhất'],
            conversationOverrides: [
                'thread_type'     => 'group',
                'context_json'    => ['executive_admin_user_id' => 5],
                'last_message_at' => now()->subMinutes(5),
            ],
        );

        // Phòng người lạ có thời gian mới hơn vẫn phải bị bỏ qua.
        $this->seedExecutiveConversation(
            contactOverrides: ['external_user_id' => 'stranger_newer', 'display_name' => 'Khách Lạ Mới Nhắn'],
            conversationOverrides: [
                'thread_type'     => 'user',
                'last_message_at' => now(),
            ],
        );

        $room = $messenger->describeRoom();
        $this->assertNotNull($room);
        $this->assertSame($newestEligible->id, $room['id']);
        $this->assertSame('Phòng Bật Tay Mới Nhất', $room['label']);
    }

    /**
     * CHỨC NĂNG: Xác nhận `send()` ghi đúng bản ghi `inbox_messages`, cập nhật preview/thời gian cuối,
     * dispatch `SendOutboundMessageJob` và `ConversationUpdated` với reason `owner_alert_queued`.
     */
    public function test_send_creates_outbound_ai_auto_message_and_dispatches_job_and_event(): void
    {
        Queue::fake();
        Event::fake([ConversationUpdated::class]);

        /** @var OwnerRoomMessengerContract $messenger */
        $messenger = app(OwnerRoomMessengerContract::class);

        ['conversation' => $room] = $this->seedExecutiveConversation(
            contactOverrides: ['external_user_id' => 'owner_uid_1', 'display_name' => 'Sếp Tổng'],
            conversationOverrides: ['thread_type' => 'user'],
        );

        $alertText = 'Cảnh báo công nợ: Khách Công ty ABC còn nợ 15.000.000đ quá hạn 7 ngày.';
        $result = $messenger->send($alertText);

        $this->assertTrue($result['ok']);
        $this->assertNotNull($result['message_id']);
        $this->assertNull($result['reason']);
        $this->assertNull($result['message']);

        $msg = InboxMessage::query()->findOrFail($result['message_id']);
        $this->assertSame($room->id, (int) $msg->conversation_id);
        $this->assertSame(MessageDirection::Outbound->value, $msg->direction);
        $this->assertSame(MessageSenderType::AiAuto->value, $msg->sender_type);
        $this->assertNull($msg->sender_user_id);
        $this->assertSame(MessageType::Text->value, $msg->message_type);
        $this->assertSame($alertText, $msg->content);
        $this->assertSame(MessageDeliveryStatus::Pending->value, $msg->delivery_status);
        $this->assertNotNull($msg->sent_at);

        $room->refresh();
        $this->assertSame($alertText, $room->last_message_preview);
        $this->assertNotNull($room->last_message_at);

        Queue::assertPushed(SendOutboundMessageJob::class, 1);
        Queue::assertPushed(
            SendOutboundMessageJob::class,
            static fn (SendOutboundMessageJob $job): bool => $job->afterCommit === true,
        );

        Event::assertDispatched(ConversationUpdated::class, static function (ConversationUpdated $event) use ($room, $msg): bool {
            return (int) $event->conversation->id === (int) $room->id
                && (int) $event->message?->id === (int) $msg->id
                && $event->reason === 'owner_alert_queued';
        });
    }

    /**
     * CHỨC NĂNG: Xác nhận `send()` trả `ok=false` khi không có phòng Điều hành, nội dung rỗng
     * hoặc khung trả lời của nền tảng đã đóng, đồng thời không tạo tin hay đẩy job.
     */
    public function test_send_returns_failure_when_room_missing_empty_text_or_reply_window_closed(): void
    {
        Queue::fake();
        Event::fake([ConversationUpdated::class]);

        /** @var OwnerRoomMessengerContract $messenger */
        $messenger = app(OwnerRoomMessengerContract::class);

        // 1. Nội dung rỗng.
        $emptyRes = $messenger->send("  \n\t  ");
        $this->assertFalse($emptyRes['ok']);
        $this->assertNull($emptyRes['message_id']);
        $this->assertSame('empty_message', $emptyRes['reason']);
        $this->assertNotEmpty($emptyRes['message']);

        // 2. Chưa có phòng Điều hành hợp lệ.
        $missingRes = $messenger->send('Báo cáo công nợ sáng nay');
        $this->assertFalse($missingRes['ok']);
        $this->assertNull($missingRes['message_id']);
        $this->assertSame('owner_room_missing', $missingRes['reason']);
        $this->assertSame('Chưa có phòng Điều hành để nhận tin.', $missingRes['message']);

        // 3. Phòng Điều hành thuộc nền tảng Facebook Messenger đã quá khung 24h.
        $this->seedExecutiveConversation(
            channelOverrides: ['platform' => InboxPlatform::FacebookMessenger->value],
            contactOverrides: ['external_user_id' => 'owner_uid_1'],
            conversationOverrides: [
                'thread_type'              => 'user',
                'context_json'             => ['executive_admin_user_id' => 1],
                'last_customer_message_at' => now()->subHours(30),
            ],
        );

        $closedRes = $messenger->send('Báo cáo công nợ qua Messenger');
        $this->assertFalse($closedRes['ok']);
        $this->assertNull($closedRes['message_id']);
        $this->assertSame('reply_window_closed', $closedRes['reason']);
        $this->assertNotEmpty($closedRes['message']);

        $this->assertSame(0, InboxMessage::query()->count());
        Queue::assertNothingPushed();
        Event::assertNotDispatched(ConversationUpdated::class);
    }
}
