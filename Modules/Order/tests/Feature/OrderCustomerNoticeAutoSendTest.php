<?php

namespace Modules\Order\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Modules\Core\Contracts\ConversationMessengerContract;
use Modules\Customer\Models\Customer;
use Modules\Identity\Models\User;
use Modules\Order\Contracts\OrderDeliveryWorkflowContract;
use Modules\Order\Enums\OrderNoticeStatus;
use Modules\Order\Enums\OrderNoticeType;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Enums\OrderType;
use Modules\Order\Events\OrderDelivered;
use Modules\Order\Jobs\AutoSendOrderCustomerNoticeJob;
use Modules\Order\Jobs\PrepareOrderCustomerNoticeJob;
use Modules\Order\Models\Order;
use Modules\Order\Models\OrderCustomerNotice;
use Modules\Order\Services\CustomerNotice\OrderCustomerNoticeAutoSender;
use Modules\Order\Services\CustomerNotice\OrderCustomerNoticeComposer;
use Modules\Order\Services\CustomerNotice\OrderCustomerNoticePreparer;
use Modules\Order\Services\OrderQuoteImageService;
use Modules\Order\Services\OrderService;
use Modules\Order\Settings\OrderNoticeSettings;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test cho luồng tự gửi tin thông báo đơn hàng (`OrderCustomerNoticeAutoSendTest`).
 * =====================================================================
 *
 * Kiểm chứng toàn bộ hành vi tự gửi, dời giờ nghỉ, chống xung đột khi nhân viên đang chat,
 * chống bấm nhầm trạng thái giao/hoàn thành, soạn lại khi tiền đơn thay đổi và JSON Resource:
 * 1. Chế độ `manual`: soạn xong `auto_send_at = null`, command không dispatch job tự gửi.
 * 2. Chế độ `auto` ban ngày: soạn -> command dispatch -> gửi đúng 1 lần (`sent_by = null`, đủ nội dung & ảnh); chạy lại job không gửi thêm.
 * 3. Soạn lúc 23:30 VN -> `auto_send_at` = 10:00 VN sáng hôm sau; trước 10:00 không dispatch, đúng 10:00 gửi.
 * 4. Tin quá hạn được xử lý đúng lúc đang trong khung giờ nghỉ -> tự dời tới 10:00 VN, không gửi.
 * 5. `staff_active` -> dời tới `retry_at`; `retry_at` rơi vào giờ nghỉ -> dời tới 10:00 VN; lần kế tiếp gửi thành công.
 * 6. `human_takeover`, `ai_draft`, `channel_inactive` -> giữ lại với `hold_reason`, không thử lại; shop bấm gửi tay vẫn thành công và xóa `hold_reason`.
 * 7. Phiếu giao chuyển về chưa giao (`delivery_reverted`) hoặc đơn không còn hoàn thành (`order_not_completed`) -> giữ lại, không gọi `sendAutomatic`.
 * 8. Thu đủ tiền sau khi soạn nhưng trước khi tự gửi -> tự đưa về soạn lại và gửi mẫu "đã trả đủ".
 * 9. Đổi sang `manual` sau khi soạn -> không gửi, xóa `auto_send_at`. Đổi sang `off` -> đơn mới không tạo tin.
 * 10. Hủy tin hoặc có tin `delivered` thay thế tin `completed` đang chờ tự gửi -> tin cũ không gửi.
 * 11. `OrderCustomerNoticeResource` trả đúng `auto_send_at`, `hold_reason_label`, `is_auto_sent` và chip `Chờ tự gửi`.
 * =====================================================================
 */
class OrderCustomerNoticeAutoSendTest extends TestCase
{
    use RefreshDatabase;

    /**
     * CHỨC NĂNG: Khởi tạo quyền `order.*` trên guard `admin` trước mỗi test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'order.view',
            'order.create',
            'order.update',
            'order.manage',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
        }
    }

    /**
     * CHỨC NĂNG: Dọn mốc thời gian giả lập `Carbon::setTestNow` sau mỗi test.
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * CHỨC NĂNG: Cập nhật chế độ `completed_mode` / `delivered_mode` trong `OrderNoticeSettings`.
     */
    private function setNoticeModes(?string $completed = null, ?string $delivered = null): void
    {
        $settings = app(OrderNoticeSettings::class);

        if ($completed !== null) {
            $settings->completed_mode = $completed;
        }

        if ($delivered !== null) {
            $settings->delivered_mode = $delivered;
        }

        $settings->save();
    }

    /**
     * CHỨC NĂNG: Tạo user quản trị phục vụ test thao tác bấm gửi tay và đọc API.
     *
     * @param  list<string>  $permissions
     */
    private function makeAdmin(array $permissions = [
        'order.view',
        'order.create',
        'order.update',
        'order.manage',
    ]): User {
        $user = User::query()->create([
            'name'      => 'Auto Notice Staff',
            'email'     => 'auto-notice-' . uniqid() . '@example.com',
            'password'  => Hash::make('password123'),
            'is_active' => true,
        ]);

        if ($permissions !== []) {
            $user->givePermissionTo($permissions);
        }

        return $user;
    }

    /**
     * CHỨC NĂNG: Tạo khách hàng mẫu phục vụ test đơn hàng.
     */
    private function makeCustomer(string $phone = '0909888111'): Customer
    {
        return Customer::query()->create([
            'name'      => 'Khách Tự Gửi Tin',
            'phone'     => $phone,
            'is_active' => true,
        ]);
    }

    /**
     * CHỨC NĂNG: Tạo bản ghi đơn hàng mẫu theo thuộc tính tùy chỉnh.
     *
     * @param  array<string, mixed>  $attrs
     */
    private function makeOrder(Customer $customer, array $attrs = []): Order
    {
        return Order::query()->create(array_merge([
            'order_code'      => 'ODR-AUTO-' . strtoupper(uniqid()),
            'customer_id'     => $customer->id,
            'conversation_id' => 800,
            'status'          => OrderStatus::Processing->value,
            'payment_status'  => OrderPaymentStatus::Unpaid->value,
            'order_type'      => OrderType::OneTime->value,
            'shipping_method' => 'pickup',
            'is_urgent'       => false,
            'subtotal'        => 308000,
            'total_amount'    => 308000,
            'paid_amount'     => 100000,
        ], $attrs));
    }

    /**
     * CHỨC NĂNG: Case 1 — Chế độ `manual` soạn xong để `auto_send_at = null`, command không dispatch job tự gửi.
     */
    public function test_manual_mode_leaves_auto_send_at_null_and_command_does_not_dispatch_auto_send_job(): void
    {
        $this->setNoticeModes(completed: 'manual');
        Carbon::setTestNow(Carbon::parse('2026-12-31 07:00:00', 'UTC'));

        $order = $this->makeOrder($this->makeCustomer('0909888101'), [
            'conversation_id' => 801,
        ]);
        app(OrderService::class)->updateStatus($order, ['status' => OrderStatus::Completed->value]);

        $notice = OrderCustomerNotice::query()->where('order_id', $order->id)->firstOrFail();

        Carbon::setTestNow(Carbon::parse('2026-12-31 07:10:00', 'UTC'));
        app(OrderCustomerNoticePreparer::class)->prepare($notice->id);

        $notice->refresh();
        $this->assertSame(OrderNoticeStatus::AwaitingApproval->value, $notice->status);
        $this->assertNull($notice->auto_send_at);
        $this->assertNull($notice->hold_reason);

        Queue::fake();
        $this->artisan('order:prepare-customer-notices')->assertExitCode(0);
        Queue::assertNotPushed(AutoSendOrderCustomerNoticeJob::class);
    }

    /**
     * CHỨC NĂNG: Case 2 — Chế độ `auto` ban ngày: soạn -> command dispatch -> gửi đúng 1 lần (`sent_by = null`,
     * đúng nội dung và ảnh); chạy lại job lần 2 không gửi thêm.
     */
    public function test_auto_mode_daytime_prepares_dispatches_sends_once_with_image_and_ignores_duplicate_job(): void
    {
        $this->setNoticeModes(delivered: 'auto');
        Carbon::setTestNow(Carbon::parse('2026-12-31 07:00:00', 'UTC')); // 14:00 VN

        $order = $this->makeOrder($this->makeCustomer('0909888102'), [
            'order_code'      => 'ODR-AUTO-208',
            'conversation_id' => 802,
            'status'          => OrderStatus::Completed->value,
            'total_amount'    => 308000,
            'paid_amount'     => 100000,
        ]);
        OrderDelivered::dispatch($order->id, 1);

        $notice = OrderCustomerNotice::query()
            ->where('order_id', $order->id)
            ->where('type', OrderNoticeType::Delivered->value)
            ->firstOrFail();

        $expectedAttachment = [
            'type'           => 'image',
            'media_asset_id' => 702,
            'url'            => 'https://cdn.example.test/orders/ODR-AUTO-208.png',
            'name'           => 'Phieu-ODR-AUTO-208.png',
            'mime'           => 'image/png',
        ];

        $imageService = Mockery::mock(OrderQuoteImageService::class);
        $imageService->shouldReceive('buildDocumentFromOrder')
            ->once()
            ->with(Mockery::on(static fn (Order $o): bool => $o->id === $order->id), 'order')
            ->andReturn(['code' => 'ODR-AUTO-208']);
        $imageService->shouldReceive('renderAndStore')
            ->once()
            ->andReturn([
                'ok'             => true,
                'media_asset_id' => 702,
                'title'          => 'Phieu-ODR-AUTO-208.png',
                'url'            => 'https://cdn.example.test/orders/ODR-AUTO-208.png',
                'mime'           => 'image/png',
            ]);
        $this->app->instance(OrderQuoteImageService::class, $imageService);

        $deliveryWorkflow = Mockery::mock(OrderDeliveryWorkflowContract::class);
        $deliveryWorkflow->shouldReceive('directDeliveredAtByOrderIds')
            ->once()
            ->with([$order->id])
            ->andReturn([$order->id => '2026-12-31T07:00:00+00:00']);
        $this->app->instance(OrderDeliveryWorkflowContract::class, $deliveryWorkflow);

        $messenger = Mockery::mock(ConversationMessengerContract::class);
        $messenger->shouldReceive('notifyChanged')
            ->times(2)
            ->with(802, 'order_notice_changed');
        $messenger->shouldReceive('sendAutomatic')
            ->once()
            ->with(
                802,
                Mockery::on(static fn (string $text): bool => str_contains($text, '208.000đ') && str_contains($text, 'mã QR')),
                [$expectedAttachment],
            )
            ->andReturn([
                'ok'         => true,
                'message_id' => 5002,
                'reason'     => null,
                'message'    => null,
                'retry_at'   => null,
            ]);
        $this->app->instance(ConversationMessengerContract::class, $messenger);

        Carbon::setTestNow(Carbon::parse('2026-12-31 07:10:00', 'UTC'));
        app(OrderCustomerNoticePreparer::class)->prepare($notice->id);

        $notice->refresh();
        $this->assertSame(OrderNoticeStatus::AwaitingApproval->value, $notice->status);
        $this->assertSame('2026-12-31 07:10:00', $notice->auto_send_at?->toDateTimeString());
        $this->assertNull($notice->hold_reason);

        Queue::fake();
        $this->artisan('order:prepare-customer-notices')->assertExitCode(0);
        Queue::assertPushed(
            AutoSendOrderCustomerNoticeJob::class,
            static fn (AutoSendOrderCustomerNoticeJob $job): bool => $job->noticeId === $notice->id,
        );

        $job = new AutoSendOrderCustomerNoticeJob($notice->id);
        $job->handle(app(OrderCustomerNoticeAutoSender::class));

        $notice->refresh();
        $this->assertSame(OrderNoticeStatus::Sent->value, $notice->status);
        $this->assertNull($notice->sent_by);
        $this->assertSame(5002, $notice->message_id);
        $this->assertNull($notice->auto_send_at);
        $this->assertNull($notice->hold_reason);

        // Chạy lại job lần nữa không gửi thêm tin nào
        $job->handle(app(OrderCustomerNoticeAutoSender::class));
    }

    /**
     * CHỨC NĂNG: Case 3 — Soạn lúc 23:30 VN -> `auto_send_at` = 10:00 VN sáng hôm sau;
     * trước giờ đó command không dispatch; đến đúng 10:00 VN thì gửi.
     */
    public function test_prepared_at_2330_vn_defers_auto_send_to_1000_vn_next_morning_and_sends_when_due(): void
    {
        $this->setNoticeModes(completed: 'auto');
        // 23:20 VN = 16:20 UTC
        Carbon::setTestNow(Carbon::parse('2026-12-31 16:20:00', 'UTC'));

        $order = $this->makeOrder($this->makeCustomer('0909888103'), [
            'conversation_id' => 803,
            'shipping_method' => 'pickup',
        ]);
        app(OrderService::class)->updateStatus($order, ['status' => OrderStatus::Completed->value]);

        $notice = OrderCustomerNotice::query()->where('order_id', $order->id)->firstOrFail();

        $messenger = Mockery::mock(ConversationMessengerContract::class);
        $messenger->shouldReceive('notifyChanged')
            ->times(2)
            ->with(803, 'order_notice_changed');
        $messenger->shouldReceive('sendAutomatic')
            ->once()
            ->with(803, 'Dạ đơn của mình làm xong rồi ạ, mình ghé lấy lúc nào tiện nha.', [])
            ->andReturn([
                'ok'         => true,
                'message_id' => 5003,
                'reason'     => null,
                'message'    => null,
                'retry_at'   => null,
            ]);
        $this->app->instance(ConversationMessengerContract::class, $messenger);

        // Soạn lúc 23:30 VN (= 16:30 UTC) -> auto_send_at phải dời sang 10:00 VN hôm sau (= 03:00 UTC)
        Carbon::setTestNow(Carbon::parse('2026-12-31 16:30:00', 'UTC'));
        app(OrderCustomerNoticePreparer::class)->prepare($notice->id);

        $notice->refresh();
        $this->assertSame('2027-01-01 03:00:00', $notice->auto_send_at?->toDateTimeString());

        // 09:59:59 VN (= 02:59:59 UTC): chưa đến giờ -> command không dispatch
        Queue::fake();
        Carbon::setTestNow(Carbon::parse('2027-01-01 02:59:59', 'UTC'));
        $this->artisan('order:prepare-customer-notices')->assertExitCode(0);
        Queue::assertNotPushed(AutoSendOrderCustomerNoticeJob::class);

        // 10:00:00 VN (= 03:00:00 UTC): đến giờ -> command dispatch và gửi thành công
        Carbon::setTestNow(Carbon::parse('2027-01-01 03:00:00', 'UTC'));
        $this->artisan('order:prepare-customer-notices')->assertExitCode(0);
        Queue::assertPushed(AutoSendOrderCustomerNoticeJob::class, 1);

        (new AutoSendOrderCustomerNoticeJob($notice->id))->handle(app(OrderCustomerNoticeAutoSender::class));

        $notice->refresh();
        $this->assertSame(OrderNoticeStatus::Sent->value, $notice->status);
        $this->assertNull($notice->sent_by);
        $this->assertNull($notice->auto_send_at);
    }

    /**
     * CHỨC NĂNG: Case 4 — Tin quá hạn được worker xử lý đúng lúc đang trong giờ nghỉ -> tự dời tới 10:00 VN, không gửi.
     */
    public function test_overdue_notice_processed_during_quiet_hours_is_deferred_without_sending(): void
    {
        $this->setNoticeModes(completed: 'auto');
        // 22:40 VN = 15:40 UTC
        Carbon::setTestNow(Carbon::parse('2026-12-31 15:40:00', 'UTC'));

        $order = $this->makeOrder($this->makeCustomer('0909888104'), [
            'conversation_id' => 804,
        ]);
        app(OrderService::class)->updateStatus($order, ['status' => OrderStatus::Completed->value]);

        $notice = OrderCustomerNotice::query()->where('order_id', $order->id)->firstOrFail();

        // Soạn lúc 22:50 VN (= 15:50 UTC, trước giờ nghỉ) -> auto_send_at = 15:50 UTC
        Carbon::setTestNow(Carbon::parse('2026-12-31 15:50:00', 'UTC'));
        app(OrderCustomerNoticePreparer::class)->prepare($notice->id);
        $this->assertSame('2026-12-31 15:50:00', $notice->fresh()?->auto_send_at?->toDateTimeString());

        // Worker kẹt tới 23:45 VN (= 16:45 UTC, đang trong giờ nghỉ) mới chạy
        Carbon::setTestNow(Carbon::parse('2026-12-31 16:45:00', 'UTC'));

        $messenger = Mockery::mock(ConversationMessengerContract::class);
        $messenger->shouldNotReceive('sendAutomatic');
        $messenger->shouldReceive('notifyChanged')
            ->once()
            ->with(804, 'order_notice_changed');
        $this->app->instance(ConversationMessengerContract::class, $messenger);

        app(OrderCustomerNoticeAutoSender::class)->sendAutomatically($notice->id);

        $notice->refresh();
        $this->assertSame(OrderNoticeStatus::AwaitingApproval->value, $notice->status);
        $this->assertSame('2027-01-01 03:00:00', $notice->auto_send_at?->toDateTimeString());
        $this->assertNull($notice->hold_reason);
    }

    /**
     * CHỨC NĂNG: Case 5 — `staff_active` dời tới `retry_at` (UTC); nếu `retry_at` rơi vào giờ nghỉ thì dời tiếp tới 10:00 VN; lần sau gửi được.
     */
    public function test_staff_active_defers_to_retry_at_adjusts_for_quiet_hours_and_sends_on_next_attempt(): void
    {
        $this->setNoticeModes(completed: 'auto');
        Carbon::setTestNow(Carbon::parse('2026-12-31 07:00:00', 'UTC')); // 14:00 VN

        $order = $this->makeOrder($this->makeCustomer('0909888105'), [
            'conversation_id' => 805,
        ]);
        app(OrderService::class)->updateStatus($order, ['status' => OrderStatus::Completed->value]);
        $notice = OrderCustomerNotice::query()->where('order_id', $order->id)->firstOrFail();

        Carbon::setTestNow(Carbon::parse('2026-12-31 07:10:00', 'UTC')); // 14:10 VN
        app(OrderCustomerNoticePreparer::class)->prepare($notice->id);

        $messenger = Mockery::mock(ConversationMessengerContract::class);
        $messenger->shouldReceive('notifyChanged')
            ->times(3)
            ->with(805, 'order_notice_changed');
        $messenger->shouldReceive('sendAutomatic')
            ->times(3)
            ->andReturn(
                [
                    'ok'         => false,
                    'message_id' => null,
                    'reason'     => 'staff_active',
                    'message'    => 'Nhân viên vừa nhắn tin',
                    'retry_at'   => '2026-12-31T14:25:00+07:00', // 07:25:00 UTC (ban ngày)
                ],
                [
                    'ok'         => false,
                    'message_id' => null,
                    'reason'     => 'staff_active',
                    'message'    => 'Nhân viên vừa nhắn tin lúc khuya',
                    'retry_at'   => '2026-12-31T23:15:00+07:00', // 16:15:00 UTC (rơi vào khung nghỉ 23:00-10:00 VN)
                ],
                [
                    'ok'         => true,
                    'message_id' => 5005,
                    'reason'     => null,
                    'message'    => null,
                    'retry_at'   => null,
                ],
            );
        $this->app->instance(ConversationMessengerContract::class, $messenger);

        $autoSender = app(OrderCustomerNoticeAutoSender::class);

        // Lần 1: dời tới đúng retry_at đã đổi sang UTC (07:25:00)
        $autoSender->sendAutomatically($notice->id);
        $notice->refresh();
        $this->assertSame(OrderNoticeStatus::AwaitingApproval->value, $notice->status);
        $this->assertSame('2026-12-31 07:25:00', $notice->auto_send_at?->toDateTimeString());
        $this->assertNull($notice->hold_reason);

        // Lần 2 lúc 22:55 VN (= 15:55 UTC): retry_at rơi vào 23:15 VN -> dời hẳn tới 10:00 VN hôm sau (= 03:00 UTC)
        Carbon::setTestNow(Carbon::parse('2026-12-31 15:55:00', 'UTC'));
        $autoSender->sendAutomatically($notice->id);
        $notice->refresh();
        $this->assertSame(OrderNoticeStatus::AwaitingApproval->value, $notice->status);
        $this->assertSame('2027-01-01 03:00:00', $notice->auto_send_at?->toDateTimeString());
        $this->assertNull($notice->hold_reason);

        // Lần 3 lúc 10:00 VN (= 03:00 UTC): gửi thành công
        Carbon::setTestNow(Carbon::parse('2027-01-01 03:00:00', 'UTC'));
        $autoSender->sendAutomatically($notice->id);
        $notice->refresh();
        $this->assertSame(OrderNoticeStatus::Sent->value, $notice->status);
        $this->assertNull($notice->sent_by);
        $this->assertSame(5005, $notice->message_id);
        $this->assertNull($notice->auto_send_at);
        $this->assertNull($notice->hold_reason);
    }

    /**
     * CHỨC NĂNG: Case 6 — `human_takeover`, `ai_draft`, `channel_inactive` giữ tin kèm `hold_reason`,
     * không thử lại tự gửi, shop vẫn bấm gửi tay được và `hold_reason` bị xóa.
     */
    public function test_non_retryable_reasons_hold_notice_stop_retries_and_allow_manual_send_clearing_hold_reason(): void
    {
        $this->setNoticeModes(completed: 'auto');
        Carbon::setTestNow(Carbon::parse('2026-12-31 07:00:00', 'UTC'));

        $admin = $this->makeAdmin();
        $customer = $this->makeCustomer('0909888106');
        $reasons = ['human_takeover', 'ai_draft', 'channel_inactive'];
        $notices = [];

        foreach ($reasons as $index => $reason) {
            $order = $this->makeOrder($customer, [
                'conversation_id' => 860 + $index,
            ]);
            app(OrderService::class)->updateStatus($order, ['status' => OrderStatus::Completed->value]);
            $notices[$reason] = OrderCustomerNotice::query()->where('order_id', $order->id)->firstOrFail();
        }

        Carbon::setTestNow(Carbon::parse('2026-12-31 07:10:00', 'UTC'));
        $preparer = app(OrderCustomerNoticePreparer::class);
        foreach ($notices as $notice) {
            $preparer->prepare($notice->id);
        }

        $messenger = Mockery::mock(ConversationMessengerContract::class);
        $messenger->shouldReceive('notifyChanged')
            ->times(6)
            ->with(Mockery::type('int'), 'order_notice_changed');

        foreach ($reasons as $index => $reason) {
            $convId = 860 + $index;
            $msgId = 6600 + $index;

            $messenger->shouldReceive('sendAutomatic')
                ->once()
                ->with($convId, Mockery::type('string'), [])
                ->andReturn([
                    'ok'         => false,
                    'message_id' => null,
                    'reason'     => $reason,
                    'message'    => 'Không tự gửi được',
                    'retry_at'   => null,
                ]);

            $messenger->shouldReceive('sendStaffApproved')
                ->once()
                ->with($convId, Mockery::type('string'), [], $admin->id)
                ->andReturn([
                    'ok'         => true,
                    'message_id' => $msgId,
                    'reason'     => null,
                    'message'    => null,
                ]);

            $messenger->shouldReceive('deliveryStatuses')
                ->with([$msgId])
                ->andReturn([
                    $msgId => ['status' => 'sent', 'error' => null],
                ]);
        }
        $this->app->instance(ConversationMessengerContract::class, $messenger);

        $autoSender = app(OrderCustomerNoticeAutoSender::class);
        foreach ($notices as $reason => $notice) {
            $autoSender->sendAutomatically($notice->id);

            $notice->refresh();
            $this->assertSame(OrderNoticeStatus::AwaitingApproval->value, $notice->status);
            $this->assertNull($notice->auto_send_at);
            $this->assertSame($reason, $notice->hold_reason);
        }

        // Command không nhặt lại các tin đã bị giữ (auto_send_at = null)
        Queue::fake();
        $this->artisan('order:prepare-customer-notices')->assertExitCode(0);
        Queue::assertNotPushed(AutoSendOrderCustomerNoticeJob::class);

        // Shop bấm gửi tay vẫn gửi bình thường và xóa sạch hold_reason
        foreach ($notices as $notice) {
            $this->actingAs($admin, 'sanctum')
                ->postJson("/api/v1/admin/order/customer-notices/{$notice->id}/send")
                ->assertOk()
                ->assertJsonPath('data.status', OrderNoticeStatus::Sent->value)
                ->assertJsonPath('data.hold_reason_label', null)
                ->assertJsonPath('data.is_auto_sent', false);

            $notice->refresh();
            $this->assertSame(OrderNoticeStatus::Sent->value, $notice->status);
            $this->assertSame($admin->id, $notice->sent_by);
            $this->assertNull($notice->hold_reason);
            $this->assertNull($notice->auto_send_at);
        }
    }

    /**
     * CHỨC NĂNG: Case 7 — Phiếu giao bị chuyển về chưa giao giữ `delivery_reverted` (và đơn hoàn tác khỏi
     * `completed` giữ `order_not_completed`), không gọi `sendAutomatic`.
     */
    public function test_reverted_delivery_or_uncompleted_order_holds_notice_without_calling_send_automatic(): void
    {
        $this->setNoticeModes(completed: 'auto', delivered: 'auto');
        Carbon::setTestNow(Carbon::parse('2026-12-31 07:00:00', 'UTC'));

        $customer = $this->makeCustomer('0909888107');

        // 1. Đơn delivered nhưng phiếu giao bị chuyển về chưa giao
        $deliveredOrder = $this->makeOrder($customer, [
            'conversation_id' => 8071,
            'status'          => OrderStatus::Completed->value,
            'payment_status'  => OrderPaymentStatus::Paid->value,
            'total_amount'    => 300000,
            'paid_amount'     => 300000,
        ]);
        OrderDelivered::dispatch($deliveredOrder->id, 1);
        $deliveredNotice = OrderCustomerNotice::query()
            ->where('order_id', $deliveredOrder->id)
            ->where('type', OrderNoticeType::Delivered->value)
            ->firstOrFail();

        // 2. Đơn completed nhưng sau khi soạn bị chuyển lại về processing
        $completedOrder = $this->makeOrder($customer, [
            'conversation_id' => 8072,
        ]);
        app(OrderService::class)->updateStatus($completedOrder, ['status' => OrderStatus::Completed->value]);
        $completedNotice = OrderCustomerNotice::query()
            ->where('order_id', $completedOrder->id)
            ->where('type', OrderNoticeType::Completed->value)
            ->firstOrFail();

        Carbon::setTestNow(Carbon::parse('2026-12-31 07:10:00', 'UTC'));
        $preparer = app(OrderCustomerNoticePreparer::class);
        $preparer->prepare($deliveredNotice->id);
        $preparer->prepare($completedNotice->id);

        Order::query()->findOrFail($completedOrder->id)->update(['status' => OrderStatus::Processing->value]);

        $deliveryWorkflow = Mockery::mock(OrderDeliveryWorkflowContract::class);
        $deliveryWorkflow->shouldReceive('directDeliveredAtByOrderIds')
            ->once()
            ->with([$deliveredOrder->id])
            ->andReturn([]);
        $this->app->instance(OrderDeliveryWorkflowContract::class, $deliveryWorkflow);

        $messenger = Mockery::mock(ConversationMessengerContract::class);
        $messenger->shouldNotReceive('sendAutomatic');
        $messenger->shouldReceive('notifyChanged')
            ->times(2)
            ->with(Mockery::type('int'), 'order_notice_changed');
        $this->app->instance(ConversationMessengerContract::class, $messenger);

        $autoSender = app(OrderCustomerNoticeAutoSender::class);
        $autoSender->sendAutomatically($deliveredNotice->id);
        $autoSender->sendAutomatically($completedNotice->id);

        $deliveredNotice->refresh();
        $this->assertSame(OrderNoticeStatus::AwaitingApproval->value, $deliveredNotice->status);
        $this->assertNull($deliveredNotice->auto_send_at);
        $this->assertSame('delivery_reverted', $deliveredNotice->hold_reason);

        $completedNotice->refresh();
        $this->assertSame(OrderNoticeStatus::AwaitingApproval->value, $completedNotice->status);
        $this->assertNull($completedNotice->auto_send_at);
        $this->assertSame('order_not_completed', $completedNotice->hold_reason);
    }

    /**
     * CHỨC NĂNG: Case 8 — Thu đủ tiền sau khi soạn nhưng trước khi tự gửi -> tự soạn lại và gửi mẫu "đã trả đủ".
     */
    public function test_collecting_full_payment_after_prepare_recomposes_and_auto_sends_paid_template(): void
    {
        $this->setNoticeModes(delivered: 'auto');
        Carbon::setTestNow(Carbon::parse('2026-12-31 07:00:00', 'UTC'));

        $order = $this->makeOrder($this->makeCustomer('0909888108'), [
            'order_code'      => 'ODR-PAY-308',
            'conversation_id' => 808,
            'status'          => OrderStatus::Completed->value,
            'total_amount'    => 308000,
            'paid_amount'     => 100000,
        ]);
        OrderDelivered::dispatch($order->id, 1);
        $notice = OrderCustomerNotice::query()
            ->where('order_id', $order->id)
            ->where('type', OrderNoticeType::Delivered->value)
            ->firstOrFail();

        $imageService = Mockery::mock(OrderQuoteImageService::class);
        $imageService->shouldReceive('buildDocumentFromOrder')
            ->once()
            ->andReturn(['code' => 'ODR-PAY-308']);
        $imageService->shouldReceive('renderAndStore')
            ->once()
            ->andReturn([
                'ok'             => true,
                'media_asset_id' => 808,
                'title'          => 'Phieu-ODR-PAY-308.png',
                'url'            => 'https://cdn.example.test/orders/ODR-PAY-308.png',
                'mime'           => 'image/png',
            ]);
        $this->app->instance(OrderQuoteImageService::class, $imageService);

        $deliveryWorkflow = Mockery::mock(OrderDeliveryWorkflowContract::class);
        $deliveryWorkflow->shouldReceive('directDeliveredAtByOrderIds')
            ->once()
            ->with([$order->id])
            ->andReturn([$order->id => '2026-12-31T07:00:00+00:00']);
        $this->app->instance(OrderDeliveryWorkflowContract::class, $deliveryWorkflow);

        // Lần soạn đầu tiên: còn nợ 208.000đ kèm ảnh
        Carbon::setTestNow(Carbon::parse('2026-12-31 07:10:00', 'UTC'));
        app(OrderCustomerNoticePreparer::class)->prepare($notice->id);
        $this->assertStringContainsString('208.000đ', (string) $notice->fresh()?->content);

        // Trước khi tự gửi: shop ghi nhận khách đã thanh toán đủ
        $order->update([
            'paid_amount'    => 308000,
            'payment_status' => OrderPaymentStatus::Paid->value,
        ]);

        $messenger = Mockery::mock(ConversationMessengerContract::class);
        $messenger->shouldReceive('notifyChanged')
            ->times(3)
            ->with(808, 'order_notice_changed');
        $messenger->shouldReceive('sendAutomatic')
            ->once()
            ->with(808, 'Dạ đơn của mình đã giao rồi ạ, em cảm ơn mình nhiều nha.', [])
            ->andReturn([
                'ok'         => true,
                'message_id' => 5008,
                'reason'     => null,
                'message'    => null,
                'retry_at'   => null,
            ]);
        $this->app->instance(ConversationMessengerContract::class, $messenger);

        Queue::fake();
        $autoSender = app(OrderCustomerNoticeAutoSender::class);

        // Lượt tự gửi đầu phát hiện lệch contentKey -> trả về scheduled + dispatch job soạn lại
        $autoSender->sendAutomatically($notice->id);

        $notice->refresh();
        $this->assertSame(OrderNoticeStatus::Scheduled->value, $notice->status);
        $this->assertNull($notice->auto_send_at);
        Queue::assertPushed(
            PrepareOrderCustomerNoticeJob::class,
            static fn (PrepareOrderCustomerNoticeJob $job): bool => $job->noticeId === $notice->id,
        );

        // Chạy job soạn lại -> bản mới dùng mẫu "đã trả đủ" không ảnh, đặt lại auto_send_at
        app(OrderCustomerNoticePreparer::class)->prepare($notice->id);
        $notice->refresh();
        $this->assertSame(OrderNoticeStatus::AwaitingApproval->value, $notice->status);
        $this->assertSame('Dạ đơn của mình đã giao rồi ạ, em cảm ơn mình nhiều nha.', $notice->content);
        $this->assertSame([], $notice->attachments_json);
        $this->assertNotNull($notice->auto_send_at);

        // Lượt tự gửi kế tiếp gửi mẫu "đã trả đủ" thành công
        $autoSender->sendAutomatically($notice->id);
        $notice->refresh();
        $this->assertSame(OrderNoticeStatus::Sent->value, $notice->status);
        $this->assertNull($notice->sent_by);
        $this->assertSame(5008, $notice->message_id);
    }

    /**
     * CHỨC NĂNG: Case 9 — Đổi sang `manual` sau khi soạn -> không gửi, xóa `auto_send_at`.
     * Đổi sang `off` -> đơn mới không tạo tin.
     */
    public function test_switching_to_manual_clears_auto_send_at_without_sending_and_switching_to_off_skips_new_orders(): void
    {
        $this->setNoticeModes(completed: 'auto');
        Carbon::setTestNow(Carbon::parse('2026-12-31 07:00:00', 'UTC'));

        $customer = $this->makeCustomer('0909888109');
        $order1 = $this->makeOrder($customer, ['conversation_id' => 8091]);
        app(OrderService::class)->updateStatus($order1, ['status' => OrderStatus::Completed->value]);
        $notice1 = OrderCustomerNotice::query()->where('order_id', $order1->id)->firstOrFail();

        Carbon::setTestNow(Carbon::parse('2026-12-31 07:10:00', 'UTC'));
        app(OrderCustomerNoticePreparer::class)->prepare($notice1->id);
        $this->assertNotNull($notice1->fresh()?->auto_send_at);

        // Đổi sang manual trước khi job tự gửi chạy
        $this->setNoticeModes(completed: 'manual');

        $messenger = Mockery::mock(ConversationMessengerContract::class);
        $messenger->shouldNotReceive('sendAutomatic');
        $messenger->shouldReceive('notifyChanged')
            ->once()
            ->with(8091, 'order_notice_changed');
        $this->app->instance(ConversationMessengerContract::class, $messenger);

        app(OrderCustomerNoticeAutoSender::class)->sendAutomatically($notice1->id);

        $notice1->refresh();
        $this->assertSame(OrderNoticeStatus::AwaitingApproval->value, $notice1->status);
        $this->assertNull($notice1->auto_send_at);
        $this->assertNull($notice1->hold_reason);

        // Đổi sang off -> đơn mới hoàn thành không sinh tin thông báo
        $this->setNoticeModes(completed: 'off');
        $order2 = $this->makeOrder($customer, ['conversation_id' => 8092]);
        app(OrderService::class)->updateStatus($order2, ['status' => OrderStatus::Completed->value]);

        $this->assertSame(0, OrderCustomerNotice::query()->where('order_id', $order2->id)->count());
    }

    /**
     * CHỨC NĂNG: Case 10 — Hủy tin trong lúc chờ tự gửi -> không gửi;
     * tin `delivered` thay thế tin `completed` đang chờ tự gửi -> tin `completed` không gửi.
     */
    public function test_cancelled_or_superseded_notice_waiting_for_auto_send_is_never_sent(): void
    {
        $this->setNoticeModes(completed: 'auto', delivered: 'auto');
        Carbon::setTestNow(Carbon::parse('2026-12-31 07:00:00', 'UTC'));

        $customer = $this->makeCustomer('0909888110');

        $orderA = $this->makeOrder($customer, ['conversation_id' => 8101]);
        app(OrderService::class)->updateStatus($orderA, ['status' => OrderStatus::Completed->value]);
        $noticeA = OrderCustomerNotice::query()->where('order_id', $orderA->id)->firstOrFail();

        $orderB = $this->makeOrder($customer, ['conversation_id' => 8102]);
        app(OrderService::class)->updateStatus($orderB, ['status' => OrderStatus::Completed->value]);
        $completedNoticeB = OrderCustomerNotice::query()->where('order_id', $orderB->id)->firstOrFail();

        Carbon::setTestNow(Carbon::parse('2026-12-31 07:10:00', 'UTC'));
        $preparer = app(OrderCustomerNoticePreparer::class);
        $preparer->prepare($noticeA->id);
        $preparer->prepare($completedNoticeB->id);

        $messenger = Mockery::mock(ConversationMessengerContract::class);
        $messenger->shouldNotReceive('sendAutomatic');
        $messenger->shouldReceive('notifyChanged')->zeroOrMoreTimes();
        $this->app->instance(ConversationMessengerContract::class, $messenger);

        $autoSender = app(OrderCustomerNoticeAutoSender::class);

        // 1. Hủy tin A trong lúc chờ tự gửi -> xóa auto_send_at và không gửi
        app(\Modules\Order\Services\CustomerNotice\OrderCustomerNoticeActionService::class)->cancel($noticeA);
        $noticeA->refresh();
        $this->assertSame(OrderNoticeStatus::Cancelled->value, $noticeA->status);
        $this->assertNull($noticeA->auto_send_at);

        $autoSender->sendAutomatically($noticeA->id);
        $this->assertSame(OrderNoticeStatus::Cancelled->value, $noticeA->fresh()?->status);

        // 2. Đơn B phát sinh sự kiện Đã giao -> tin completed chuyển sang superseded và không được tự gửi
        OrderDelivered::dispatch($orderB->id, 1);
        $this->assertSame(OrderNoticeStatus::Superseded->value, $completedNoticeB->fresh()?->status);

        Queue::fake();
        $this->artisan('order:prepare-customer-notices')->assertExitCode(0);
        Queue::assertNotPushed(
            AutoSendOrderCustomerNoticeJob::class,
            static fn (AutoSendOrderCustomerNoticeJob $job): bool => $job->noticeId === $completedNoticeB->id,
        );

        $autoSender->sendAutomatically($completedNoticeB->id);
        $this->assertSame(OrderNoticeStatus::Superseded->value, $completedNoticeB->fresh()?->status);
    }

    /**
     * CHỨC NĂNG: Case 11 — `OrderCustomerNoticeResource` trả đúng `auto_send_at`, `hold_reason_label`,
     * `is_auto_sent` và đổi chip sang `Chờ tự gửi` (`info`) khi đang chờ tự gửi.
     */
    public function test_resource_returns_auto_send_at_hold_reason_label_is_auto_sent_and_auto_send_status_chip(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-31 07:00:00', 'UTC'));

        $admin = $this->makeAdmin(['order.view']);
        $customer = $this->makeCustomer('0909888111');

        // 1. Tin đang chờ tự gửi
        $autoSendTime = Carbon::parse('2026-12-31 07:30:00', 'UTC');
        $orderWaitingAuto = $this->makeOrder($customer, ['conversation_id' => 8111]);
        OrderCustomerNotice::query()->create([
            'order_id'        => $orderWaitingAuto->id,
            'conversation_id' => 8111,
            'type'            => OrderNoticeType::Completed->value,
            'status'          => OrderNoticeStatus::AwaitingApproval->value,
            'content'         => 'Chờ tự gửi',
            'content_key'     => 'completed:pickup',
            'scheduled_at'    => now()->subMinutes(10),
            'prepared_at'     => now(),
            'auto_send_at'    => $autoSendTime,
            'hold_reason'     => null,
        ]);

        // 2. Tin đã dừng tự gửi (bị giữ lại chờ shop bấm)
        $orderHeld = $this->makeOrder($customer, ['conversation_id' => 8112]);
        OrderCustomerNotice::query()->create([
            'order_id'        => $orderHeld->id,
            'conversation_id' => 8112,
            'type'            => OrderNoticeType::Completed->value,
            'status'          => OrderNoticeStatus::AwaitingApproval->value,
            'content'         => 'Đã giữ chờ shop',
            'content_key'     => 'completed:pickup',
            'scheduled_at'    => now()->subMinutes(10),
            'prepared_at'     => now(),
            'auto_send_at'    => null,
            'hold_reason'     => 'human_takeover',
        ]);

        // 3. Tin hệ thống tự gửi (sent_by = null) và tin nhân viên bấm gửi (sent_by = id)
        $orderSent = $this->makeOrder($customer, ['conversation_id' => 8113]);
        OrderCustomerNotice::query()->create([
            'order_id'        => $orderSent->id,
            'conversation_id' => 8113,
            'type'            => OrderNoticeType::Completed->value,
            'status'          => OrderNoticeStatus::Sent->value,
            'content'         => 'Hệ thống tự gửi',
            'content_key'     => 'completed:pickup',
            'scheduled_at'    => now()->subMinutes(20),
            'prepared_at'     => now()->subMinutes(10),
            'sent_at'         => now()->subMinutes(9),
            'sent_by'         => null,
            'message_id'      => 9801,
        ]);
        OrderCustomerNotice::query()->create([
            'order_id'        => $orderSent->id,
            'conversation_id' => 8113,
            'type'            => OrderNoticeType::Delivered->value,
            'status'          => OrderNoticeStatus::Sent->value,
            'content'         => 'Nhân viên bấm gửi',
            'content_key'     => 'delivered:308000:308000',
            'scheduled_at'    => now()->subMinutes(5),
            'prepared_at'     => now()->subMinute(),
            'sent_at'         => now(),
            'sent_by'         => $admin->id,
            'message_id'      => 9802,
        ]);

        $messenger = Mockery::mock(ConversationMessengerContract::class);
        $messenger->shouldReceive('deliveryStatuses')
            ->with(Mockery::type('array'))
            ->andReturn([
                9801 => ['status' => 'sent', 'error' => null],
                9802 => ['status' => 'sent', 'error' => null],
            ]);
        $this->app->instance(ConversationMessengerContract::class, $messenger);

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/order/customer-notices?order_id={$orderWaitingAuto->id}")
            ->assertOk()
            ->assertJsonPath('data.items.0.status_label', 'Chờ tự gửi')
            ->assertJsonPath('data.items.0.status_color', 'info')
            ->assertJsonPath('data.items.0.auto_send_at', $autoSendTime->toIso8601String())
            ->assertJsonPath('data.items.0.hold_reason_label', null)
            ->assertJsonPath('data.items.0.is_auto_sent', false)
            ->assertJsonPath('data.items.0.can_send', true)
            ->assertJsonPath('data.items.0.can_cancel', true);

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/order/customer-notices?order_id={$orderHeld->id}")
            ->assertOk()
            ->assertJsonPath('data.items.0.status_label', 'Chờ shop gửi')
            ->assertJsonPath('data.items.0.status_color', 'warning')
            ->assertJsonPath('data.items.0.auto_send_at', null)
            ->assertJsonPath('data.items.0.hold_reason_label', 'Đoạn chat đang để Nhân viên tiếp quản')
            ->assertJsonPath('data.items.0.is_auto_sent', false);

        $sentItems = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/order/customer-notices?order_id={$orderSent->id}")
            ->assertOk()
            ->json('data.items');

        $byType = array_column($sentItems, null, 'type');
        $this->assertTrue($byType[OrderNoticeType::Completed->value]['is_auto_sent']);
        $this->assertFalse($byType[OrderNoticeType::Delivered->value]['is_auto_sent']);

        // Kiểm chứng bảng ánh xạ nhãn holdReasonLabel đầy đủ các mã
        $this->assertNull(OrderCustomerNoticeComposer::holdReasonLabel(null));
        $this->assertNull(OrderCustomerNoticeComposer::holdReasonLabel('   '));
        $this->assertSame('Đoạn chat đang để AI Soạn nháp', OrderCustomerNoticeComposer::holdReasonLabel('ai_draft'));
        $this->assertSame('Phiếu giao không còn ở trạng thái Đã giao', OrderCustomerNoticeComposer::holdReasonLabel('delivery_reverted'));
        $this->assertSame('Đơn không còn ở trạng thái Hoàn thành', OrderCustomerNoticeComposer::holdReasonLabel('order_not_completed'));
        $this->assertSame('Kênh chat đang tắt', OrderCustomerNoticeComposer::holdReasonLabel('channel_inactive'));
        $this->assertSame('Kênh gửi tin chưa sẵn sàng', OrderCustomerNoticeComposer::holdReasonLabel('channel_unavailable'));
        $this->assertSame('Đã quá hạn trả lời miễn phí của kênh chat', OrderCustomerNoticeComposer::holdReasonLabel('reply_window_closed'));
        $this->assertSame('Hệ thống chưa tự gửi được', OrderCustomerNoticeComposer::holdReasonLabel('other_unknown_code'));
    }

    /**
     * CHỨC NĂNG: Case 12 — Gửi bị lỗi bất ngờ: tin không bị đánh dấu đã gửi, dừng tự gửi và để shop bấm,
     * lịch mỗi phút không thử lại mãi.
     */
    public function test_unexpected_failure_keeps_notice_unsent_and_stops_retrying(): void
    {
        $this->setNoticeModes(completed: 'auto');
        Carbon::setTestNow(Carbon::parse('2026-12-31 07:00:00', 'UTC'));

        $order = $this->makeOrder($this->makeCustomer('0909888112'), ['conversation_id' => 8121]);
        app(OrderService::class)->updateStatus($order, ['status' => OrderStatus::Completed->value]);
        $notice = OrderCustomerNotice::query()->where('order_id', $order->id)->firstOrFail();

        Carbon::setTestNow(Carbon::parse('2026-12-31 07:10:00', 'UTC'));
        app(OrderCustomerNoticePreparer::class)->prepare($notice->id);

        $messenger = Mockery::mock(ConversationMessengerContract::class);
        $messenger->shouldReceive('sendAutomatic')->once()->andThrow(new \RuntimeException('Mất kết nối'));
        $messenger->shouldReceive('notifyChanged')->once()->with(8121, 'order_notice_changed');
        $this->app->instance(ConversationMessengerContract::class, $messenger);

        // Queue đồng bộ của test gọi failed() rồi ném lại lỗi, giống worker thật khi hết lượt thử.
        try {
            AutoSendOrderCustomerNoticeJob::dispatchSync($notice->id);
            $this->fail('Job phải báo lỗi ra ngoài.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Mất kết nối', $e->getMessage());
        }

        $notice->refresh();
        $this->assertSame(OrderNoticeStatus::AwaitingApproval->value, $notice->status);
        $this->assertNull($notice->auto_send_at);
        $this->assertSame('send_failed', $notice->hold_reason);

        Queue::fake();
        $this->artisan('order:prepare-customer-notices')->assertExitCode(0);
        Queue::assertNothingPushed();
    }
}
