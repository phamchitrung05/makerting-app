<?php

namespace Modules\OmniInbox\Tests\Feature;

use Mockery;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\OmniInbox\Ai\Memory\AgentMemoryAssembler;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Modules\OmniInbox\Services\Orchestrator\TypingIndicatorCoordinator;
use Modules\OmniInbox\Services\Orchestrator\WorkflowDispatchBridge;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm chứng cắt lượt tin nhắn mới nhất và chặn Sticker
 * thuần trong `WorkflowDispatchBridge` (kịch bản ô chat OM BISTRO #16).
 * =====================================================================
 */
class WorkflowDispatchBridgeTurnTest extends TestCase
{
    protected function makeBridge(): WorkflowDispatchBridge
    {
        return new WorkflowDispatchBridge(
            Mockery::mock(OmniInboxConfigService::class),
            Mockery::mock(AgentMemoryAssembler::class),
            Mockery::mock(TypingIndicatorCoordinator::class),
        );
    }

    protected function makeMessage(
        int $id,
        string $direction,
        string $senderType,
        string $messageType,
        ?string $content,
        array $attachments = [],
    ): object {
        return (object) [
            'id'               => $id,
            'direction'        => $direction,
            'sender_type'      => $senderType,
            'message_type'     => $messageType,
            'content'          => $content,
            'attachments_json' => $attachments,
        ];
    }

    public function test_sticker_after_ai_reply_does_not_replay_old_inbound_and_skips_live_workflow(): void
    {
        $m1919 = $this->makeMessage(1919, 'inbound', MessageSenderType::Customer->value, MessageType::Text->value, '@Huệ - Malibu Mực in màu xanh rêu nha Huệ ơi. Icon 2 app nhỏ lại xíu nha.');
        $m1920 = $this->makeMessage(1920, 'outbound', MessageSenderType::AiAuto->value, MessageType::Text->value, 'Dạ em ghi nhận mực xanh rêu nha chị.');
        $m1921 = $this->makeMessage(1921, 'inbound', MessageSenderType::Customer->value, MessageType::Sticker->value, '', [
            ['type' => 'sticker', 'url' => 'https://zalo-api.zadn.vn/api/emoticon/sticker/webpc?eid=99111'],
        ]);

        // Dù nhân viên chưa mở xem (`unseen` vẫn chứa cả 1919, 1920, 1921)
        $windowBundle = [
            'all'    => collect([$m1919, $m1920, $m1921]),
            'unseen' => collect([$m1919, $m1920, $m1921]),
        ];

        $bridge = $this->makeBridge();
        $turn = $bridge->collectWorkflowTurnMessages($windowBundle, false);

        $this->assertSame([1921], $turn->pluck('id')->all());
        $this->assertSame('', $bridge->extractLatestCustomerMessageText($windowBundle, false));
        $this->assertFalse($bridge->hasCustomerInboundAttachments($windowBundle, false));
        $this->assertTrue($bridge->isStickerOnlyCustomerTurn($windowBundle, false));

        // Đảm bảo `dispatchLive` bỏ qua êm, KHÔNG gọi sang WorkflowDispatcherContract.
        $dispatcher = Mockery::mock(WorkflowDispatcherContract::class);
        $dispatcher->shouldNotReceive('dispatch');
        $this->app->instance(WorkflowDispatcherContract::class, $dispatcher);

        $channel = new InboxChannel(['name' => 'In Ấn Malibu Print', 'platform' => 'zalo_personal']);
        $channel->id = 20;
        $conversation = new InboxConversation(['ai_mode' => ConversationAiMode::AiAuto->value]);
        $conversation->id = 16;

        $result = $bridge->dispatchLive(
            workflowId: 1,
            channel: $channel,
            conversation: $conversation,
            driver: null,
            windowBundle: $windowBundle,
            writingProfile: null,
            writingSnapshot: null,
            visualStyle: null,
            autoImageAllowed: false,
            actingUserId: 2,
            forceDraftOnly: false,
            replyWindowOpen: true,
            replyWindowReason: null,
        );

        $this->assertSame('skipped', $result['status']);
        $this->assertSame('sticker_only_turn', $result['reason']);
    }

    public function test_followup_text_after_ai_reply_only_takes_new_inbound_messages(): void
    {
        $m1919 = $this->makeMessage(1919, 'inbound', MessageSenderType::Customer->value, MessageType::Text->value, 'Mực in màu xanh rêu');
        $m1920 = $this->makeMessage(1920, 'outbound', MessageSenderType::AiAuto->value, MessageType::Text->value, 'Dạ em ghi nhận');
        $m1921 = $this->makeMessage(1921, 'inbound', MessageSenderType::Customer->value, MessageType::Sticker->value, '', [['type' => 'sticker']]);
        $m1922 = $this->makeMessage(1922, 'outbound', MessageSenderType::AiAuto->value, MessageType::Text->value, 'Dạ em báo chuyên viên');
        $m1923 = $this->makeMessage(1923, 'inbound', MessageSenderType::Customer->value, MessageType::Text->value, 'Chuyên nghiệp thế');

        $windowBundle = [
            'all'    => collect([$m1919, $m1920, $m1921, $m1922, $m1923]),
            'unseen' => collect([$m1919, $m1920, $m1921, $m1922, $m1923]),
        ];

        $bridge = $this->makeBridge();

        $this->assertSame([1923], $bridge->collectWorkflowTurnMessages($windowBundle, false)->pluck('id')->all());
        $this->assertSame('Chuyên nghiệp thế', $bridge->extractLatestCustomerMessageText($windowBundle, false));
        $this->assertFalse($bridge->isStickerOnlyCustomerTurn($windowBundle, false));
    }

    public function test_consecutive_inbound_messages_and_real_images_are_preserved(): void
    {
        $m1 = $this->makeMessage(100, 'outbound', MessageSenderType::AiAuto->value, MessageType::Text->value, 'Chào chị');
        $m2 = $this->makeMessage(101, 'inbound', MessageSenderType::Customer->value, MessageType::Text->value, 'Em đặt 500 ly');
        $m3 = $this->makeMessage(102, 'inbound', MessageSenderType::Customer->value, MessageType::Image->value, '', [
            ['type' => 'image', 'url' => 'https://example.com/logo.png', 'ai_vision_summary' => 'Logo quán trà sữa'],
        ]);

        $windowBundle = [
            'all'    => collect([$m1, $m2, $m3]),
            'unseen' => collect([$m2, $m3]),
        ];

        $bridge = $this->makeBridge();

        $this->assertSame([101, 102], $bridge->collectWorkflowTurnMessages($windowBundle, false)->pluck('id')->all());
        $this->assertTrue($bridge->hasCustomerInboundAttachments($windowBundle, false));
        $this->assertFalse($bridge->isStickerOnlyCustomerTurn($windowBundle, false));
        $this->assertStringContainsString('Em đặt 500 ly', $bridge->extractLatestCustomerMessageText($windowBundle, false));
        $this->assertStringContainsString('Logo quán trà sữa', $bridge->extractLatestCustomerMessageText($windowBundle, false));
    }

    public function test_owner_summon_is_never_blocked_as_sticker_only_turn(): void
    {
        $m1 = $this->makeMessage(201, 'outbound', MessageSenderType::Staff->value, MessageType::Text->value, '@In Ấn Malibu Print báo giá giúp chị');
        $m2 = $this->makeMessage(202, 'inbound', MessageSenderType::Customer->value, MessageType::Sticker->value, '', [['type' => 'sticker']]);

        $windowBundle = [
            'all'    => collect([$m1, $m2]),
            'unseen' => collect([$m2]),
        ];

        $bridge = $this->makeBridge();

        $this->assertFalse($bridge->isStickerOnlyCustomerTurn($windowBundle, true));
        $this->assertSame([201, 202], $bridge->collectWorkflowTurnMessages($windowBundle, true)->pluck('id')->all());
    }
}
