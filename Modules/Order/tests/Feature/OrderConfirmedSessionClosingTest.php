<?php

namespace Modules\Order\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Mockery;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\Customer\Models\Customer;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Events\OrderCompleted;
use Modules\Order\Models\Order;
use Modules\Order\Services\OrderService;
use RuntimeException;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test kiểm chứng luồng đóng phiên AI Workflow tư vấn
 * khi đơn nháp (`draft`) được xác nhận sang `pending`/`processing`/`completed`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - makeCustomer() / makeOrder(): tạo dữ liệu khách hàng và đơn hàng mẫu phục vụ test.
 * - 6 test case kiểm chứng: draft→pending, draft→processing/completed kèm `OrderCompleted`,
 *   các chuyển trạng thái không đóng phiên, đơn không có `conversation_id`,
 *   lỗi `cancelActiveRuns` không làm hỏng xác nhận đơn, và rollback giao dịch ngoài.
 * =====================================================================
 */
class OrderConfirmedSessionClosingTest extends TestCase
{
    use RefreshDatabase;

    /**
     * CHỨC NĂNG: Tạo khách hàng mẫu phục vụ các test chuyển trạng thái đơn hàng.
     */
    private function makeCustomer(string $phone = '0909000001'): Customer
    {
        return Customer::query()->create([
            'name'      => 'Khách Xác Nhận Đơn',
            'phone'     => $phone,
            'is_active' => true,
        ]);
    }

    /**
     * CHỨC NĂNG: Tạo bản ghi `Order` mẫu trực tiếp trong DB theo thuộc tính truyền vào.
     *
     * @param  array<string, mixed>  $attrs
     */
    private function makeOrder(Customer $customer, array $attrs = []): Order
    {
        return Order::query()->create(array_merge([
            'order_code'      => 'ODR-TEST-'.uniqid(),
            'customer_id'     => $customer->id,
            'conversation_id' => null,
            'status'          => OrderStatus::Draft->value,
            'payment_status'  => OrderPaymentStatus::Unpaid->value,
            'is_urgent'       => false,
            'subtotal'        => 100000,
            'total_amount'    => 100000,
        ], $attrs));
    }

    /**
     * CHỨC NĂNG: Xác minh `draft → pending` có `conversation_id` hủy đúng 1 lần `inbox_conversation` và 1 lần `order_draft`.
     */
    public function test_draft_to_pending_with_conversation_cancels_inbox_conversation_and_order_draft(): void
    {
        $customer = $this->makeCustomer();
        $order = $this->makeOrder($customer, [
            'order_code'      => 'ODR-CONF-001',
            'status'          => OrderStatus::Draft->value,
            'conversation_id' => 42,
        ]);

        $dispatcher = Mockery::mock(WorkflowDispatcherContract::class);
        $dispatcher->shouldReceive('cancelActiveRuns')
            ->once()
            ->with(
                'inbox_conversation',
                42,
                Mockery::on(fn (?string $reason): bool => is_string($reason) && str_contains($reason, 'ODR-CONF-001')),
            )
            ->andReturn(1);
        $dispatcher->shouldReceive('cancelActiveRuns')
            ->once()
            ->with(
                'order_draft',
                $order->id,
                Mockery::on(fn (?string $reason): bool => is_string($reason) && str_contains($reason, 'ODR-CONF-001')),
            )
            ->andReturn(1);

        $this->app->instance(WorkflowDispatcherContract::class, $dispatcher);

        $updated = (new OrderService())->updateStatus($order, [
            'status' => OrderStatus::Pending->value,
        ]);

        $this->assertSame(OrderStatus::Pending->value, (string) $updated->status);
    }

    /**
     * CHỨC NĂNG: Xác minh `draft → processing` và `draft → completed` đều đóng phiên,
     * đồng thời `draft → completed` vẫn phát `OrderCompleted` đúng 1 lần.
     */
    public function test_draft_to_processing_and_completed_close_sessions_and_dispatch_order_completed(): void
    {
        $customer = $this->makeCustomer('0909000002');
        $processingOrder = $this->makeOrder($customer, [
            'order_code'      => 'ODR-PROC-001',
            'status'          => OrderStatus::Draft->value,
            'conversation_id' => 101,
        ]);
        $completedOrder = $this->makeOrder($customer, [
            'order_code'      => 'ODR-COMP-001',
            'status'          => OrderStatus::Draft->value,
            'conversation_id' => 102,
        ]);

        $dispatcher = Mockery::mock(WorkflowDispatcherContract::class);
        $dispatcher->shouldReceive('cancelActiveRuns')
            ->once()
            ->with(
                'inbox_conversation',
                101,
                Mockery::on(fn (?string $reason): bool => is_string($reason) && str_contains($reason, 'ODR-PROC-001')),
            )
            ->andReturn(1);
        $dispatcher->shouldReceive('cancelActiveRuns')
            ->once()
            ->with(
                'order_draft',
                $processingOrder->id,
                Mockery::on(fn (?string $reason): bool => is_string($reason) && str_contains($reason, 'ODR-PROC-001')),
            )
            ->andReturn(1);
        $dispatcher->shouldReceive('cancelActiveRuns')
            ->once()
            ->with(
                'inbox_conversation',
                102,
                Mockery::on(fn (?string $reason): bool => is_string($reason) && str_contains($reason, 'ODR-COMP-001')),
            )
            ->andReturn(1);
        $dispatcher->shouldReceive('cancelActiveRuns')
            ->once()
            ->with(
                'order_draft',
                $completedOrder->id,
                Mockery::on(fn (?string $reason): bool => is_string($reason) && str_contains($reason, 'ODR-COMP-001')),
            )
            ->andReturn(1);

        $this->app->instance(WorkflowDispatcherContract::class, $dispatcher);
        Event::fake([OrderCompleted::class]);

        $service = app(OrderService::class);
        $updatedProcessing = $service->updateStatus($processingOrder, [
            'status' => OrderStatus::Processing->value,
        ]);
        $updatedCompleted = $service->updateStatus($completedOrder, [
            'status' => OrderStatus::Completed->value,
        ]);

        $this->assertSame(OrderStatus::Processing->value, (string) $updatedProcessing->status);
        $this->assertSame(OrderStatus::Completed->value, (string) $updatedCompleted->status);

        Event::assertDispatchedTimes(OrderCompleted::class, 1);
        Event::assertDispatched(
            OrderCompleted::class,
            fn (OrderCompleted $event): bool => $event->orderId === $completedOrder->id
                && $event->orderCode === 'ODR-COMP-001',
        );
    }

    /**
     * CHỨC NĂNG: Xác minh `pending → processing`, sửa đơn nháp giữ nguyên `draft`, và `draft → cancelled` không hủy phiên.
     */
    public function test_non_confirmation_transitions_do_not_cancel_sessions(): void
    {
        $customer = $this->makeCustomer('0909000003');
        $pendingOrder = $this->makeOrder($customer, [
            'order_code'      => 'ODR-PEND-001',
            'status'          => OrderStatus::Pending->value,
            'conversation_id' => 201,
        ]);
        $draftEditOrder = $this->makeOrder($customer, [
            'order_code'      => 'ODR-DRAFT-EDIT-001',
            'status'          => OrderStatus::Draft->value,
            'conversation_id' => 202,
        ]);
        $draftCancelOrder = $this->makeOrder($customer, [
            'order_code'      => 'ODR-DRAFT-CANCEL-001',
            'status'          => OrderStatus::Draft->value,
            'conversation_id' => 203,
        ]);

        $dispatcher = Mockery::mock(WorkflowDispatcherContract::class);
        $dispatcher->shouldNotReceive('cancelActiveRuns');
        $this->app->instance(WorkflowDispatcherContract::class, $dispatcher);

        $service = app(OrderService::class);

        $resPending = $service->updateStatus($pendingOrder, [
            'status' => OrderStatus::Processing->value,
        ]);
        $resDraftEdit = $service->update($draftEditOrder, [
            'status' => OrderStatus::Draft->value,
            'note'   => 'Chỉnh sửa đơn nháp chưa xác nhận',
        ]);
        $resDraftCancel = $service->updateStatus($draftCancelOrder, [
            'status' => OrderStatus::Cancelled->value,
        ]);

        $this->assertSame(OrderStatus::Processing->value, (string) $resPending->status);
        $this->assertSame(OrderStatus::Draft->value, (string) $resDraftEdit->status);
        $this->assertSame(OrderStatus::Cancelled->value, (string) $resDraftCancel->status);
    }

    /**
     * CHỨC NĂNG: Xác minh đơn nháp không có `conversation_id` chỉ gọi hủy `order_draft`.
     */
    public function test_draft_confirmed_without_conversation_id_only_cancels_order_draft(): void
    {
        $customer = $this->makeCustomer('0909000004');
        $order = $this->makeOrder($customer, [
            'order_code'      => 'ODR-NOCONV-001',
            'status'          => OrderStatus::Draft->value,
            'conversation_id' => null,
        ]);

        $dispatcher = Mockery::mock(WorkflowDispatcherContract::class);
        $dispatcher->shouldReceive('cancelActiveRuns')
            ->once()
            ->with(
                'order_draft',
                $order->id,
                Mockery::on(fn (?string $reason): bool => is_string($reason) && str_contains($reason, 'ODR-NOCONV-001')),
            )
            ->andReturn(1);

        $this->app->instance(WorkflowDispatcherContract::class, $dispatcher);

        $updated = app(OrderService::class)->updateStatus($order, [
            'status' => OrderStatus::Pending->value,
        ]);

        $this->assertSame(OrderStatus::Pending->value, (string) $updated->status);
    }

    /**
     * CHỨC NĂNG: Xác minh `cancelActiveRuns` ném lỗi không làm hỏng việc xác nhận đơn
     * và lệnh hủy thứ hai vẫn chạy khi lệnh đầu gặp lỗi.
     */
    public function test_cancel_active_runs_failure_does_not_break_order_confirmation(): void
    {
        $customer = $this->makeCustomer('0909000005');
        $order = $this->makeOrder($customer, [
            'order_code'      => 'ODR-ERR-001',
            'status'          => OrderStatus::Draft->value,
            'conversation_id' => 55,
        ]);

        $dispatcher = Mockery::mock(WorkflowDispatcherContract::class);
        $dispatcher->shouldReceive('cancelActiveRuns')
            ->once()
            ->with('inbox_conversation', 55, Mockery::type('string'))
            ->andThrow(new RuntimeException('Lỗi đóng phiên hội thoại'));
        $dispatcher->shouldReceive('cancelActiveRuns')
            ->once()
            ->with('order_draft', $order->id, Mockery::type('string'))
            ->andThrow(new RuntimeException('Lỗi đóng phiên đơn nháp'));

        $this->app->instance(WorkflowDispatcherContract::class, $dispatcher);

        $updated = app(OrderService::class)->updateStatus($order, [
            'status' => OrderStatus::Pending->value,
        ]);

        $this->assertSame(OrderStatus::Pending->value, (string) $updated->status);
        $this->assertSame(OrderStatus::Pending->value, (string) $order->fresh()->status);
    }

    /**
     * CHỨC NĂNG: Xác minh khi `update` nằm trong `DB::transaction` bao ngoài bị rollback thì không gọi hủy phiên.
     */
    public function test_outer_transaction_rollback_does_not_cancel_sessions(): void
    {
        $customer = $this->makeCustomer('0909000006');
        $order = $this->makeOrder($customer, [
            'order_code'      => 'ODR-ROLLBACK-001',
            'status'          => OrderStatus::Draft->value,
            'conversation_id' => 99,
        ]);

        $dispatcher = Mockery::mock(WorkflowDispatcherContract::class);
        $dispatcher->shouldNotReceive('cancelActiveRuns');
        $this->app->instance(WorkflowDispatcherContract::class, $dispatcher);

        $service = app(OrderService::class);

        try {
            DB::transaction(function () use ($service, $order): void {
                $service->updateStatus($order, [
                    'status' => OrderStatus::Pending->value,
                ]);
                throw new RuntimeException('Cố ý rollback giao dịch ngoài');
            });
        } catch (RuntimeException) {
            // Bỏ qua ngoại lệ cố ý dùng để kích hoạt rollback giao dịch bao ngoài.
        }

        $this->assertSame(OrderStatus::Draft->value, (string) $order->fresh()->status);
    }
}
