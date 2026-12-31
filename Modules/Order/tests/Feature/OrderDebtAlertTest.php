<?php

namespace Modules\Order\Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Mockery;
use Modules\Core\Contracts\ConversationMessengerContract;
use Modules\Core\Contracts\OwnerRoomMessengerContract;
use Modules\Customer\Models\Customer;
use Modules\Identity\Models\User;
use Modules\Order\Contracts\OrderDeliveryWorkflowContract;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Enums\OrderType;
use Modules\Order\Models\Order;
use Modules\Order\Models\OrderDebtAlert;
use Modules\Order\Services\CustomerNotice\OrderNoticeConfig;
use Modules\Order\Services\DebtAlert\OrderDebtAlertService;
use Modules\Order\Settings\OrderNoticeSettings;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test kiểm chứng toàn bộ luồng báo nợ chủ shop
 * sau giao hàng (`OrderDebtAlertService`, command `order:send-debt-alert`,
 * API `debt-alerts/status` và lịch chạy 10:00 giờ Việt Nam).
 * =====================================================================
 *
 * CÁC NHÓM KIỂM CHỨNG:
 * - Điều kiện đủ 5 ngày / chưa đủ 4 ngày, đơn tại xưởng không có `conversation_id`.
 * - Loại trừ đơn đã trả đủ, đã hủy, hoàn tiền, ký gửi, đã xóa mềm, chưa giao.
 * - Nội dung tin từng dòng, làm sạch xuống dòng tên khách, "Khách lẻ", giờ VN, tổng tiền.
 * - Chống báo trùng lần hai; báo lại khi lần trước gửi thật bị `failed`.
 * - Gộp tối đa 20 đơn mỗi tin (25 đơn -> 20 đơn + dòng "Còn 5 đơn nữa", hôm sau báo 5 đơn).
 * - Không ghi DB khi `send()` trả `ok=false`, không có phòng Điều hành, hoặc cài đặt đang tắt.
 * - Endpoint `GET /api/v1/admin/order/debt-alerts/status` kèm phân quyền 403.
 * - Lịch chạy định kỳ `order:send-debt-alert` lúc 10:00 múi giờ `Asia/Ho_Chi_Minh`.
 * =====================================================================
 */
class OrderDebtAlertTest extends TestCase
{
    use RefreshDatabase;

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo quyền trên guard `admin` trước mỗi test.
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Tạo các bản ghi quyền cần thiết trong bảng `permissions`.
     * =====================================================================
     */
    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'settings.order_notices.view',
            'order.view',
            'order.manage',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
        }
    }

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
     * CHỨC NĂNG: Tạo user quản trị kèm danh sách quyền chỉ định.
     * =====================================================================
     * INPUT : list<string> $permissions.
     * OUTPUT: User.
     * SIDE EFFECT: Ghi bảng `users` và gắn quyền Spatie.
     * =====================================================================
     *
     * @param  list<string>  $permissions
     */
    private function makeAdmin(array $permissions = []): User
    {
        $user = User::query()->create([
            'name'      => 'Debt Alert Admin',
            'email'     => 'debt-alert-' . uniqid() . '@example.com',
            'password'  => Hash::make('password123'),
            'is_active' => true,
        ]);

        if ($permissions !== []) {
            $user->givePermissionTo($permissions);
        }

        return $user;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo khách hàng mẫu phục vụ kiểm thử báo nợ.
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
     * CHỨC NĂNG: Tạo đơn hàng mẫu với thuộc tính tùy chỉnh.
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
            'order_code'      => 'ODR-DBT-' . strtoupper(uniqid()),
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
     * CHỨC NĂNG: Giả lập `OrderDeliveryWorkflowContract` trả thời điểm giao theo map `order_id => ISO 8601`.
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
     * CHỨC NĂNG: Kiểm chứng đơn đủ 5 ngày (kể cả không có `conversation_id`) thì báo,
     * đơn 4 ngày và các đơn đã trả đủ / hủy / hoàn tiền / ký gửi / đã xóa / chưa giao thì bỏ qua.
     * =====================================================================
     */
    public function test_filters_eligible_orders_and_excludes_ineligible_cases(): void
    {
        $nowVn = Carbon::parse('2026-12-31 10:00:00', OrderNoticeConfig::TIMEZONE);
        Carbon::setTestNow($nowVn);

        $customer = $this->makeCustomer('Anh Minh');

        // Đủ đúng 5 ngày, đơn tại xưởng (conversation_id = null) -> PHẢI báo
        $dueExactly5Days = $this->makeOrder($customer, [
            'order_code'      => 'ODR-DUE-5D',
            'conversation_id' => null,
            'total_amount'    => 500000,
            'paid_amount'     => 200000,
        ]);

        // Mới giao 4 ngày -> CHƯA báo
        $delivered4Days = $this->makeOrder($customer, [
            'order_code'   => 'ODR-4D',
            'total_amount' => 500000,
            'paid_amount'  => 0,
        ]);

        // Đã trả đủ -> KHÔNG báo
        $fullyPaid = $this->makeOrder($customer, [
            'order_code'     => 'ODR-PAID',
            'payment_status' => OrderPaymentStatus::Paid->value,
            'total_amount'   => 500000,
            'paid_amount'    => 500000,
        ]);

        // Đã hủy -> KHÔNG báo
        $cancelled = $this->makeOrder($customer, [
            'order_code'   => 'ODR-CANCEL',
            'status'       => OrderStatus::Cancelled->value,
            'total_amount' => 500000,
            'paid_amount'  => 0,
        ]);

        // Hoàn tiền -> KHÔNG báo
        $refunded = $this->makeOrder($customer, [
            'order_code'     => 'ODR-REFUND',
            'payment_status' => OrderPaymentStatus::Refunded->value,
            'total_amount'   => 500000,
            'paid_amount'    => 0,
        ]);

        // Đơn ký gửi -> KHÔNG báo
        $consignment = $this->makeOrder($customer, [
            'order_code'   => 'ODR-CONSIGN',
            'order_type'   => OrderType::Consignment->value,
            'total_amount' => 500000,
            'paid_amount'  => 0,
        ]);

        // Đã xóa mềm -> KHÔNG báo
        $deleted = $this->makeOrder($customer, [
            'order_code'   => 'ODR-DEL',
            'total_amount' => 500000,
            'paid_amount'  => 0,
        ]);
        $deleted->delete();

        // Chưa giao (không có key trong delivery map) -> KHÔNG báo
        $this->makeOrder($customer, [
            'order_code'   => 'ODR-NOT-DELIVERED',
            'total_amount' => 500000,
            'paid_amount'  => 0,
        ]);

        $this->mockDeliveryWorkflow([
            $dueExactly5Days->id => $nowVn->copy()->subDays(5)->toIso8601String(),
            $delivered4Days->id  => $nowVn->copy()->subDays(4)->toIso8601String(),
            $fullyPaid->id       => $nowVn->copy()->subDays(10)->toIso8601String(),
            $cancelled->id       => $nowVn->copy()->subDays(10)->toIso8601String(),
            $refunded->id        => $nowVn->copy()->subDays(10)->toIso8601String(),
            $consignment->id     => $nowVn->copy()->subDays(10)->toIso8601String(),
            $deleted->id         => $nowVn->copy()->subDays(10)->toIso8601String(),
        ]);

        $this->mockConversationMessenger();

        $due = app(OrderDebtAlertService::class)->dueOrders();

        $this->assertCount(1, $due);
        $this->assertSame($dueExactly5Days->id, $due->first()->order->id);
        $this->assertNull($due->first()->order->conversation_id);
        $this->assertSame(300000.0, $due->first()->remainingAmount);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm chứng nội dung tin báo nợ đúng từng dòng, xóa xuống dòng
     * tên khách, mặc định "Khách lẻ", định dạng ngày giờ Việt Nam và tổng tiền.
     * =====================================================================
     */
    public function test_formats_alert_message_lines_and_total_accurately(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-31 10:00:00', OrderNoticeConfig::TIMEZONE));

        $customerWithNewline = $this->makeCustomer("Anh\r\nNam", '0909000111');
        $customerBlankName = $this->makeCustomer("   \n  ", '0909000222');

        // Tạo đơn giao sau trước để kiểm chứng sắp xếp theo ngày giao cũ nhất trước
        $orderNewer = $this->makeOrder($customerBlankName, [
            'order_code'      => 'ODR-0002',
            'conversation_id' => null,
            'total_amount'    => 1500000,
            'paid_amount'     => 0,
        ]);

        $orderOlder = $this->makeOrder($customerWithNewline, [
            'order_code'      => 'ODR-0001',
            'conversation_id' => null,
            'total_amount'    => 308000,
            'paid_amount'     => 100000,
        ]);

        // 2026-12-24 18:30 UTC == 2026-12-25 01:30 Asia/Ho_Chi_Minh -> hiển thị 25/12
        $this->mockDeliveryWorkflow([
            $orderOlder->id => '2026-12-20T03:00:00+00:00',
            $orderNewer->id => '2026-12-24T18:30:00+00:00',
        ]);
        $this->mockConversationMessenger();

        $capturedText = null;
        $ownerRoomMock = Mockery::mock(OwnerRoomMessengerContract::class);
        $ownerRoomMock->shouldReceive('describeRoom')
            ->once()
            ->andReturn(['id' => 10, 'label' => 'Phòng Điều hành', 'channel_name' => 'Zalo']);
        $ownerRoomMock->shouldReceive('send')
            ->once()
            ->andReturnUsing(static function (string $text) use (&$capturedText): array {
                $capturedText = $text;

                return ['ok' => true, 'message_id' => 701, 'reason' => null, 'message' => null];
            });
        $this->app->instance(OwnerRoomMessengerContract::class, $ownerRoomMock);

        $result = app(OrderDebtAlertService::class)->sendDailyAlert();

        $expectedText = implode("\n", [
            'Có 2 đơn đã giao từ 5 ngày trở lên mà khách chưa trả đủ:',
            '1. ODR-0001 – Anh Nam – giao 20/12 – còn thiếu 208.000đ',
            '2. ODR-0002 – Khách lẻ – giao 25/12 – còn thiếu 1.500.000đ',
            'Tổng còn thiếu: 1.708.000đ',
        ]);

        $this->assertTrue($result['sent']);
        $this->assertNull($result['reason']);
        $this->assertSame(2, $result['count']);
        $this->assertSame(0, $result['remaining']);
        $this->assertSame($expectedText, $capturedText);

        $this->assertDatabaseHas('order_debt_alerts', [
            'order_id'   => $orderOlder->id,
            'message_id' => 701,
        ]);
        $this->assertDatabaseHas('order_debt_alerts', [
            'order_id'   => $orderNewer->id,
            'message_id' => 701,
        ]);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm chứng chạy lần hai không báo lại đơn đã gửi thành công,
     * nhưng khi tin lần trước gửi thật bị `failed` thì báo lại và cập nhật `message_id`.
     * =====================================================================
     */
    public function test_does_not_re_alert_sent_order_but_re_alerts_when_previous_delivery_failed(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-31 10:00:00', OrderNoticeConfig::TIMEZONE));

        $customer = $this->makeCustomer('Chị Lan');
        $order = $this->makeOrder($customer, [
            'order_code'   => 'ODR-RETRY',
            'total_amount' => 400000,
            'paid_amount'  => 0,
        ]);

        $this->mockDeliveryWorkflow([
            $order->id => '2026-12-20T03:00:00+00:00',
        ]);

        $deliveryState = [
            801 => ['status' => 'sent', 'error' => null],
        ];

        $convMock = Mockery::mock(ConversationMessengerContract::class);
        $convMock->shouldReceive('deliveryStatuses')
            ->andReturnUsing(static function (array $messageIds) use (&$deliveryState): array {
                $matched = [];
                foreach ($messageIds as $id) {
                    if (isset($deliveryState[(int) $id])) {
                        $matched[(int) $id] = $deliveryState[(int) $id];
                    }
                }

                return $matched;
            });
        $this->app->instance(ConversationMessengerContract::class, $convMock);

        $ownerRoomMock = Mockery::mock(OwnerRoomMessengerContract::class);
        $ownerRoomMock->shouldReceive('describeRoom')
            ->andReturn(['id' => 10, 'label' => 'Phòng Điều hành', 'channel_name' => 'Zalo']);
        $ownerRoomMock->shouldReceive('send')
            ->twice()
            ->andReturn(
                ['ok' => true, 'message_id' => 801, 'reason' => null, 'message' => null],
                ['ok' => true, 'message_id' => 802, 'reason' => null, 'message' => null],
            );
        $this->app->instance(OwnerRoomMessengerContract::class, $ownerRoomMock);

        $service = app(OrderDebtAlertService::class);

        // Lần 1: gửi thành công với message_id = 801
        $first = $service->sendDailyAlert();
        $this->assertTrue($first['sent']);
        $this->assertSame(1, $first['count']);

        // Lần 2 (status = sent): không báo lại
        $second = $service->sendDailyAlert();
        $this->assertFalse($second['sent']);
        $this->assertSame('nothing_due', $second['reason']);
        $this->assertSame(0, $second['count']);

        // Giả lập lần gửi 801 thất bại thực tế -> chạy lại phải báo lại với message_id = 802
        $deliveryState[801] = ['status' => 'failed', 'error' => 'Zalo timeout'];

        $third = $service->sendDailyAlert();
        $this->assertTrue($third['sent']);
        $this->assertSame(1, $third['count']);

        $this->assertSame(1, OrderDebtAlert::query()->where('order_id', $order->id)->count());
        $this->assertDatabaseHas('order_debt_alerts', [
            'order_id'   => $order->id,
            'message_id' => 802,
        ]);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm chứng giới hạn 20 đơn mỗi tin (25 đơn -> hôm nay báo 20 đơn
     * kèm dòng "Còn 5 đơn nữa, mai em báo tiếp.", hôm sau báo tiếp 5 đơn còn lại).
     * =====================================================================
     */
    public function test_caps_at_20_orders_per_message_and_reports_remaining_5_next_day(): void
    {
        $day1 = Carbon::parse('2026-12-31 10:00:00', OrderNoticeConfig::TIMEZONE);
        Carbon::setTestNow($day1);

        $customer = $this->makeCustomer('Anh Hùng');
        $deliveredMap = [];

        for ($i = 1; $i <= 25; $i++) {
            $order = $this->makeOrder($customer, [
                'order_code'   => sprintf('ODR-%04d', $i),
                'total_amount' => $i * 100000,
                'paid_amount'  => 0,
            ]);
            // ODR-0001 cũ nhất (30 ngày trước) ... ODR-0025 mới nhất (6 ngày trước)
            $deliveredMap[$order->id] = $day1->copy()->subDays(31 - $i)->toIso8601String();
        }

        $this->mockDeliveryWorkflow($deliveredMap);
        $this->mockConversationMessenger([
            901 => ['status' => 'sent', 'error' => null],
            902 => ['status' => 'sent', 'error' => null],
        ]);

        $sentMessages = [];
        $ownerRoomMock = Mockery::mock(OwnerRoomMessengerContract::class);
        $ownerRoomMock->shouldReceive('describeRoom')
            ->andReturn(['id' => 10, 'label' => 'Phòng Điều hành', 'channel_name' => 'Zalo']);
        $ownerRoomMock->shouldReceive('send')
            ->twice()
            ->andReturnUsing(static function (string $text) use (&$sentMessages): array {
                $sentMessages[] = $text;
                $msgId = count($sentMessages) === 1 ? 901 : 902;

                return ['ok' => true, 'message_id' => $msgId, 'reason' => null, 'message' => null];
            });
        $this->app->instance(OwnerRoomMessengerContract::class, $ownerRoomMock);

        $service = app(OrderDebtAlertService::class);

        // Ngày 1: báo 20 đơn cũ nhất (tổng 1..20 * 100.000 = 21.000.000đ), còn 5 đơn
        $firstRun = $service->sendDailyAlert();
        $this->assertTrue($firstRun['sent']);
        $this->assertSame(20, $firstRun['count']);
        $this->assertSame(5, $firstRun['remaining']);
        $this->assertSame(20, OrderDebtAlert::query()->count());

        $this->assertStringContainsString('1. ODR-0001 –', $sentMessages[0]);
        $this->assertStringContainsString('20. ODR-0020 –', $sentMessages[0]);
        $this->assertStringNotContainsString('ODR-0021', $sentMessages[0]);
        $this->assertStringContainsString('Tổng còn thiếu: 21.000.000đ', $sentMessages[0]);
        $this->assertStringContainsString('Còn 5 đơn nữa, mai em báo tiếp.', $sentMessages[0]);

        // Ngày 2: báo 5 đơn còn lại (ODR-0021..ODR-0025, tổng = 11.500.000đ)
        Carbon::setTestNow($day1->copy()->addDay());

        $secondRun = $service->sendDailyAlert();
        $this->assertTrue($secondRun['sent']);
        $this->assertSame(5, $secondRun['count']);
        $this->assertSame(0, $secondRun['remaining']);
        $this->assertSame(25, OrderDebtAlert::query()->count());

        $this->assertStringContainsString('1. ODR-0021 –', $sentMessages[1]);
        $this->assertStringContainsString('5. ODR-0025 –', $sentMessages[1]);
        $this->assertStringNotContainsString('ODR-0001', $sentMessages[1]);
        $this->assertStringContainsString('Tổng còn thiếu: 11.500.000đ', $sentMessages[1]);
        $this->assertStringNotContainsString('mai em báo tiếp', $sentMessages[1]);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm chứng khi `send()` trả `ok=false`, phòng Điều hành không có,
     * hoặc cài đặt bị tắt thì không ghi bất kỳ dòng nào vào `order_debt_alerts`.
     * =====================================================================
     */
    public function test_does_not_record_alert_on_send_failure_missing_room_or_disabled_setting(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-31 10:00:00', OrderNoticeConfig::TIMEZONE));

        $customer = $this->makeCustomer('Chị Hoa');
        $order = $this->makeOrder($customer, [
            'order_code'   => 'ODR-FAIL',
            'total_amount' => 300000,
            'paid_amount'  => 0,
        ]);

        $this->mockDeliveryWorkflow([
            $order->id => '2026-12-20T03:00:00+00:00',
        ]);
        $this->mockConversationMessenger();

        $service = app(OrderDebtAlertService::class);

        // 1. Không có phòng Điều hành (describeRoom trả null)
        $noRoomMock = Mockery::mock(OwnerRoomMessengerContract::class);
        $noRoomMock->shouldReceive('describeRoom')->once()->andReturn(null);
        $noRoomMock->shouldNotReceive('send');
        $this->app->instance(OwnerRoomMessengerContract::class, $noRoomMock);

        $noRoomResult = $service->sendDailyAlert();
        $this->assertFalse($noRoomResult['sent']);
        $this->assertSame('owner_room_missing', $noRoomResult['reason']);
        $this->assertSame(0, OrderDebtAlert::query()->count());

        // 2. send() trả ok=false
        $failSendMock = Mockery::mock(OwnerRoomMessengerContract::class);
        $failSendMock->shouldReceive('describeRoom')
            ->once()
            ->andReturn(['id' => 10, 'label' => 'Phòng Điều hành', 'channel_name' => 'Zalo']);
        $failSendMock->shouldReceive('send')
            ->once()
            ->andReturn([
                'ok'         => false,
                'message_id' => null,
                'reason'     => 'channel_disconnected',
                'message'    => 'Kênh Zalo đang ngắt kết nối',
            ]);
        $this->app->instance(OwnerRoomMessengerContract::class, $failSendMock);

        $failSendResult = $service->sendDailyAlert();
        $this->assertFalse($failSendResult['sent']);
        $this->assertSame('channel_disconnected', $failSendResult['reason']);
        $this->assertSame(0, OrderDebtAlert::query()->count());

        // 3. Tắt cài đặt -> không gửi và không ghi DB
        $settings = app(OrderNoticeSettings::class);
        $settings->debt_alert_enabled = false;
        $settings->save();

        $disabledMock = Mockery::mock(OwnerRoomMessengerContract::class);
        $disabledMock->shouldNotReceive('describeRoom');
        $disabledMock->shouldNotReceive('send');
        $this->app->instance(OwnerRoomMessengerContract::class, $disabledMock);

        $disabledResult = $service->sendDailyAlert();
        $this->assertFalse($disabledResult['sent']);
        $this->assertSame('disabled', $disabledResult['reason']);
        $this->assertSame(0, OrderDebtAlert::query()->count());

        // Kiểm chứng command `order:send-debt-alert` vẫn trả SUCCESS
        $this->artisan('order:send-debt-alert')
            ->assertExitCode(0);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm chứng endpoint `GET /api/v1/admin/order/debt-alerts/status`
     * trả đúng dữ liệu với quyền hợp lệ và trả 403 khi thiếu quyền.
     * =====================================================================
     */
    public function test_status_endpoint_returns_room_and_due_count_and_enforces_permission(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-31 10:00:00', OrderNoticeConfig::TIMEZONE));

        $customer = $this->makeCustomer('Anh Tuấn');
        $order = $this->makeOrder($customer, [
            'order_code'   => 'ODR-STAT-1',
            'total_amount' => 250000,
            'paid_amount'  => 50000,
        ]);

        $this->mockDeliveryWorkflow([
            $order->id => '2026-12-20T03:00:00+00:00',
        ]);
        $this->mockConversationMessenger();

        $ownerRoomMock = Mockery::mock(OwnerRoomMessengerContract::class);
        $ownerRoomMock->shouldReceive('describeRoom')
            ->andReturn(['id' => 10, 'label' => 'Phòng Điều hành', 'channel_name' => 'Zalo']);
        $this->app->instance(OwnerRoomMessengerContract::class, $ownerRoomMock);

        // User có quyền `settings.order_notices.view` -> 200
        $settingsViewer = $this->makeAdmin(['settings.order_notices.view']);
        $this->actingAs($settingsViewer, 'sanctum')
            ->getJson('/api/v1/admin/order/debt-alerts/status')
            ->assertOk()
            ->assertJsonPath('data.room_available', true)
            ->assertJsonPath('data.room_label', 'Phòng Điều hành')
            ->assertJsonPath('data.due_count', 1);

        // User có quyền `order.manage` -> 200
        $orderManager = $this->makeAdmin(['order.manage']);
        $this->actingAs($orderManager, 'sanctum')
            ->getJson('/api/v1/admin/order/debt-alerts/status')
            ->assertOk()
            ->assertJsonPath('data.due_count', 1);

        // User chỉ có `order.view` (thiếu cả 2 quyền) -> 403
        $orderViewer = $this->makeAdmin(['order.view']);
        $this->actingAs($orderViewer, 'sanctum')
            ->getJson('/api/v1/admin/order/debt-alerts/status')
            ->assertForbidden();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm chứng lệnh `order:send-debt-alert` được đăng ký lịch chạy
     * hằng ngày lúc 10:00 theo múi giờ `Asia/Ho_Chi_Minh` kèm `withoutOverlapping`.
     * =====================================================================
     */
    public function test_debt_alert_command_is_scheduled_daily_at_10am_vietnam_time(): void
    {
        /** @var Schedule $schedule */
        $schedule = $this->app->make(Schedule::class);

        $event = collect($schedule->events())->first(
            static fn ($scheduledEvent): bool => str_contains((string) $scheduledEvent->command, 'order:send-debt-alert'),
        );

        $this->assertNotNull($event);
        $this->assertSame('0 10 * * *', $event->expression);
        $this->assertSame('Asia/Ho_Chi_Minh', $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
    }
}
