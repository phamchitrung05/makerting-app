<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\OmniInbox\Ai\Memory\ConversationWindowMemory;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\Orchestrator\AiReplyPostProcessor;
use Tests\TestCase;

class PriceListAttachmentDedupGuardTest extends TestCase
{
    use RefreshDatabase;

    private function seedConversation(): InboxConversation
    {
        $channel = InboxChannel::query()->create([
            'name'     => 'Zalo Test',
            'platform' => 'zalo_personal',
            'code'     => 'zalo-test-' . uniqid(),
            'status'   => 'active',
        ]);

        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => 'zalo_personal',
            'external_user_id' => 'u-' . uniqid(),
            'display_name'     => 'Khách Test',
        ]);

        return InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'thread_type'      => 'group',
            'status'           => 'open',
            'ai_mode'          => 'ai_auto',
        ]);
    }

    public function test_allows_first_price_list_blocks_duplicate_allows_explicit_resend_and_never_blocks_order_quote(): void
    {
        $conv = $this->seedConversation();
        $postProcessor = app(AiReplyPostProcessor::class);

        $libraryAtts = [
            [
                'type'           => 'image',
                'media_asset_id' => 53,
                'name'           => 'Bảng giá In Decal theo tờ A3',
                'folder'         => 'Ảnh Báo Giá',
                'url'            => 'https://example.test/53.jpg',
                'source_tool'    => 'media.attach_library_image',
            ],
            [
                'type'           => 'image',
                'media_asset_id' => 52,
                'name'           => 'Bảng giá Decal Tròn / Vuông',
                'folder'         => 'Ảnh Báo Giá',
                'url'            => 'https://example.test/52.jpg',
                'source_tool'    => 'media.attach_library_image',
            ],
        ];

        $m1 = InboxMessage::query()->create([
            'conversation_id' => $conv->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'Mình cần in tem báo giá giúp mình',
            'sent_at'         => now(),
        ]);

        // 1. Lượt đầu: cho phép gửi đủ 2 ảnh bảng giá.
        $firstPass = $postProcessor->filterDuplicatePriceListAttachments($libraryAtts, $conv, ['all' => collect([$m1])]);
        $this->assertCount(2, $firstPass);

        // Ghi nhận AI đã gửi 2 ảnh bảng giá đó ở lượt 1.
        $out1 = InboxMessage::query()->create([
            'conversation_id'  => $conv->id,
            'direction'        => MessageDirection::Outbound->value,
            'sender_type'      => MessageSenderType::AiAuto->value,
            'message_type'     => MessageType::Image->value,
            'content'          => 'Dạ em gửi bảng giá ạ',
            'attachments_json' => $libraryAtts,
            'sent_at'          => now(),
        ]);

        // Kiểm tra ConversationWindowMemory hiển thị rõ ID & tên ảnh thư viện đã gửi.
        $summary = app(ConversationWindowMemory::class)->summarizeAttachments($out1);
        $this->assertStringContainsString('#53 "Bảng giá In Decal theo tờ A3"', $summary);
        $this->assertStringContainsString('#52 "Bảng giá Decal Tròn / Vuông"', $summary);

        // 2. Lượt 2: khách gửi kích thước (không yêu cầu gửi lại) -> chặn trùng cả 2 ảnh.
        $m2 = InboxMessage::query()->create([
            'conversation_id' => $conv->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'Rộng 12cm, elip 4cm',
            'sent_at'         => now(),
        ]);
        $secondPass = $postProcessor->filterDuplicatePriceListAttachments($libraryAtts, $conv, ['all' => collect([$m1, $out1, $m2])]);
        $this->assertSame([], $secondPass);

        // 3. Ảnh Đơn Đặt Hàng (`order.render_quote_image`) vẫn KHÔNG bị chặn.
        $orderQuoteAtt = [[
            'type'        => 'image',
            'name'        => 'Phiếu đơn đặt hàng ODR-001',
            'folder'      => 'Ảnh Đơn Đặt Hàng',
            'url'         => 'https://example.test/quote.png',
            'source_tool' => 'order.render_quote_image',
        ]];
        $orderPass = $postProcessor->filterDuplicatePriceListAttachments($orderQuoteAtt, $conv, ['all' => collect([$m1, $out1, $m2])]);
        $this->assertCount(1, $orderPass);

        // 4. Khi khách nhắn rõ yêu cầu gửi lại -> cho phép gửi lại.
        $m3 = InboxMessage::query()->create([
            'conversation_id' => $conv->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'Chị gửi lại bảng giá giúp mình với, bị trôi mất rồi',
            'sent_at'         => now(),
        ]);
        $resendPass = $postProcessor->filterDuplicatePriceListAttachments($libraryAtts, $conv, ['all' => collect([$m1, $out1, $m2, $m3])]);
        $this->assertCount(2, $resendPass);

        // 5. Khi Chủ shop @tag ra lệnh gửi bảng giá combo trong nhóm (`outbound/staff`) -> PHẢI cho phép gửi lại!
        $ownerCmd = InboxMessage::query()->create([
            'conversation_id' => $conv->id,
            'direction'       => MessageDirection::Outbound->value,
            'sender_type'     => MessageSenderType::Staff->value,
            'message_type'    => MessageType::Text->value,
            'content'         => '@Hoa - Malibu Print gửi bảng giá combo tem nhãn',
            'sent_at'         => now(),
        ]);
        $ownerResendPass = $postProcessor->filterDuplicatePriceListAttachments($libraryAtts, $conv, ['all' => collect([$m1, $out1, $m2, $ownerCmd])]);
        $this->assertCount(2, $ownerResendPass);
    }

    public function test_prior_rendered_order_document_does_not_block_first_library_price_list(): void
    {
        $conv = $this->seedConversation();
        $postProcessor = app(AiReplyPostProcessor::class);

        $renderedOrderMsg = InboxMessage::query()->create([
            'conversation_id'  => $conv->id,
            'direction'        => MessageDirection::Outbound->value,
            'sender_type'      => MessageSenderType::AiAuto->value,
            'message_type'     => MessageType::Text->value,
            'content'          => 'Dạ em đã lên đơn nháp ODR-271226-003 ạ',
            'attachments_json' => [[
                'type'              => 'image',
                'media_asset_id'    => 91,
                'folder'            => 'Ảnh Đơn Đặt Hàng',
                'url'               => 'https://example.test/91.png',
                'source_tool'       => 'order.render_quote_image',
                'ai_vision_summary' => 'Ảnh là phiếu báo giá của Malibu Print, mã #ODR-271226-003.',
            ]],
            'sent_at'          => now(),
        ]);

        $custMsg = InboxMessage::query()->create([
            'conversation_id' => $conv->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'Cho mình xem bảng giá tem tròn nhé',
            'sent_at'         => now(),
        ]);

        $libraryAtts = [[
            'type'           => 'image',
            'media_asset_id' => 52,
            'name'           => 'Bảng giá Decal Tròn / Vuông',
            'folder'         => 'Ảnh Báo Giá',
            'url'            => 'https://example.test/52.jpg',
            'source_tool'    => 'media.attach_library_image',
        ]];

        $filtered = $postProcessor->filterDuplicatePriceListAttachments($libraryAtts, $conv, ['all' => collect([$renderedOrderMsg, $custMsg])]);
        $this->assertCount(1, $filtered);
    }

    public function test_blocks_ai_price_list_when_owner_already_sent_price_list_image_via_zalo(): void
    {
        $conv = $this->seedConversation();
        $postProcessor = app(AiReplyPostProcessor::class);

        $ownerOut = InboxMessage::query()->create([
            'conversation_id'  => $conv->id,
            'direction'        => MessageDirection::Outbound->value,
            'sender_type'      => MessageSenderType::Staff->value,
            'message_type'     => MessageType::Image->value,
            'content'          => null,
            'attachments_json' => [[
                'type'              => 'image',
                'url'               => 'https://zalo-cdn.example/owner-price-list.jpg',
                'ai_vision_summary' => 'Ảnh bảng giá in decal nhựa sữa theo tờ A3 của Malibu Print.',
            ]],
            'sent_at'          => now(),
        ]);

        $custMsg = InboxMessage::query()->create([
            'conversation_id' => $conv->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'Mình muốn làm cỡ 5x5cm',
            'sent_at'         => now(),
        ]);

        $libraryAtts = [[
            'type'           => 'image',
            'media_asset_id' => 53,
            'name'           => 'Bảng giá In Decal theo tờ A3',
            'folder'         => 'Ảnh Bảng Giá',
            'url'            => 'https://example.test/53.jpg',
            'source_tool'    => 'media.attach_library_image',
        ]];

        $filtered = $postProcessor->filterDuplicatePriceListAttachments($libraryAtts, $conv, ['all' => collect([$ownerOut, $custMsg])]);
        $this->assertSame([], $filtered);
    }

    /**
     * @return array<string, mixed>
     */
    private function libraryAtt(int $id, string $name): array
    {
        return [
            'type'           => 'image',
            'media_asset_id' => $id,
            'name'           => $name,
            'folder'         => 'Ảnh Báo Giá',
            'url'            => "https://example.test/{$id}.jpg",
            'source_tool'    => 'media.attach_library_image',
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $attachments
     * @param  array<string, mixed>  $overrides
     */
    private function seedOutbound(InboxConversation $conv, array $attachments, array $overrides = []): InboxMessage
    {
        return InboxMessage::query()->create(array_merge([
            'conversation_id'  => $conv->id,
            'direction'        => MessageDirection::Outbound->value,
            'sender_type'      => MessageSenderType::AiAuto->value,
            'message_type'     => MessageType::Image->value,
            'attachments_json' => $attachments,
            'delivery_status'  => MessageDeliveryStatus::Sent->value,
            'sent_at'          => now(),
        ], $overrides));
    }

    public function test_only_blocks_the_exact_library_image_already_sent(): void
    {
        $conv = $this->seedConversation();
        $a3 = $this->libraryAtt(53, 'Bảng giá In Decal theo tờ A3');
        $combo = $this->libraryAtt(52, 'Bảng giá Decal Tròn / Vuông');
        $nameCard = $this->libraryAtt(60, 'BẢNG GIÁ NAMECARD - THẺ TÍCH ĐIỂM');
        $this->seedOutbound($conv, [$a3]);

        $filtered = app(AiReplyPostProcessor::class)
            ->filterDuplicatePriceListAttachments([$a3, $combo, $nameCard], $conv);

        $this->assertSame([52, 60], array_column($filtered, 'media_asset_id'));
    }

    public function test_owner_sent_label_price_list_does_not_block_name_card(): void
    {
        $conv = $this->seedConversation();
        $a3 = $this->libraryAtt(53, 'Bảng giá In Decal theo tờ A3');
        $nameCard = $this->libraryAtt(60, 'BẢNG GIÁ NAMECARD - THẺ TÍCH ĐIỂM');
        $this->seedOutbound($conv, [[
            'type'              => 'image',
            'url'               => 'https://zalo-cdn.example/owner-price-list.jpg',
            'ai_vision_summary' => 'Ảnh bảng giá in decal nhựa sữa theo tờ A3 của Malibu Print.',
        ]], ['sender_type' => MessageSenderType::Staff->value]);

        $filtered = app(AiReplyPostProcessor::class)
            ->filterDuplicatePriceListAttachments([$a3, $nameCard], $conv);

        $this->assertSame([60], array_column($filtered, 'media_asset_id'));
    }

    public function test_allows_resend_when_previous_one_is_old_or_failed(): void
    {
        $a3 = $this->libraryAtt(53, 'Bảng giá In Decal theo tờ A3');

        $oldConv = $this->seedConversation();
        $this->seedOutbound($oldConv, [$a3], ['sent_at' => now()->subHours(49)]);
        $this->assertCount(1, app(AiReplyPostProcessor::class)->filterDuplicatePriceListAttachments([$a3], $oldConv));

        $recentConv = $this->seedConversation();
        $this->seedOutbound($recentConv, [$a3], ['sent_at' => now()->subHours(47)]);
        $this->assertSame([], app(AiReplyPostProcessor::class)->filterDuplicatePriceListAttachments([$a3], $recentConv));

        $failedConv = $this->seedConversation();
        $this->seedOutbound($failedConv, [$a3], ['delivery_status' => MessageDeliveryStatus::Failed->value]);
        $this->assertCount(1, app(AiReplyPostProcessor::class)->filterDuplicatePriceListAttachments([$a3], $failedConv));
    }

    public function test_library_image_that_is_not_a_price_list_is_never_blocked(): void
    {
        $conv = $this->seedConversation();
        $sample = array_merge($this->libraryAtt(70, 'Mẫu tem hũ yến'), ['folder' => 'Ảnh Mẫu Sản Phẩm']);
        $this->seedOutbound($conv, [$sample]);

        $filtered = app(AiReplyPostProcessor::class)->filterDuplicatePriceListAttachments([$sample], $conv);

        $this->assertCount(1, $filtered);
    }
}
