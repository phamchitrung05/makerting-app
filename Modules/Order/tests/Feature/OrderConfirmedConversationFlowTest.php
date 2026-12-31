<?php

namespace Modules\Order\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Services\AiWorkflowService;
use Modules\Core\Contracts\ConversationOrderSummaryContract;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Identity\Models\User;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderSource;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Models\Order;
use Modules\Order\Services\OrderService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test cả chuỗi thật (không giả lập dispatcher):
 * xác nhận đơn nháp → phiên tư vấn đóng → khách hỏi đơn cũ không mở phiên
 * → khách đặt thêm thì mở phiên mới.
 * =====================================================================
 */
class OrderConfirmedConversationFlowTest extends TestCase
{
    use RefreshDatabase;

    private const CONVERSATION_ID = 901;

    /** CHỨC NĂNG: Tạo và xuất bản quy trình lọc theo tín hiệu mua hàng, dừng ở bước chờ duyệt. */
    private function publishWorkflow(): AiWorkflow
    {
        $user = User::query()->create([
            'name'     => 'Order Flow Tester',
            'email'    => 'order-flow-' . uniqid() . '@example.test',
            'password' => Hash::make('secret123'),
        ]);
        $service = app(AiWorkflowService::class);
        $workflow = $service->create([
            'code'         => 'wf_order_flow',
            'name'         => 'Workflow tư vấn',
            'module_scope' => 'omni_inbox',
            'trigger_type' => 'inbox_message',
            'graph_json'   => [
                'nodes' => [
                    ['id' => 't1', 'type' => 'trigger', 'data' => [
                        'trigger_type'      => 'inbox_message',
                        'entry_mode'        => 'buying_signal',
                        'ai_entry_fallback' => false,
                    ]],
                    ['id' => 'a1', 'type' => 'handoff_escalate', 'data' => [
                        'mode'             => 'approval',
                        'approval_message' => 'Đã tiếp nhận: {{ message }}',
                    ]],
                ],
                'edges' => [['id' => 'e1', 'source' => 't1', 'sourceHandle' => 'out', 'target' => 'a1']],
            ],
        ], $user->id);
        $service->publish($workflow, $user->id);

        return $workflow->fresh();
    }

    /**
     * CHỨC NĂNG: Gửi một tin của khách vào quy trình, cờ đơn xác nhận đọc từ contract thật.
     *
     * @return array<string, mixed>
     */
    private function customerSays(AiWorkflow $workflow, string $text): array
    {
        return app(WorkflowDispatcherContract::class)->dispatch(new WorkflowDispatchInputDto(
            triggerType: WorkflowDispatchInputDto::TRIGGER_INBOX_MESSAGE,
            correlationType: 'inbox_conversation',
            correlationId: self::CONVERSATION_ID,
            workflowId: $workflow->id,
            messageText: $text,
            payload: [
                'has_confirmed_order' => app(ConversationOrderSummaryContract::class)
                    ->hasRecentConfirmedOrder(self::CONVERSATION_ID),
            ],
        ));
    }

    /** CHỨC NĂNG: Kiểm tra trọn chuỗi từ lúc tư vấn, xác nhận đơn đến khi khách quay lại đặt thêm. */
    public function test_confirming_draft_closes_session_and_only_additional_order_reopens_it(): void
    {
        $workflow = $this->publishWorkflow();
        $order = Order::query()->create([
            'order_code'      => 'ODR-FLOW-001',
            'conversation_id' => self::CONVERSATION_ID,
            'source'          => OrderSource::AiAgent->value,
            'status'          => OrderStatus::Draft->value,
            'payment_status'  => OrderPaymentStatus::Unpaid->value,
            'subtotal'        => 100000,
            'total_amount'    => 100000,
        ]);

        // Đơn còn nháp thì từ khóa mua hàng vẫn mở phiên như trước.
        $opened = $this->customerSays($workflow, 'báo giá decal giúp chị');
        $this->assertSame(WorkflowRunStatus::WaitingApproval->value, $opened['status']);

        app(OrderService::class)->updateStatus($order, ['status' => OrderStatus::Pending->value]);

        $dispatcher = app(WorkflowDispatcherContract::class);
        $this->assertFalse($dispatcher->hasActiveRun('inbox_conversation', self::CONVERSATION_ID));
        $closedRun = AiWorkflowRun::query()->findOrFail($opened['run_id']);
        $this->assertSame(WorkflowRunStatus::Cancelled->value, $closedRun->status);
        $this->assertNull($closedRun->timeout_at);
        $this->assertStringContainsString('ODR-FLOW-001', (string) $closedRun->last_error);

        // Hỏi đơn cũ có dính từ khóa "decal": không mở phiên mới.
        $asked = $this->customerSays($workflow, 'decal của mình xong chưa em');
        $this->assertSame('declined_entry_guard', $asked['status']);
        $this->assertSame(1, AiWorkflowRun::query()->count());

        // Khách muốn đặt thêm: phiên mới mở bình thường.
        $additional = $this->customerSays($workflow, 'chị đặt thêm 500 tem decal nữa nha');
        $this->assertSame(WorkflowRunStatus::WaitingApproval->value, $additional['status']);
        $this->assertNotSame($opened['run_id'], $additional['run_id']);
    }

    /** CHỨC NĂNG: Đơn đã hủy, đơn nháp hoặc đơn quá 30 ngày không chặn khách mở phiên mới. */
    public function test_only_recent_confirmed_orders_block_reopening(): void
    {
        $summary = app(ConversationOrderSummaryContract::class);
        $order = Order::query()->create([
            'order_code'      => 'ODR-FLOW-002',
            'conversation_id' => self::CONVERSATION_ID,
            'status'          => OrderStatus::Draft->value,
            'payment_status'  => OrderPaymentStatus::Unpaid->value,
            'subtotal'        => 0,
            'total_amount'    => 0,
        ]);

        foreach (['draft' => false, 'cancelled' => false, 'pending' => true, 'processing' => true, 'completed' => true] as $status => $expected) {
            Order::query()->whereKey($order->id)->update(['status' => $status]);
            $this->assertSame($expected, $summary->hasRecentConfirmedOrder(self::CONVERSATION_ID), $status);
        }

        $this->assertFalse($summary->hasRecentConfirmedOrder(self::CONVERSATION_ID + 1));
        Order::query()->whereKey($order->id)->toBase()->update(['updated_at' => now()->subDays(31)]);
        $this->assertFalse($summary->hasRecentConfirmedOrder(self::CONVERSATION_ID));
    }
}
