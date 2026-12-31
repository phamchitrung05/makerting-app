<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Modules\Core\Contracts\ConversationMessengerContract;
use Modules\Customer\Models\Customer;
use Modules\Identity\Models\User;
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
use Modules\OmniInbox\Services\ConversationMessengerService;
use RuntimeException;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử `ConversationMessengerService` và binding
 * `ConversationMessengerContract` cho đường gửi tin nhân viên đã duyệt,
 * tra cứu trạng thái gửi và danh sách hội thoại của khách CRM.
 * =====================================================================
 */
class ConversationMessengerServiceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * CHỨC NĂNG: Tạo tài khoản nhân viên mẫu cho bài test.
     * INPUT: không. OUTPUT: User.
     */
    private function makeStaffUser(): User
    {
        return User::query()->create([
            'name'     => 'Nhân viên duyệt đơn',
            'email'    => 'staff-messenger-' . uniqid() . '@example.test',
            'password' => Hash::make('secret123'),
        ]);
    }

    /**
     * CHỨC NĂNG: Tạo nhanh cặp kênh, liên hệ và hội thoại phục vụ các kịch bản kiểm thử.
     * INPUT: cấu hình kênh, liên hệ và hội thoại tùy chọn.
     * OUTPUT: array{channel: InboxChannel, contact: InboxContact, conversation: InboxConversation}.
     *
     * @param  array<string, mixed>  $channelOverrides
     * @param  array<string, mixed>  $contactOverrides
     * @param  array<string, mixed>  $conversationOverrides
     * @return array{channel: InboxChannel, contact: InboxContact, conversation: InboxConversation}
     */
    private function seedConversation(
        array $channelOverrides = [],
        array $contactOverrides = [],
        array $conversationOverrides = [],
    ): array {
        $platform = $channelOverrides['platform'] ?? InboxPlatform::ZaloPersonal->value;

        $channel = InboxChannel::query()->create(array_merge([
            'code'                => 'msg_ch_' . uniqid(),
            'name'                => 'Zalo Xưởng In',
            'platform'            => $platform,
            'external_channel_id' => 'ext_' . uniqid(),
            'status'              => ChannelStatus::Active->value,
            'default_ai_mode'     => ConversationAiMode::AiAuto->value,
        ], $channelOverrides));

        $contact = InboxContact::query()->create(array_merge([
            'inbox_channel_id' => $channel->id,
            'platform'         => $platform,
            'external_user_id' => 'uid_' . uniqid(),
            'display_name'     => 'Khách Hàng Test',
        ], $contactOverrides));

        $conversation = InboxConversation::query()->create(array_merge([
            'inbox_channel_id'      => $channel->id,
            'inbox_contact_id'      => $contact->id,
            'ai_mode'               => ConversationAiMode::AiAuto->value,
            'is_training'           => false,
            'is_executive_room'     => false,
            'unread_count'          => 3,
            'needs_human_attention' => true,
        ], $conversationOverrides));

        return compact('channel', 'contact', 'conversation');
    }

    /**
     * CHỨC NĂNG: Xác nhận container bind `ConversationMessengerContract` sang `ConversationMessengerService`.
     */
    public function test_contract_is_bound_as_singleton_service(): void
    {
        $resolvedA = app(ConversationMessengerContract::class);
        $resolvedB = app(ConversationMessengerContract::class);

        $this->assertInstanceOf(ConversationMessengerService::class, $resolvedA);
        $this->assertSame($resolvedA, $resolvedB);
    }

    /**
     * CHỨC NĂNG: Xác nhận gửi thành công ở cả 3 chế độ AI và khi `ai_paused_until` ở tương lai,
     * đồng thời giữ nguyên nháp AI, `ai_paused_until`, `unread_count`, `needs_human_attention` và watermark đã xem.
     */
    public function test_sends_in_all_ai_modes_and_when_paused_without_mutating_draft_or_attention_state(): void
    {
        Queue::fake();
        Event::fake([ConversationUpdated::class]);

        $staff = $this->makeStaffUser();
        /** @var ConversationMessengerContract $messenger */
        $messenger = app(ConversationMessengerContract::class);

        $futurePause = now()->addMinutes(45)->startOfSecond();
        $initialSeenAt = now()->subMinutes(10)->startOfSecond();

        $cases = [
            'ai_auto' => [
                'ai_mode'         => ConversationAiMode::AiAuto->value,
                'ai_paused_until' => null,
            ],
            'ai_draft' => [
                'ai_mode'         => ConversationAiMode::AiDraft->value,
                'ai_paused_until' => null,
            ],
            'human_takeover' => [
                'ai_mode'         => ConversationAiMode::HumanTakeover->value,
                'ai_paused_until' => null,
            ],
            'paused_in_future' => [
                'ai_mode'         => ConversationAiMode::AiAuto->value,
                'ai_paused_until' => $futurePause,
            ],
        ];

        $expectedPushes = 0;

        foreach ($cases as $label => $overrides) {
            ['conversation' => $conversation] = $this->seedConversation(conversationOverrides: array_merge([
                'unread_count'               => 4,
                'needs_human_attention'      => true,
                'pending_ai_draft_text'      => 'Bản nháp AI đang chờ duyệt',
                'pending_ai_draft_meta_json' => ['source' => 'ai_workflow', 'case' => $label],
                'staff_last_seen_message_id' => 12,
                'staff_last_seen_at'         => $initialSeenAt,
            ], $overrides));

            $result = $messenger->sendStaffApproved(
                conversationId: $conversation->id,
                text: "Đơn hàng #{$label} đã sẵn sàng giao.",
                attachments: [],
                staffUserId: $staff->id,
            );

            $expectedPushes++;

            $this->assertTrue($result['ok'], "Failed for case {$label}");
            $this->assertNotNull($result['message_id']);
            $this->assertNull($result['reason']);
            $this->assertNull($result['message']);

            $msg = InboxMessage::query()->findOrFail($result['message_id']);
            $this->assertSame($conversation->id, (int) $msg->conversation_id);
            $this->assertSame(MessageDirection::Outbound->value, $msg->direction);
            $this->assertSame(MessageSenderType::Staff->value, $msg->sender_type);
            $this->assertSame($staff->id, (int) $msg->sender_user_id);
            $this->assertSame(MessageType::Text->value, $msg->message_type);
            $this->assertSame("Đơn hàng #{$label} đã sẵn sàng giao.", $msg->content);
            $this->assertSame(MessageDeliveryStatus::Pending->value, $msg->delivery_status);
            $this->assertNotNull($msg->sent_at);

            $conversation->refresh();
            $this->assertSame("Đơn hàng #{$label} đã sẵn sàng giao.", $conversation->last_message_preview);
            $this->assertNotNull($conversation->last_message_at);

            // Không đụng ô nháp AI, trạng thái pause, unread, cần nhân viên và dấu kẹp đã xem.
            $this->assertSame('Bản nháp AI đang chờ duyệt', $conversation->pending_ai_draft_text);
            $this->assertSame(['source' => 'ai_workflow', 'case' => $label], $conversation->pending_ai_draft_meta_json);
            $this->assertSame(4, $conversation->unread_count);
            $this->assertTrue($conversation->needs_human_attention);
            $this->assertSame(12, $conversation->staff_last_seen_message_id);
            $this->assertSame($initialSeenAt->toIso8601String(), $conversation->staff_last_seen_at?->toIso8601String());

            if ($overrides['ai_paused_until'] === null) {
                $this->assertNull($conversation->ai_paused_until);
            } else {
                $this->assertSame($futurePause->toIso8601String(), $conversation->ai_paused_until?->toIso8601String());
            }
        }

        Queue::assertPushed(SendOutboundMessageJob::class, $expectedPushes);
        Event::assertDispatched(ConversationUpdated::class, $expectedPushes);
    }

    /**
     * CHỨC NĂNG: Xác nhận gửi kèm hình ảnh (chỉ ảnh và chữ + ảnh) lưu đúng `attachments_json`
     * và bỏ qua lỗi nếu `media_asset_id` không tồn tại.
     */
    public function test_sends_with_image_attachments_and_stores_attachments_json(): void
    {
        Queue::fake();
        Event::fake([ConversationUpdated::class]);

        $staff = $this->makeStaffUser();
        /** @var ConversationMessengerContract $messenger */
        $messenger = app(ConversationMessengerContract::class);
        ['conversation' => $conversation] = $this->seedConversation();

        $attachments = [
            [
                'type'           => 'image',
                'url'            => 'https://cdn.example.test/proof-1.png',
                'media_asset_id' => 999999,
                'name'           => 'proof-1.png',
            ],
        ];

        $onlyImage = $messenger->sendStaffApproved(
            conversationId: $conversation->id,
            text: '   ',
            attachments: $attachments,
            staffUserId: $staff->id,
        );

        $this->assertTrue($onlyImage['ok']);
        $imageMsg = InboxMessage::query()->findOrFail($onlyImage['message_id']);
        $this->assertSame(MessageType::Image->value, $imageMsg->message_type);
        $this->assertNull($imageMsg->content);
        $this->assertSame($attachments, $imageMsg->attachments_json);

        $conversation->refresh();
        $this->assertSame('[Đã gửi hình ảnh]', $conversation->last_message_preview);

        $textAndImage = $messenger->sendStaffApproved(
            conversationId: $conversation->id,
            text: 'Gửi anh/chị ảnh maket duyệt in ạ',
            attachments: $attachments,
            staffUserId: $staff->id,
        );

        $this->assertTrue($textAndImage['ok']);
        $comboMsg = InboxMessage::query()->findOrFail($textAndImage['message_id']);
        $this->assertSame(MessageType::Text->value, $comboMsg->message_type);
        $this->assertSame('Gửi anh/chị ảnh maket duyệt in ạ', $comboMsg->content);
        $this->assertSame($attachments, $comboMsg->attachments_json);

        Queue::assertPushed(SendOutboundMessageJob::class, 2);
    }

    /**
     * CHỨC NĂNG: Xác nhận tất cả các lý do từ chối đều trả `ok=false` kèm thông báo tiếng Việt,
     * không tạo tin nhắn và không đẩy job.
     */
    public function test_rejects_invalid_targets_and_conditions_without_creating_message_or_job(): void
    {
        Queue::fake();
        Event::fake([ConversationUpdated::class]);

        /** @var ConversationMessengerContract $messenger */
        $messenger = app(ConversationMessengerContract::class);

        // 1. Hội thoại không tồn tại.
        $notFound = $messenger->sendStaffApproved(999999, 'Xin chào');
        $this->assertFalse($notFound['ok']);
        $this->assertNull($notFound['message_id']);
        $this->assertSame('conversation_not_found', $notFound['reason']);
        $this->assertNotEmpty($notFound['message']);

        // 2. Phòng nội bộ: phòng train, phòng điều hành và kênh điều hành riêng.
        ['conversation' => $trainingConv] = $this->seedConversation(conversationOverrides: ['is_training' => true]);
        ['conversation' => $execConv] = $this->seedConversation(conversationOverrides: ['is_executive_room' => true]);
        ['conversation' => $execChannelConv] = $this->seedConversation(channelOverrides: [
            'settings_json' => ['is_executive_channel' => true],
        ]);

        foreach ([$trainingConv, $execConv, $execChannelConv] as $room) {
            $res = $messenger->sendStaffApproved($room->id, 'Thông báo đơn');
            $this->assertFalse($res['ok']);
            $this->assertSame('internal_room', $res['reason']);
            $this->assertNotEmpty($res['message']);
        }

        // 3. Kênh không hoạt động.
        ['conversation' => $inactiveConv] = $this->seedConversation(channelOverrides: [
            'status' => ChannelStatus::Disconnected->value,
        ]);
        $inactiveRes = $messenger->sendStaffApproved($inactiveConv->id, 'Thông báo đơn');
        $this->assertFalse($inactiveRes['ok']);
        $this->assertSame('channel_inactive', $inactiveRes['reason']);
        $this->assertNotEmpty($inactiveRes['message']);

        // 4. Tin nhắn trống (không chữ, không ảnh).
        ['conversation' => $validConv] = $this->seedConversation();
        $emptyRes = $messenger->sendStaffApproved($validConv->id, "  \n\t ", []);
        $this->assertFalse($emptyRes['ok']);
        $this->assertSame('empty_message', $emptyRes['reason']);
        $this->assertNotEmpty($emptyRes['message']);

        // 5. Khung trả lời của nền tảng đã đóng (Facebook Messenger quá 24h).
        ['conversation' => $expiredFbConv] = $this->seedConversation(
            channelOverrides: ['platform' => InboxPlatform::FacebookMessenger->value],
            conversationOverrides: ['last_customer_message_at' => now()->subHours(30)],
        );
        $closedWindowRes = $messenger->sendStaffApproved($expiredFbConv->id, 'Đơn của chị đã giao ạ');
        $this->assertFalse($closedWindowRes['ok']);
        $this->assertSame('reply_window_closed', $closedWindowRes['reason']);
        $this->assertStringContainsString('24', (string) $closedWindowRes['message']);

        // Không có tin nhắn, job hay event nào được phát sinh.
        $this->assertSame(0, InboxMessage::query()->count());
        Queue::assertNothingPushed();
        Event::assertNotDispatched(ConversationUpdated::class);
    }

    /**
     * CHỨC NĂNG: Xác nhận khi gọi bên trong transaction bị rollback thì không lưu tin nhắn,
     * không đẩy job và không phát event realtime.
     */
    public function test_does_not_persist_message_or_dispatch_job_when_outer_transaction_rolls_back(): void
    {
        Queue::fake();
        Event::fake([ConversationUpdated::class]);

        $staff = $this->makeStaffUser();
        /** @var ConversationMessengerContract $messenger */
        $messenger = app(ConversationMessengerContract::class);
        ['conversation' => $conversation] = $this->seedConversation();

        try {
            DB::transaction(function () use ($messenger, $conversation, $staff): void {
                $res = $messenger->sendStaffApproved(
                    conversationId: $conversation->id,
                    text: 'Tin này phải bị hủy khi transaction rollback',
                    staffUserId: $staff->id,
                );
                $this->assertTrue($res['ok']);

                $messenger->notifyChanged($conversation->id, 'order_updated');

                throw new RuntimeException('Giả lập lỗi đơn hàng gây rollback');
            });
            $this->fail('Kỳ vọng RuntimeException phải được ném ra.');
        } catch (RuntimeException) {
            // Đúng kỳ vọng rollback.
        }

        $this->assertSame(0, InboxMessage::query()->count());
        Event::assertNotDispatched(ConversationUpdated::class);

        // `Queue::fake()` ghi nhận job ngay cả khi rollback, nên kiểm tra cờ chờ commit của job.
        Queue::assertPushed(SendOutboundMessageJob::class, static fn (SendOutboundMessageJob $job): bool => $job->afterCommit === true);
    }

    /**
     * CHỨC NĂNG: Kiểm tra `notifyChanged` phát event khi hội thoại tồn tại và bỏ qua khi không tồn tại.
     */
    public function test_notify_changed_dispatches_event_only_when_conversation_exists(): void
    {
        Event::fake([ConversationUpdated::class]);

        /** @var ConversationMessengerContract $messenger */
        $messenger = app(ConversationMessengerContract::class);
        ['conversation' => $conversation] = $this->seedConversation();

        $messenger->notifyChanged(999999, 'order_synced');
        Event::assertNotDispatched(ConversationUpdated::class);

        $messenger->notifyChanged($conversation->id, 'order_synced');
        Event::assertDispatched(ConversationUpdated::class, static function (ConversationUpdated $event) use ($conversation): bool {
            return (int) $event->conversation->id === (int) $conversation->id
                && $event->message === null
                && $event->reason === 'order_synced';
        });
    }

    /**
     * CHỨC NĂNG: Kiểm tra `deliveryStatuses` trả mảng rỗng cho đầu vào rỗng và map đúng trạng thái/lỗi.
     */
    public function test_delivery_statuses_returns_status_and_error_for_existing_messages(): void
    {
        /** @var ConversationMessengerContract $messenger */
        $messenger = app(ConversationMessengerContract::class);

        $this->assertSame([], $messenger->deliveryStatuses([]));

        ['conversation' => $conversation] = $this->seedConversation();

        $sentMsg = InboxMessage::query()->create([
            'conversation_id' => $conversation->id,
            'direction'       => MessageDirection::Outbound->value,
            'sender_type'     => MessageSenderType::Staff->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'Đã gửi',
            'delivery_status' => MessageDeliveryStatus::Sent->value,
            'sent_at'         => now(),
        ]);

        $failedMsg = InboxMessage::query()->create([
            'conversation_id' => $conversation->id,
            'direction'       => MessageDirection::Outbound->value,
            'sender_type'     => MessageSenderType::Staff->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'Gửi lỗi',
            'delivery_status' => MessageDeliveryStatus::Failed->value,
            'error_message'   => 'Hết hạn token kênh',
            'sent_at'         => now(),
        ]);

        $statuses = $messenger->deliveryStatuses([$sentMsg->id, $failedMsg->id, 999999]);

        $this->assertSame([
            $sentMsg->id => [
                'status' => MessageDeliveryStatus::Sent->value,
                'error'  => null,
            ],
            $failedMsg->id => [
                'status' => MessageDeliveryStatus::Failed->value,
                'error'  => 'Hết hạn token kênh',
            ],
        ], $statuses);
        $this->assertArrayNotHasKey(999999, $statuses);
    }

    /**
     * CHỨC NĂNG: Kiểm tra `conversationsForCustomer` tách biệt giữa các khách CRM, loại phòng nội bộ,
     * sắp xếp theo `last_message_at` giảm dần và fallback `label` khi tên liên hệ trống.
     */
    public function test_conversations_for_customer_filters_internal_rooms_isolates_customers_and_sorts_desc(): void
    {
        /** @var ConversationMessengerContract $messenger */
        $messenger = app(ConversationMessengerContract::class);

        foreach ([101 => 'Khách A', 202 => 'Khách B'] as $id => $name) {
            Customer::query()->forceCreate(['id' => $id, 'name' => $name, 'phone' => '09000000' . substr((string) $id, 0, 2), 'is_active' => true]);
        }

        $olderAt = now()->subHours(5)->startOfSecond();
        $newerAt = now()->subMinutes(15)->startOfSecond();

        ['conversation' => $c1Older] = $this->seedConversation(
            channelOverrides: ['name' => 'Fanpage Chính', 'platform' => InboxPlatform::FacebookMessenger->value],
            contactOverrides: ['customer_id' => 101, 'display_name' => ''],
            conversationOverrides: ['last_message_at' => $olderAt],
        );

        ['conversation' => $c1Newer] = $this->seedConversation(
            channelOverrides: ['name' => 'Zalo Sale 1', 'platform' => InboxPlatform::ZaloPersonal->value],
            contactOverrides: ['customer_id' => 101, 'display_name' => 'Anh Minh In Ấn'],
            conversationOverrides: ['last_message_at' => $newerAt],
        );

        // Các phòng nội bộ gắn cùng customer_id = 101 phải bị loại bỏ.
        $this->seedConversation(
            contactOverrides: ['customer_id' => 101, 'display_name' => 'Train Room'],
            conversationOverrides: ['is_training' => true, 'last_message_at' => now()],
        );
        $this->seedConversation(
            contactOverrides: ['customer_id' => 101, 'display_name' => 'Exec Room'],
            conversationOverrides: ['is_executive_room' => true, 'last_message_at' => now()],
        );
        $this->seedConversation(
            channelOverrides: ['settings_json' => ['is_executive_channel' => true]],
            contactOverrides: ['customer_id' => 101, 'display_name' => 'Exec Channel'],
            conversationOverrides: ['last_message_at' => now()],
        );

        // Hội thoại của khách khác (customer_id = 202) không được lẫn vào khách 101.
        ['conversation' => $c2Only] = $this->seedConversation(
            channelOverrides: ['name' => 'Zalo Sale 2'],
            contactOverrides: ['customer_id' => 202, 'display_name' => 'Chị Lan'],
            conversationOverrides: ['last_message_at' => now()],
        );

        $list101 = $messenger->conversationsForCustomer(101);
        $this->assertCount(2, $list101);

        $this->assertSame([
            'id'              => $c1Newer->id,
            'label'           => 'Anh Minh In Ấn',
            'platform'        => InboxPlatform::ZaloPersonal->value,
            'channel_name'    => 'Zalo Sale 1',
            'last_message_at' => $newerAt->toIso8601String(),
        ], $list101[0]);

        $this->assertSame([
            'id'              => $c1Older->id,
            'label'           => 'Hội thoại #' . $c1Older->id,
            'platform'        => InboxPlatform::FacebookMessenger->value,
            'channel_name'    => 'Fanpage Chính',
            'last_message_at' => $olderAt->toIso8601String(),
        ], $list101[1]);

        $limited101 = $messenger->conversationsForCustomer(101, 1);
        $this->assertCount(1, $limited101);
        $this->assertSame($c1Newer->id, $limited101[0]['id']);

        $list202 = $messenger->conversationsForCustomer(202);
        $this->assertCount(1, $list202);
        $this->assertSame($c2Only->id, $list202[0]['id']);
        $this->assertSame('Chị Lan', $list202[0]['label']);
    }

    /**
     * CHỨC NĂNG: Kiểm tra `describeConversation` trả đúng cấu trúc chuẩn, fallback `label` và trả `null` khi không tồn tại.
     */
    public function test_describe_conversation_returns_summary_or_null(): void
    {
        /** @var ConversationMessengerContract $messenger */
        $messenger = app(ConversationMessengerContract::class);

        $this->assertNull($messenger->describeConversation(999999));

        $lastAt = now()->subMinutes(5)->startOfSecond();
        ['conversation' => $namedConv] = $this->seedConversation(
            channelOverrides: ['name' => 'Zalo CSKH', 'platform' => InboxPlatform::ZaloPersonal->value],
            contactOverrides: ['display_name' => 'Quán Cà Phê Vui'],
            conversationOverrides: ['last_message_at' => $lastAt],
        );

        $this->assertSame([
            'id'              => $namedConv->id,
            'label'           => 'Quán Cà Phê Vui',
            'platform'        => InboxPlatform::ZaloPersonal->value,
            'channel_name'    => 'Zalo CSKH',
            'last_message_at' => $lastAt->toIso8601String(),
        ], $messenger->describeConversation($namedConv->id));

        ['conversation' => $blankNameConv] = $this->seedConversation(
            channelOverrides: ['name' => 'Zalo CSKH'],
            contactOverrides: ['display_name' => '   '],
            conversationOverrides: ['last_message_at' => null],
        );

        $this->assertSame([
            'id'              => $blankNameConv->id,
            'label'           => 'Hội thoại #' . $blankNameConv->id,
            'platform'        => InboxPlatform::ZaloPersonal->value,
            'channel_name'    => 'Zalo CSKH',
            'last_message_at' => null,
        ], $messenger->describeConversation($blankNameConv->id));
    }

    /**
     * CHỨC NĂNG: Xác nhận `sendAutomatic` gửi thành công khi hội thoại đang `ai_auto`
     * (kể cả khi `needs_human_attention = true` và có tệp ảnh), dùng sender `AiAuto`,
     * không đụng nháp AI/unread/attention/watermark và phát event `ai_auto_queued`.
     */
    public function test_send_automatic_succeeds_in_ai_auto_preserves_state_and_supports_images(): void
    {
        Queue::fake();
        Event::fake([ConversationUpdated::class]);

        /** @var ConversationMessengerContract $messenger */
        $messenger = app(ConversationMessengerContract::class);
        $initialSeenAt = now()->subMinutes(12)->startOfSecond();

        ['conversation' => $conversation] = $this->seedConversation(conversationOverrides: [
            'ai_mode'                    => ConversationAiMode::AiAuto->value,
            'ai_paused_until'            => null,
            'unread_count'               => 5,
            'needs_human_attention'      => true,
            'pending_ai_draft_text'      => 'Nháp AI đang chờ',
            'pending_ai_draft_meta_json' => ['source' => 'workflow'],
            'staff_last_seen_message_id' => 21,
            'staff_last_seen_at'         => $initialSeenAt,
        ]);

        $attachments = [
            [
                'type'           => 'image',
                'url'            => 'https://cdn.example.test/bill-auto.png',
                'media_asset_id' => 888888,
                'name'           => 'bill-auto.png',
            ],
        ];

        $result = $messenger->sendAutomatic(
            conversationId: $conversation->id,
            text: 'Hệ thống thông báo đơn hàng đã hoàn tất in.',
            attachments: $attachments,
        );

        $this->assertSame(['ok', 'message_id', 'reason', 'message', 'retry_at'], array_keys($result));
        $this->assertTrue($result['ok']);
        $this->assertNotNull($result['message_id']);
        $this->assertNull($result['reason']);
        $this->assertNull($result['message']);
        $this->assertNull($result['retry_at']);

        $msg = InboxMessage::query()->findOrFail($result['message_id']);
        $this->assertSame($conversation->id, (int) $msg->conversation_id);
        $this->assertSame(MessageDirection::Outbound->value, $msg->direction);
        $this->assertSame(MessageSenderType::AiAuto->value, $msg->sender_type);
        $this->assertNull($msg->sender_user_id);
        $this->assertSame(MessageType::Text->value, $msg->message_type);
        $this->assertSame('Hệ thống thông báo đơn hàng đã hoàn tất in.', $msg->content);
        $this->assertSame($attachments, $msg->attachments_json);
        $this->assertSame(MessageDeliveryStatus::Pending->value, $msg->delivery_status);
        $this->assertNotNull($msg->sent_at);

        $conversation->refresh();
        $this->assertSame('Hệ thống thông báo đơn hàng đã hoàn tất in.', $conversation->last_message_preview);
        $this->assertNotNull($conversation->last_message_at);
        $this->assertSame('Nháp AI đang chờ', $conversation->pending_ai_draft_text);
        $this->assertSame(['source' => 'workflow'], $conversation->pending_ai_draft_meta_json);
        $this->assertSame(5, $conversation->unread_count);
        $this->assertTrue($conversation->needs_human_attention);
        $this->assertSame(21, $conversation->staff_last_seen_message_id);
        $this->assertSame($initialSeenAt->toIso8601String(), $conversation->staff_last_seen_at?->toIso8601String());
        $this->assertNull($conversation->ai_paused_until);

        // Gửi tự động chỉ có hình ảnh.
        $imageOnly = $messenger->sendAutomatic($conversation->id, '   ', $attachments);
        $this->assertTrue($imageOnly['ok']);
        $this->assertNull($imageOnly['retry_at']);

        $imgMsg = InboxMessage::query()->findOrFail($imageOnly['message_id']);
        $this->assertSame(MessageType::Image->value, $imgMsg->message_type);
        $this->assertNull($imgMsg->content);
        $this->assertSame($attachments, $imgMsg->attachments_json);

        Queue::assertPushed(SendOutboundMessageJob::class, 2);
        Queue::assertPushed(SendOutboundMessageJob::class, static fn (SendOutboundMessageJob $job): bool => $job->afterCommit === true);
        Event::assertDispatched(ConversationUpdated::class, static function (ConversationUpdated $event) use ($conversation, $msg): bool {
            return (int) $event->conversation->id === (int) $conversation->id
                && (int) $event->message?->id === (int) $msg->id
                && $event->reason === 'ai_auto_queued';
        });
    }

    /**
     * CHỨC NĂNG: Xác nhận `sendAutomatic` bị chặn khi `human_takeover` hoặc `ai_draft`,
     * trả đủ 5 key với `retry_at = null`, không tạo tin và không đẩy job.
     */
    public function test_send_automatic_blocks_human_takeover_and_ai_draft_without_creating_message(): void
    {
        Queue::fake();
        Event::fake([ConversationUpdated::class]);

        /** @var ConversationMessengerContract $messenger */
        $messenger = app(ConversationMessengerContract::class);

        ['conversation' => $takeoverConv] = $this->seedConversation(conversationOverrides: [
            'ai_mode' => ConversationAiMode::HumanTakeover->value,
        ]);
        ['conversation' => $draftConv] = $this->seedConversation(conversationOverrides: [
            'ai_mode' => ConversationAiMode::AiDraft->value,
        ]);

        $takeoverRes = $messenger->sendAutomatic($takeoverConv->id, 'Tin tự động');
        $this->assertSame(['ok', 'message_id', 'reason', 'message', 'retry_at'], array_keys($takeoverRes));
        $this->assertFalse($takeoverRes['ok']);
        $this->assertNull($takeoverRes['message_id']);
        $this->assertSame('human_takeover', $takeoverRes['reason']);
        $this->assertNotEmpty($takeoverRes['message']);
        $this->assertNull($takeoverRes['retry_at']);

        $draftRes = $messenger->sendAutomatic($draftConv->id, 'Tin tự động');
        $this->assertSame(['ok', 'message_id', 'reason', 'message', 'retry_at'], array_keys($draftRes));
        $this->assertFalse($draftRes['ok']);
        $this->assertNull($draftRes['message_id']);
        $this->assertSame('ai_draft', $draftRes['reason']);
        $this->assertNotEmpty($draftRes['message']);
        $this->assertNull($draftRes['retry_at']);

        $this->assertSame(0, InboxMessage::query()->count());
        Queue::assertNothingPushed();
        Event::assertNotDispatched(ConversationUpdated::class);
    }

    /**
     * CHỨC NĂNG: Xác nhận `sendAutomatic` trả `staff_active` kèm `retry_at` khi `ai_paused_until` ở tương lai,
     * và cho phép gửi bình thường khi `ai_paused_until` đã ở quá khứ.
     */
    public function test_send_automatic_respects_ai_paused_until_future_vs_past(): void
    {
        Queue::fake();
        Event::fake([ConversationUpdated::class]);

        /** @var ConversationMessengerContract $messenger */
        $messenger = app(ConversationMessengerContract::class);

        $futurePause = now()->addMinutes(25)->startOfSecond();
        ['conversation' => $pausedConv] = $this->seedConversation(conversationOverrides: [
            'ai_mode'         => ConversationAiMode::AiAuto->value,
            'ai_paused_until' => $futurePause,
        ]);

        $blockedRes = $messenger->sendAutomatic($pausedConv->id, 'Tin cần hoãn');
        $this->assertSame(['ok', 'message_id', 'reason', 'message', 'retry_at'], array_keys($blockedRes));
        $this->assertFalse($blockedRes['ok']);
        $this->assertNull($blockedRes['message_id']);
        $this->assertSame('staff_active', $blockedRes['reason']);
        $this->assertNotEmpty($blockedRes['message']);
        $this->assertSame($futurePause->toIso8601String(), $blockedRes['retry_at']);
        $this->assertSame(0, InboxMessage::query()->count());

        $pastPause = now()->subMinutes(5)->startOfSecond();
        ['conversation' => $expiredPauseConv] = $this->seedConversation(conversationOverrides: [
            'ai_mode'         => ConversationAiMode::AiAuto->value,
            'ai_paused_until' => $pastPause,
        ]);

        $sentRes = $messenger->sendAutomatic($expiredPauseConv->id, 'Tin gửi sau khi hết tạm dừng');
        $this->assertTrue($sentRes['ok']);
        $this->assertNotNull($sentRes['message_id']);
        $this->assertNull($sentRes['retry_at']);

        $expiredPauseConv->refresh();
        $this->assertSame($pastPause->toIso8601String(), $expiredPauseConv->ai_paused_until?->toIso8601String());
        Queue::assertPushed(SendOutboundMessageJob::class, 1);
    }

    /**
     * CHỨC NĂNG: Xác nhận `sendAutomatic` từ chối phòng nội bộ, kênh tắt, tin rỗng, hội thoại không tồn tại
     * và khung trả lời đóng mà không tạo tin nhắn hay đẩy job.
     */
    public function test_send_automatic_rejects_internal_room_inactive_channel_empty_message_and_closed_window(): void
    {
        Queue::fake();
        Event::fake([ConversationUpdated::class]);

        /** @var ConversationMessengerContract $messenger */
        $messenger = app(ConversationMessengerContract::class);

        $notFound = $messenger->sendAutomatic(999999, 'Xin chào');
        $this->assertFalse($notFound['ok']);
        $this->assertSame('conversation_not_found', $notFound['reason']);
        $this->assertNull($notFound['retry_at']);

        ['conversation' => $execConv] = $this->seedConversation(conversationOverrides: ['is_executive_room' => true]);
        $internalRes = $messenger->sendAutomatic($execConv->id, 'Tin tự động');
        $this->assertFalse($internalRes['ok']);
        $this->assertSame('internal_room', $internalRes['reason']);
        $this->assertNull($internalRes['retry_at']);

        ['conversation' => $inactiveConv] = $this->seedConversation(channelOverrides: [
            'status' => ChannelStatus::Disconnected->value,
        ]);
        $inactiveRes = $messenger->sendAutomatic($inactiveConv->id, 'Tin tự động');
        $this->assertFalse($inactiveRes['ok']);
        $this->assertSame('channel_inactive', $inactiveRes['reason']);
        $this->assertNull($inactiveRes['retry_at']);

        ['conversation' => $validConv] = $this->seedConversation();
        $emptyRes = $messenger->sendAutomatic($validConv->id, "  \n ", []);
        $this->assertFalse($emptyRes['ok']);
        $this->assertSame('empty_message', $emptyRes['reason']);
        $this->assertNull($emptyRes['retry_at']);

        ['conversation' => $expiredFbConv] = $this->seedConversation(
            channelOverrides: ['platform' => InboxPlatform::FacebookMessenger->value],
            conversationOverrides: ['last_customer_message_at' => now()->subHours(30)],
        );
        $closedWindowRes = $messenger->sendAutomatic($expiredFbConv->id, 'Nhắc giao hàng');
        $this->assertFalse($closedWindowRes['ok']);
        $this->assertSame('reply_window_closed', $closedWindowRes['reason']);
        $this->assertNull($closedWindowRes['retry_at']);

        $this->assertSame(0, InboxMessage::query()->count());
        Queue::assertNothingPushed();
        Event::assertNotDispatched(ConversationUpdated::class);
    }
}
