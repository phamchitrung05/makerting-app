<?php

namespace Modules\Order\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Ai\Tools\Request as SdkToolRequest;
use Mockery;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\ConversationMessengerContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\OwnerRoomMessengerContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Customer\Models\Customer;
use Modules\Order\Ai\Tools\ListDueDebtsTool;
use Modules\Order\Ai\Tools\SendOrderDebtAlertTool;
use Modules\Order\Contracts\OrderDeliveryWorkflowContract;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Enums\OrderType;
use Modules\Order\Models\Order;
use Modules\Order\Models\OrderDebtAlert;
use Modules\Order\Services\CustomerNotice\OrderNoticeConfig;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test kiểm chứng hai công cụ công nợ
 * (`order.send_debt_alert` và `order.list_due_debts`) đăng ký vào
 * `AgentToolRegistryContract`.
 * =====================================================================
 *
 * CÁC NHÓM KIỂM CHỨNG:
 * - Đăng ký trong `AgentToolRegistryContract`, đúng quyền và `impactLevel`.
 * - Gửi báo nợ khi có `executive_room_id`: gọi `sendToRoom()`, không gọi `send()`/`describeRoom()`, ghi DB, lần hai trả `nothing_due`.
 * - Gửi báo nợ khi không có `executive_room_id`: dùng `describeRoom()` + `send()`.
 * - Chế độ `sandbox_mode` và `shadow_mode`: chỉ trả nội dung xem trước, không gửi, không ghi DB.
 * - Khi `sendToRoom()` thất bại: trả `ok=false` kèm thông báo lỗi tiếng Việt và không ghi DB.
 * - Công cụ `order.list_due_debts`: giữ đơn đã báo (`already_alerted=true`), tổng đúng khi `limit=1`,
 *   loại đơn chưa đủ ngày, không lộ số điện thoại khách, không ghi DB.
 * - Tham số `days` sai (`0`, `400`, `"abc"`): trả `ok=false` cho cả hai công cụ.
 * =====================================================================
 */
class OrderDebtToolsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * =====================================================================
     * CHỨC NĂNG: Đặt lại đồng hồ `Carbon` sau mỗi test để tránh ảnh hưởng test khác.
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Reset `Carbon::setTestNow()`.
     * =====================================================================
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo khách hàng mẫu phục vụ kiểm thử công cụ công nợ.
     * =====================================================================
     * INPUT : string $name, string $phone.
     * OUTPUT: Customer.
     * SIDE EFFECT: Ghi bảng `customers`.
     * =====================================================================
     */
    private function makeCustomer(string $name = 'Anh Nam', string $phone = '0909123456'): Customer
    {
        return Customer::query()->create([
            'name'      => $name,
            'phone'     => $phone,
            'is_active' => true,
        ]);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo đơn hàng mẫu với các thuộc tính tùy chỉnh.
     * =====================================================================
     * INPUT : Customer $customer, array<string, mixed> $attrs.
     * OUTPUT: Order.
     * SIDE EFFECT: Ghi bảng `orders`.
     * =====================================================================
     *
     * @param  array<string, mixed>  $attrs
     */
    private function makeOrder(Customer $customer, array $attrs = []): Order
    {
        return Order::query()->create(array_merge([
            'order_code'      => 'ODR-TOOL-' . strtoupper(uniqid()),
            'customer_id'     => $customer->id,
            'conversation_id' => null,
            'status'          => OrderStatus::Completed->value,
            'payment_status'  => OrderPaymentStatus::Partial->value,
            'order_type'      => OrderType::OneTime->value,
            'shipping_method' => 'express',
            'is_urgent'       => false,
            'subtotal'        => 308000,
            'total_amount'    => 308000,
            'paid_amount'     => 100000,
        ], $attrs));
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Giả lập `OrderDeliveryWorkflowContract` trả ngày giao theo `order_id => ISO 8601`.
     * =====================================================================
     * INPUT : array<int, string> $deliveredAtByOrderId.
     * OUTPUT: void.
     * SIDE EFFECT: Bind mock vào service container.
     * =====================================================================
     *
     * @param  array<int, string>  $deliveredAtByOrderId
     */
    private function mockDeliveryWorkflow(array $deliveredAtByOrderId): void
    {
        $mock = Mockery::mock(OrderDeliveryWorkflowContract::class);
        $mock->shouldReceive('directDeliveredAtByOrderIds')
            ->andReturnUsing(static function (array $orderIds) use ($deliveredAtByOrderId): array {
                $matched = [];
                foreach ($orderIds as $orderId) {
                    $id = (int) $orderId;
                    if (isset($deliveredAtByOrderId[$id])) {
                        $matched[$id] = $deliveredAtByOrderId[$id];
                    }
                }

                return $matched;
            });

        $this->app->instance(OrderDeliveryWorkflowContract::class, $mock);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Giả lập `ConversationMessengerContract::deliveryStatuses()`.
     * =====================================================================
     * INPUT : array<int, array{status: string, error: ?string}> $statusByMessageId.
     * OUTPUT: void.
     * SIDE EFFECT: Bind mock vào service container.
     * =====================================================================
     *
     * @param  array<int, array{status: string, error: ?string}>  $statusByMessageId
     */
    private function mockConversationMessenger(array $statusByMessageId = []): void
    {
        $mock = Mockery::mock(ConversationMessengerContract::class);
        $mock->shouldReceive('deliveryStatuses')
            ->andReturnUsing(static function (array $messageIds) use ($statusByMessageId): array {
                $matched = [];
                foreach ($messageIds as $messageId) {
                    $id = (int) $messageId;
                    if (isset($statusByMessageId[$id])) {
                        $matched[$id] = $statusByMessageId[$id];
                    }
                }

                return $matched;
            });

        $this->app->instance(ConversationMessengerContract::class, $mock);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Dựng ngữ cảnh thực thi AI Agent với biến runtime tùy chỉnh.
     * =====================================================================
     * INPUT : array<string, mixed> $variables.
     * OUTPUT: AgentExecutionContext.
     * SIDE EFFECT: Không có.
     * =====================================================================
     *
     * @param  array<string, mixed>  $variables
     */
    private function makeContext(array $variables = []): AgentExecutionContext
    {
        return new AgentExecutionContext(
            userId: 1,
            channelGroupId: null,
            conversationId: null,
            variables: $variables,
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Gọi một `StudioToolContract` qua adapter SDK và trả chuỗi JSON gốc cùng mảng đã giải mã.
     * =====================================================================
     * INPUT : StudioToolContract $tool, array<string, mixed> $args, array<string, mixed> $variables.
     * OUTPUT: array{raw: string, data: array<string, mixed>}.
     * SIDE EFFECT: Chạy `handle()` của công cụ.
     * =====================================================================
     *
     * @param  array<string, mixed>  $args
     * @param  array<string, mixed>  $variables
     * @return array{raw: string, data: array<string, mixed>}
     */
    private function invokeTool(StudioToolContract $tool, array $args = [], array $variables = []): array
    {
        $raw = (string) $tool
            ->toSdkTool($this->makeContext($variables))
            ->handle(new SdkToolRequest($args));

        $decoded = json_decode($raw, true);
        $this->assertIsArray($decoded, 'Kết quả trả về từ công cụ phải là JSON hợp lệ.');

        return [
            'raw'  => $raw,
            'data' => $decoded,
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm chứng hai công cụ đã đăng ký trong `AgentToolRegistryContract`,
     * khai báo đúng quyền và mức tác động (`impactLevel`).
     * =====================================================================
     */
    public function test_both_debt_tools_are_registered_with_expected_permissions_and_impact_levels(): void
    {
        /** @var AgentToolRegistryContract $registry */
        $registry = app(AgentToolRegistryContract::class);

        $this->assertTrue($registry->has('order.send_debt_alert'));
        $this->assertTrue($registry->has('order.list_due_debts'));

        $sendTool = $registry->get('order.send_debt_alert');
        $this->assertInstanceOf(SendOrderDebtAlertTool::class, $sendTool);
        $this->assertInstanceOf(HasToolMetadataContract::class, $sendTool);
        $this->assertSame('order', $sendTool->module());
        $this->assertSame('Gửi báo nợ cho chủ shop', $sendTool->label());
        $this->assertSame('settings.order_notices.manage', $sendTool->requiredPermission());
        $this->assertSame(HasToolMetadataContract::TYPE_SPECIFIC, $sendTool->toolType());
        $this->assertSame(HasToolMetadataContract::IMPACT_EXTERNAL, $sendTool->impactLevel());

        $listTool = $registry->get('order.list_due_debts');
        $this->assertInstanceOf(ListDueDebtsTool::class, $listTool);
        $this->assertInstanceOf(HasToolMetadataContract::class, $listTool);
        $this->assertSame('order', $listTool->module());
        $this->assertSame('Danh sách đơn nợ quá hạn', $listTool->label());
        $this->assertSame('order.view', $listTool->requiredPermission());
        $this->assertSame(HasToolMetadataContract::TYPE_SPECIFIC, $listTool->toolType());
        $this->assertSame(HasToolMetadataContract::IMPACT_READ, $listTool->impactLevel());
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm chứng gửi báo nợ có `executive_room_id` sẽ gọi `sendToRoom()`
     * đúng ID phòng, không gọi `describeRoom()`/`send()`, ghi DB và lần chạy hai trả `nothing_due`.
     * =====================================================================
     */
    public function test_send_debt_alert_uses_executive_room_id_and_skips_duplicate_on_second_run(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-31 10:00:00', OrderNoticeConfig::TIMEZONE));

        $customer = $this->makeCustomer('Anh Hải', '0909111222');
        $order = $this->makeOrder($customer, [
            'order_code'   => 'ODR-ROOM-01',
            'total_amount' => 350000,
            'paid_amount'  => 100000,
        ]);

        $this->mockDeliveryWorkflow([
            $order->id => '2026-12-25T03:00:00+00:00',
        ]);
        $this->mockConversationMessenger([
            901 => ['status' => 'sent', 'error' => null],
        ]);

        $ownerRoomMock = Mockery::mock(OwnerRoomMessengerContract::class);
        $ownerRoomMock->shouldNotReceive('describeRoom');
        $ownerRoomMock->shouldNotReceive('send');
        $ownerRoomMock->shouldReceive('sendToRoom')
            ->once()
            ->with(42, Mockery::on(static fn (string $text): bool => str_contains($text, 'ODR-ROOM-01')))
            ->andReturn(['ok' => true, 'message_id' => 901, 'reason' => null, 'message' => null]);
        $this->app->instance(OwnerRoomMessengerContract::class, $ownerRoomMock);

        $tool = new SendOrderDebtAlertTool();

        // Lần 1: gửi thành công vào đúng phòng 42 và ghi nhận vào bảng order_debt_alerts
        $first = $this->invokeTool($tool, ['days' => 5], ['executive_room_id' => 42])['data'];

        $this->assertTrue($first['ok']);
        $this->assertTrue($first['sent']);
        $this->assertSame(1, $first['count']);
        $this->assertSame(0, $first['remaining']);
        $this->assertDatabaseHas('order_debt_alerts', [
            'order_id'   => $order->id,
            'message_id' => 901,
        ]);

        // Lần 2: đơn đã được báo nên trả nothing_due và không gọi sendToRoom thêm
        $second = $this->invokeTool($tool, ['days' => 5], ['executive_room_id' => 42])['data'];

        $this->assertTrue($second['ok']);
        $this->assertFalse($second['sent']);
        $this->assertSame('nothing_due', $second['reason']);
        $this->assertSame(0, $second['count']);
        $this->assertSame(0, $second['remaining']);
        $this->assertSame(1, OrderDebtAlert::query()->count());
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm chứng khi không có `executive_room_id` thì dùng `describeRoom()` + `send()`.
     * =====================================================================
     */
    public function test_send_debt_alert_falls_back_to_default_owner_room_when_room_id_absent(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-31 10:00:00', OrderNoticeConfig::TIMEZONE));

        $customer = $this->makeCustomer('Chị Hoa');
        $order = $this->makeOrder($customer, [
            'order_code'   => 'ODR-DEF-01',
            'total_amount' => 500000,
            'paid_amount'  => 200000,
        ]);

        $this->mockDeliveryWorkflow([
            $order->id => '2026-12-24T03:00:00+00:00',
        ]);
        $this->mockConversationMessenger();

        $ownerRoomMock = Mockery::mock(OwnerRoomMessengerContract::class);
        $ownerRoomMock->shouldReceive('describeRoom')
            ->once()
            ->andReturn(['id' => 10, 'label' => 'Phòng Điều hành', 'channel_name' => 'Zalo']);
        $ownerRoomMock->shouldReceive('send')
            ->once()
            ->with(Mockery::on(static fn (string $text): bool => str_contains($text, 'ODR-DEF-01')))
            ->andReturn(['ok' => true, 'message_id' => 902, 'reason' => null, 'message' => null]);
        $ownerRoomMock->shouldNotReceive('sendToRoom');
        $this->app->instance(OwnerRoomMessengerContract::class, $ownerRoomMock);

        $tool = new SendOrderDebtAlertTool();
        $result = $this->invokeTool($tool)['data'];

        $this->assertTrue($result['ok']);
        $this->assertTrue($result['sent']);
        $this->assertSame(1, $result['count']);
        $this->assertSame(0, $result['remaining']);
        $this->assertDatabaseHas('order_debt_alerts', [
            'order_id'   => $order->id,
            'message_id' => 902,
        ]);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm chứng `sandbox_mode=true` và `shadow_mode=true` chỉ trả
     * nội dung xem trước, không gọi gửi tin và không ghi bảng `order_debt_alerts`.
     * =====================================================================
     */
    public function test_send_debt_alert_previews_without_sending_or_writing_db_in_sandbox_and_shadow_modes(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-31 10:00:00', OrderNoticeConfig::TIMEZONE));

        $customer = $this->makeCustomer('Anh Tuấn');
        $order = $this->makeOrder($customer, [
            'order_code'   => 'ODR-PREVIEW-01',
            'total_amount' => 450000,
            'paid_amount'  => 150000,
        ]);

        $this->mockDeliveryWorkflow([
            $order->id => '2026-12-23T03:00:00+00:00',
        ]);
        $this->mockConversationMessenger();

        $ownerRoomMock = Mockery::mock(OwnerRoomMessengerContract::class);
        $ownerRoomMock->shouldNotReceive('describeRoom');
        $ownerRoomMock->shouldNotReceive('send');
        $ownerRoomMock->shouldNotReceive('sendToRoom');
        $this->app->instance(OwnerRoomMessengerContract::class, $ownerRoomMock);

        $tool = new SendOrderDebtAlertTool();

        foreach (['sandbox_mode', 'shadow_mode'] as $modeKey) {
            $result = $this->invokeTool($tool, ['days' => 5], [
                $modeKey            => true,
                'executive_room_id' => 42,
            ])['data'];

            $this->assertTrue($result['ok'], "Thất bại khi kiểm tra {$modeKey}.");
            $this->assertFalse($result['sent']);
            $this->assertTrue($result['preview']);
            $this->assertSame(1, $result['count']);
            $this->assertSame(0, $result['remaining']);
            $this->assertIsString($result['text']);
            $this->assertStringContainsString('ODR-PREVIEW-01', $result['text']);
            $this->assertStringContainsString('300.000đ', $result['text']);
        }

        $this->assertDatabaseCount('order_debt_alerts', 0);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm chứng khi `sendToRoom()` trả thất bại thì công cụ trả `ok=false`
     * kèm thông báo lỗi tiếng Việt và không ghi `order_debt_alerts`.
     * =====================================================================
     */
    public function test_send_debt_alert_returns_error_and_does_not_write_db_when_send_to_room_fails(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-31 10:00:00', OrderNoticeConfig::TIMEZONE));

        $customer = $this->makeCustomer('Anh Khánh');
        $order = $this->makeOrder($customer, [
            'order_code'   => 'ODR-FAIL-01',
            'total_amount' => 250000,
            'paid_amount'  => 50000,
        ]);

        $this->mockDeliveryWorkflow([
            $order->id => '2026-12-22T03:00:00+00:00',
        ]);
        $this->mockConversationMessenger();

        $ownerRoomMock = Mockery::mock(OwnerRoomMessengerContract::class);
        $ownerRoomMock->shouldNotReceive('describeRoom');
        $ownerRoomMock->shouldNotReceive('send');
        $ownerRoomMock->shouldReceive('sendToRoom')
            ->once()
            ->with(77, Mockery::type('string'))
            ->andReturn([
                'ok'         => false,
                'message_id' => null,
                'reason'     => 'zalo_disconnected',
                'message'    => 'Kênh Zalo mất kết nối.',
            ]);
        $this->app->instance(OwnerRoomMessengerContract::class, $ownerRoomMock);

        $tool = new SendOrderDebtAlertTool();
        $result = $this->invokeTool($tool, ['days' => 5], ['executive_room_id' => 77])['data'];

        $this->assertFalse($result['ok']);
        $this->assertFalse($result['sent']);
        $this->assertSame('zalo_disconnected', $result['reason']);
        $this->assertSame('Không gửi được tin báo nợ (lý do: zalo_disconnected)', $result['message']);
        $this->assertDatabaseCount('order_debt_alerts', 0);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm chứng `order.list_due_debts` giữ lại đơn đã báo (`already_alerted=true`),
     * tính tổng đúng trên toàn bộ khi `limit=1`, loại đơn chưa đủ ngày, không lộ SĐT khách
     * và không ghi DB.
     * =====================================================================
     */
    public function test_list_due_debts_returns_accurate_totals_includes_alerted_orders_and_hides_pii(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-31 10:00:00', OrderNoticeConfig::TIMEZONE));

        $customerWithPhone = $this->makeCustomer('Anh Minh', '0987654321');
        $customerBlankName = $this->makeCustomer('   ', '0912345678');

        // Đơn A: cũ nhất (10 ngày), đã báo nợ thành công trước đó
        $orderAlerted = $this->makeOrder($customerWithPhone, [
            'order_code'   => 'ODR-LIST-OLD',
            'total_amount' => 400000,
            'paid_amount'  => 100000,
        ]);

        // Đơn B: quá hạn 6 ngày, chưa báo nợ, tên khách trống -> "Khách lẻ"
        $orderUnalerted = $this->makeOrder($customerBlankName, [
            'order_code'   => 'ODR-LIST-NEW',
            'total_amount' => 250000,
            'paid_amount'  => 100000,
        ]);

        // Đơn C: mới giao 3 ngày (chưa đủ 5 ngày) -> không được xuất hiện
        $orderTooRecent = $this->makeOrder($customerWithPhone, [
            'order_code'   => 'ODR-LIST-RECENT',
            'total_amount' => 500000,
            'paid_amount'  => 0,
        ]);

        OrderDebtAlert::query()->create([
            'order_id'         => $orderAlerted->id,
            'remaining_amount' => 300000,
            'delivered_at'     => Carbon::parse('2026-12-21T03:00:00+00:00'),
            'message_id'       => 701,
            'alerted_at'       => Carbon::parse('2026-12-27T03:00:00+00:00'),
        ]);

        $this->mockDeliveryWorkflow([
            $orderAlerted->id   => '2026-12-21T03:00:00+00:00',
            $orderUnalerted->id => '2026-12-25T03:00:00+00:00',
            $orderTooRecent->id => '2026-12-28T03:00:00+00:00',
        ]);
        $this->mockConversationMessenger([
            701 => ['status' => 'sent', 'error' => null],
        ]);

        $tool = new ListDueDebtsTool();

        // Gọi với limit=1: tổng vẫn tính trên toàn bộ 2 đơn quá hạn (300.000 + 150.000 = 450.000)
        $limited = $this->invokeTool($tool, ['days' => 5, 'limit' => 1]);
        $limitedData = $limited['data'];

        $this->assertTrue($limitedData['ok']);
        $this->assertSame(5, $limitedData['days']);
        $this->assertSame(2, $limitedData['total_orders']);
        $this->assertEquals(450000, $limitedData['total_remaining']);
        $this->assertCount(1, $limitedData['items']);

        $firstItem = $limitedData['items'][0];
        $this->assertSame(
            ['order_code', 'customer_name', 'delivered_at', 'days_since_delivery', 'remaining_amount', 'already_alerted'],
            array_keys($firstItem),
        );
        $this->assertSame('ODR-LIST-OLD', $firstItem['order_code']);
        $this->assertSame('Anh Minh', $firstItem['customer_name']);
        $this->assertSame('2026-12-21', $firstItem['delivered_at']);
        $this->assertSame(10, $firstItem['days_since_delivery']);
        $this->assertEquals(300000, $firstItem['remaining_amount']);
        $this->assertTrue($firstItem['already_alerted']);

        // Không lộ SĐT khách hàng và không chứa đơn chưa đủ ngày
        $this->assertStringNotContainsString('0987654321', $limited['raw']);
        $this->assertStringNotContainsString('0912345678', $limited['raw']);
        $this->assertStringNotContainsString('ODR-LIST-RECENT', $limited['raw']);

        // Gọi với limit=20: thấy đủ 2 đơn, đơn khách trống tên hiển thị "Khách lẻ" và already_alerted=false
        $full = $this->invokeTool($tool, ['days' => 5, 'limit' => 20]);
        $fullData = $full['data'];

        $this->assertCount(2, $fullData['items']);
        $this->assertSame('ODR-LIST-NEW', $fullData['items'][1]['order_code']);
        $this->assertSame('Khách lẻ', $fullData['items'][1]['customer_name']);
        $this->assertSame('2026-12-25', $fullData['items'][1]['delivered_at']);
        $this->assertSame(6, $fullData['items'][1]['days_since_delivery']);
        $this->assertEquals(150000, $fullData['items'][1]['remaining_amount']);
        $this->assertFalse($fullData['items'][1]['already_alerted']);
        $this->assertStringNotContainsString('0987654321', $full['raw']);
        $this->assertStringNotContainsString('0912345678', $full['raw']);
        $this->assertStringNotContainsString('ODR-LIST-RECENT', $full['raw']);

        // Công cụ chỉ đọc nên số bản ghi order_debt_alerts giữ nguyên (= 1 bản ghi tạo ban đầu)
        $this->assertSame(1, OrderDebtAlert::query()->count());
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm chứng cả hai công cụ trả `ok=false` khi `days` sai (`0`, `400`, `"abc"`).
     * =====================================================================
     */
    public function test_both_tools_reject_invalid_days_values(): void
    {
        $ownerRoomMock = Mockery::mock(OwnerRoomMessengerContract::class);
        $ownerRoomMock->shouldNotReceive('describeRoom');
        $ownerRoomMock->shouldNotReceive('send');
        $ownerRoomMock->shouldNotReceive('sendToRoom');
        $this->app->instance(OwnerRoomMessengerContract::class, $ownerRoomMock);

        $tools = [
            new SendOrderDebtAlertTool(),
            new ListDueDebtsTool(),
        ];

        foreach ($tools as $tool) {
            foreach ([0, 400, 'abc'] as $invalidDays) {
                $result = $this->invokeTool($tool, ['days' => $invalidDays])['data'];

                $this->assertFalse($result['ok'], "Tool {$tool->key()} phải từ chối days={$invalidDays}.");
                $this->assertSame('Số ngày phải từ 1 đến 365.', $result['message']);
            }
        }

        $this->assertDatabaseCount('order_debt_alerts', 0);
    }
}
