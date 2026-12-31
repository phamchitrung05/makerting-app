<?php

namespace Modules\OmniInbox\Tests\Feature;

use Mockery;
use Modules\Core\Contracts\ConversationOrderSummaryContract;
use Modules\OmniInbox\Ai\Memory\AgentMemoryAssembler;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Modules\OmniInbox\Services\Orchestrator\ConfirmedOrderSignalResolver;
use Modules\OmniInbox\Services\Orchestrator\TypingIndicatorCoordinator;
use Modules\OmniInbox\Services\Orchestrator\WorkflowDispatchBridge;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử `ConfirmedOrderSignalResolver` và việc truyền
 * cờ `has_confirmed_order` trong `WorkflowDispatchBridge::buildBasePayload()`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - test_resolver_handles_contract_results_errors_and_training_rooms():
 *   kiểm chứng contract trả true/false/ném lỗi, chưa bind contract, phòng Train AI & điều hành.
 * - test_build_base_payload_includes_or_omits_has_confirmed_order_flag():
 *   kiểm chứng `buildBasePayload` qua Reflection có/không có key `has_confirmed_order`.
 * =====================================================================
 */
class ConfirmedOrderSignalResolverTest extends TestCase
{
    /**
     * CHỨC NĂNG: Dựng `WorkflowDispatchBridge` với mock cấu hình và bộ nhớ hội thoại.
     */
    private function makeBridgeForBasePayload(): WorkflowDispatchBridge
    {
        $config = Mockery::mock(OmniInboxConfigService::class);
        $config->shouldReceive('agentPresetKey')->andReturn('omni_inbox.sales_consultant');
        $config->shouldReceive('aiPersonaName')->andReturn('Hoa');

        $memory = Mockery::mock(AgentMemoryAssembler::class);
        $memory->shouldReceive('buildWorkflowCompactContext')->andReturn('[Khách]: Decal xong chưa em?');

        $typing = Mockery::mock(TypingIndicatorCoordinator::class);

        return new WorkflowDispatchBridge($config, $memory, $typing);
    }

    public function test_resolver_handles_contract_results_errors_and_training_rooms(): void
    {
        $resolver = new ConfirmedOrderSignalResolver();

        $customerConv = new InboxConversation([
            'ai_mode'           => ConversationAiMode::AiAuto->value,
            'is_training'       => false,
            'is_executive_room' => false,
        ]);
        $customerConv->id = 301;

        // 1. Contract trả true -> true
        $trueContract = Mockery::mock(ConversationOrderSummaryContract::class);
        $trueContract->shouldReceive('hasRecentConfirmedOrder')->once()->with(301)->andReturn(true);
        $this->app->instance(ConversationOrderSummaryContract::class, $trueContract);
        $this->assertTrue($resolver->hasConfirmedOrder($customerConv));

        // 2. Contract trả false -> false
        $falseContract = Mockery::mock(ConversationOrderSummaryContract::class);
        $falseContract->shouldReceive('hasRecentConfirmedOrder')->once()->with(301)->andReturn(false);
        $this->app->instance(ConversationOrderSummaryContract::class, $falseContract);
        $this->assertFalse($resolver->hasConfirmedOrder($customerConv));

        // 3. Contract ném lỗi -> false an toàn
        $errorContract = Mockery::mock(ConversationOrderSummaryContract::class);
        $errorContract->shouldReceive('hasRecentConfirmedOrder')->once()->with(301)->andThrow(new RuntimeException('Order DB error'));
        $this->app->instance(ConversationOrderSummaryContract::class, $errorContract);
        $this->assertFalse($resolver->hasConfirmedOrder($customerConv));

        // 4. Phòng Train AI -> false mà không gọi contract
        $neverCalledContract = Mockery::mock(ConversationOrderSummaryContract::class);
        $neverCalledContract->shouldNotReceive('hasRecentConfirmedOrder');
        $this->app->instance(ConversationOrderSummaryContract::class, $neverCalledContract);

        $trainingConv = new InboxConversation(['is_training' => true]);
        $trainingConv->id = 302;
        $this->assertFalse($resolver->hasConfirmedOrder($trainingConv));

        // 5. Phòng điều hành -> false mà không gọi contract
        $executiveConv = new InboxConversation(['is_executive_room' => true]);
        $executiveConv->id = 303;
        $this->assertFalse($resolver->hasConfirmedOrder($executiveConv));

        // 6. Chưa bind contract -> false
        unset($this->app[ConversationOrderSummaryContract::class]);
        $this->assertFalse($resolver->hasConfirmedOrder($customerConv));
    }

    public function test_build_base_payload_includes_or_omits_has_confirmed_order_flag(): void
    {
        $bridge = $this->makeBridgeForBasePayload();
        $method = new ReflectionMethod(WorkflowDispatchBridge::class, 'buildBasePayload');

        $channel = new InboxChannel(['name' => 'Malibu Print', 'platform' => 'zalo_personal']);
        $channel->id = 10;

        $conversation = new InboxConversation([
            'ai_mode'           => ConversationAiMode::AiAuto->value,
            'is_training'       => false,
            'is_executive_room' => false,
        ]);
        $conversation->id = 405;

        $inboundMsg = (object) [
            'id'               => 1,
            'direction'        => 'inbound',
            'sender_type'      => MessageSenderType::Customer->value,
            'message_type'     => MessageType::Text->value,
            'content'          => 'decal của mình xong chưa em',
            'attachments_json' => [],
        ];
        $windowBundle = [
            'all'    => collect([$inboundMsg]),
            'unseen' => collect([$inboundMsg]),
        ];

        // Khi có đơn đã xác nhận -> payload có key `has_confirmed_order = true`
        $confirmedContract = Mockery::mock(ConversationOrderSummaryContract::class);
        $confirmedContract->shouldReceive('hasRecentConfirmedOrder')->once()->with(405)->andReturn(true);
        $this->app->instance(ConversationOrderSummaryContract::class, $confirmedContract);

        $withOrderBase = $method->invoke(
            $bridge,
            $channel,
            $conversation,
            $windowBundle,
            null,
            null,
            true,
            null,
            false,
            false,
        );

        $this->assertArrayHasKey('has_confirmed_order', $withOrderBase['payload']);
        $this->assertTrue($withOrderBase['payload']['has_confirmed_order']);

        // Khi chưa có đơn xác nhận -> null bị array_filter loại bỏ khỏi payload
        $noOrderContract = Mockery::mock(ConversationOrderSummaryContract::class);
        $noOrderContract->shouldReceive('hasRecentConfirmedOrder')->once()->with(405)->andReturn(false);
        $this->app->instance(ConversationOrderSummaryContract::class, $noOrderContract);

        $withoutOrderBase = $method->invoke(
            $bridge,
            $channel,
            $conversation,
            $windowBundle,
            null,
            null,
            true,
            null,
            false,
            false,
        );

        $this->assertArrayNotHasKey('has_confirmed_order', $withoutOrderBase['payload']);
    }
}
