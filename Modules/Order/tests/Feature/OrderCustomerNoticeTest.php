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
use Modules\Order\Enums\OrderNoticeStatus;
use Modules\Order\Enums\OrderNoticeType;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Enums\OrderType;
use Modules\Order\Events\OrderCompleted;
use Modules\Order\Events\OrderDelivered;
use Modules\Order\Jobs\PrepareOrderCustomerNoticeJob;
use Modules\Order\Models\Order;
use Modules\Order\Models\OrderCustomerNotice;
use Modules\Order\Services\CustomerNotice\OrderCustomerNoticeActionService;
use Modules\Order\Services\CustomerNotice\OrderCustomerNoticePreparer;
use Modules\Order\Services\OrderQuoteImageService;
use Modules\Order\Services\OrderService;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test toàn diện cho luồng lưu, soạn và gửi tin đơn hàng (`OrderCustomerNotice`).
 * =====================================================================
 *
 * Kiểm chứng toàn bộ vòng đời tin thông báo đơn hàng cho khách:
 * 1. Lên lịch sau 10 phút khi Hoàn thành, chống sinh trùng, bỏ qua đơn không chat / ký gửi / tắt config / đã hủy.
 * 2. Đơn Hoàn thành rồi Đã giao -> tin `completed` thành `superseded` (trừ khi đã `sent`), lên lịch `delivered`.
 * 3. Command chỉ dispatch khi đến giờ; soạn đúng mẫu pickup / shipping / đã trả đủ / còn thiếu tiền kèm ảnh `208.000đ` / fallback khi lỗi tạo ảnh.
 * 4. Shop hủy tin trong lúc đang render ảnh ngoài transaction -> vẫn giữ `cancelled`.
 * 5. Gửi tin gọi `sendStaffApproved` đúng 1 lần; bấm lần 2 trả 422 và không gửi thêm.
 * 6. Thu thêm tiền sau khi soạn rồi bấm gửi -> 422, không gọi contract, lưu về `scheduled` và dispatch job soạn lại.
 * 7. Contract trả `ok=false` -> 422, giữ nguyên trạng thái `awaiting_approval`.
 * 8. Gửi thật `failed` -> `can_resend=true` và gửi lại được; gửi thật `sent` -> không gửi lại được.
 * 9. Hủy tin, lọc danh sách theo `conversation_id` / `order_id`, tra cứu `customer-conversations` và kiểm tra quyền 403.
 * =====================================================================
 */
class OrderCustomerNoticeTest extends TestCase
{
    use RefreshDatabase;

    /**
     * CHỨC NĂNG: Khởi tạo các quyền `order.*` trên guard `admin` trước mỗi test.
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
     * CHỨC NĂNG: Tạo user quản trị với danh sách quyền chỉ định.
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
            'name'      => 'Order Staff',
            'email'     => 'order-staff-' . uniqid() . '@example.com',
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
    private function makeCustomer(string $phone = '0909123456'): Customer
    {
        return Customer::query()->create([
            'name'      => 'Khách Tin Đơn Hàng',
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
            'order_code'      => 'ODR-NTC-' . strtoupper(uniqid()),
            'customer_id'     => $customer->id,
            'conversation_id' => 500,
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
     * CHỨC NĂNG: Case 1 — Hoàn thành tạo đúng 1 dòng `scheduled` sau 10 phút, gọi lại không sinh thêm;
     * đơn không có hội thoại, đơn ký gửi hoặc tắt config không tạo dòng.
     */
    public function test_completed_schedules_single_notice_after_10_minutes_and_skips_ineligible_orders(): void
    {
        $frozenNow = Carbon::parse('2026-12-31 10:00:00');
        Carbon::setTestNow($frozenNow);

        $customer = $this->makeCustomer();
        $eligibleOrder = $this->makeOrder($customer, [
            'conversation_id' => 501,
        ]);

        app(OrderService::class)->updateStatus($eligibleOrder, [
            'status' => OrderStatus::Completed->value,
        ]);

        $notices = OrderCustomerNotice::query()
            ->where('order_id', $eligibleOrder->id)
            ->get();

        $this->assertCount(1, $notices);
        /** @var OrderCustomerNotice $notice */
        $notice = $notices->first();
        $this->assertSame(OrderNoticeType::Completed->value, $notice->type);
        $this->assertSame(OrderNoticeStatus::Scheduled->value, $notice->status);
        $this->assertSame(501, $notice->conversation_id);
        $this->assertSame(
            $frozenNow->copy()->addMinutes(10)->toDateTimeString(),
            $notice->scheduled_at?->toDateTimeString(),
        );

        // Phát lại sự kiện OrderCompleted lần nữa -> không sinh thêm bản ghi
        OrderCompleted::dispatch(
            $eligibleOrder->id,
            (string) $eligibleOrder->order_code,
            OrderType::OneTime->value,
            $customer->id,
            null,
        );
        $this->assertSame(1, OrderCustomerNotice::query()->where('order_id', $eligibleOrder->id)->count());

        // Đơn không có đoạn chat -> không sinh dòng
        $noConversationOrder = $this->makeOrder($customer, [
            'conversation_id' => null,
        ]);
        app(OrderService::class)->updateStatus($noConversationOrder, [
            'status' => OrderStatus::Completed->value,
        ]);
        $this->assertSame(0, OrderCustomerNotice::query()->where('order_id', $noConversationOrder->id)->count());

        // Đơn ký gửi -> không sinh dòng
        $consignmentOrder = $this->makeOrder($customer, [
            'conversation_id' => 502,
            'order_type'      => OrderType::Consignment->value,
        ]);
        app(OrderService::class)->updateStatus($consignmentOrder, [
            'status' => OrderStatus::Completed->value,
        ]);
        $this->assertSame(0, OrderCustomerNotice::query()->where('order_id', $consignmentOrder->id)->count());

        // Tắt cấu hình -> không sinh dòng
        config(['order.customer_notices.enabled' => false]);
        $disabledOrder = $this->makeOrder($customer, [
            'conversation_id' => 503,
        ]);
        app(OrderService::class)->updateStatus($disabledOrder, [
            'status' => OrderStatus::Completed->value,
        ]);
        $this->assertSame(0, OrderCustomerNotice::query()->where('order_id', $disabledOrder->id)->count());

        Carbon::setTestNow();
    }

    /**
     * CHỨC NĂNG: Case 2 — Hoàn thành rồi Đã giao chuyển tin `completed` chưa gửi sang `superseded`,
     * lên lịch tin `delivered`, và giữ nguyên tin `completed` nếu đã `sent`.
     */
    public function test_delivered_supersedes_unsent_completed_notice_and_preserves_sent_completed_notice(): void
    {
        $customer = $this->makeCustomer('0909123457');

        // Đơn 1: completed đang scheduled -> chuyển thành superseded khi delivered
        $order1 = $this->makeOrder($customer, ['conversation_id' => 601]);
        app(OrderService::class)->updateStatus($order1, [
            'status' => OrderStatus::Completed->value,
        ]);

        OrderDelivered::dispatch($order1->id, 1);

        $completed1 = OrderCustomerNotice::query()
            ->where('order_id', $order1->id)
            ->where('type', OrderNoticeType::Completed->value)
            ->firstOrFail();
        $delivered1 = OrderCustomerNotice::query()
            ->where('order_id', $order1->id)
            ->where('type', OrderNoticeType::Delivered->value)
            ->firstOrFail();

        $this->assertSame(OrderNoticeStatus::Superseded->value, $completed1->status);
        $this->assertSame(OrderNoticeStatus::Scheduled->value, $delivered1->status);

        // Đơn 2: completed đã sent -> giữ nguyên sent khi delivered
        $order2 = $this->makeOrder($customer, ['conversation_id' => 602]);
        app(OrderService::class)->updateStatus($order2, [
            'status' => OrderStatus::Completed->value,
        ]);
        OrderCustomerNotice::query()
            ->where('order_id', $order2->id)
            ->where('type', OrderNoticeType::Completed->value)
            ->update([
                'status'     => OrderNoticeStatus::Sent->value,
                'sent_at'    => now(),
                'message_id' => 1234,
            ]);

        OrderDelivered::dispatch($order2->id, 1);

        $completed2 = OrderCustomerNotice::query()
            ->where('order_id', $order2->id)
            ->where('type', OrderNoticeType::Completed->value)
            ->firstOrFail();
        $delivered2 = OrderCustomerNotice::query()
            ->where('order_id', $order2->id)
            ->where('type', OrderNoticeType::Delivered->value)
            ->firstOrFail();

        $this->assertSame(OrderNoticeStatus::Sent->value, $completed2->status);
        $this->assertSame(OrderNoticeStatus::Scheduled->value, $delivered2->status);
    }

    /**
     * CHỨC NĂNG: Case 3 — Chưa đến giờ command không dispatch; đến giờ (`travel`) soạn đúng cho:
     * tới lấy, shop giao, đã trả đủ (không ảnh), còn thiếu 208.000đ (có ảnh), và lỗi tạo ảnh (fallback không có chữ mã QR, không ảnh).
     */
    public function test_command_respects_schedule_and_preparer_composes_all_templates_accurately(): void
    {
        $customer = $this->makeCustomer('0909123458');

        // 1. Đơn hoàn thành - khách tới lấy (shipping_method = 'pickup')
        $pickupOrder = $this->makeOrder($customer, [
            'conversation_id' => 701,
            'shipping_method' => 'pickup',
        ]);
        app(OrderService::class)->updateStatus($pickupOrder, ['status' => OrderStatus::Completed->value]);

        // 2. Đơn hoàn thành - shop giao (shipping_method = 'local_courier')
        $shippingOrder = $this->makeOrder($customer, [
            'conversation_id' => 702,
            'shipping_method' => 'local_courier',
        ]);
        app(OrderService::class)->updateStatus($shippingOrder, ['status' => OrderStatus::Completed->value]);

        // 3. Đơn đã giao - đã trả đủ (total = 308000, paid = 308000)
        $paidDeliveredOrder = $this->makeOrder($customer, [
            'conversation_id' => 703,
            'status'          => OrderStatus::Completed->value,
            'payment_status'  => 'paid',
            'total_amount'    => 308000,
            'paid_amount'     => 308000,
        ]);
        OrderDelivered::dispatch($paidDeliveredOrder->id, 1);

        // 4. Đơn đã giao - 308.000đ đã trả 100.000đ -> còn lại 208.000đ kèm ảnh
        $unpaidDeliveredOrder = $this->makeOrder($customer, [
            'order_code'      => 'ODR-DEBT-208',
            'conversation_id' => 704,
            'status'          => OrderStatus::Completed->value,
            'total_amount'    => 308000,
            'paid_amount'     => 100000,
        ]);
        OrderDelivered::dispatch($unpaidDeliveredOrder->id, 1);

        // 5. Đơn đã giao - còn thiếu tiền nhưng tạo ảnh lỗi
        $imageErrorOrder = $this->makeOrder($customer, [
            'order_code'      => 'ODR-NOCHROME-208',
            'conversation_id' => 705,
            'status'          => OrderStatus::Completed->value,
            'total_amount'    => 308000,
            'paid_amount'     => 100000,
        ]);
        OrderDelivered::dispatch($imageErrorOrder->id, 1);

        // Chưa đến giờ (mới qua 9 phút): command không dispatch job nào
        Queue::fake();
        $this->travel(9)->minutes();
        $this->artisan('order:prepare-customer-notices')->assertExitCode(0);
        Queue::assertNothingPushed();

        // Đến giờ (qua thêm 2 phút = 11 phút): command dispatch đủ 5 dòng
        $this->travel(2)->minutes();
        $this->artisan('order:prepare-customer-notices')->assertExitCode(0);
        Queue::assertPushed(PrepareOrderCustomerNoticeJob::class, 5);

        // Giả lập ImageService và Messenger để chạy Preparer thật cho cả 5 dòng
        $imageService = Mockery::mock(OrderQuoteImageService::class);
        $imageService->shouldReceive('buildDocumentFromOrder')
            ->once()
            ->with(Mockery::on(fn (Order $o): bool => $o->id === $unpaidDeliveredOrder->id), 'order')
            ->andReturn(['code' => 'ODR-DEBT-208']);
        $imageService->shouldReceive('renderAndStore')
            ->once()
            ->with(['code' => 'ODR-DEBT-208'], Mockery::on(fn (array $meta): bool => ($meta['mode'] ?? null) === 'order'))
            ->andReturn([
                'ok'             => true,
                'media_asset_id' => 555,
                'title'          => 'Phieu-ODR-DEBT-208.png',
                'url'            => 'https://cdn.example.test/orders/ODR-DEBT-208.png',
                'mime'           => 'image/png',
            ]);

        $imageService->shouldReceive('buildDocumentFromOrder')
            ->once()
            ->with(Mockery::on(fn (Order $o): bool => $o->id === $imageErrorOrder->id), 'order')
            ->andReturn(['code' => 'ODR-NOCHROME-208']);
        $imageService->shouldReceive('renderAndStore')
            ->once()
            ->with(['code' => 'ODR-NOCHROME-208'], Mockery::type('array'))
            ->andThrow(new RuntimeException('Không tìm thấy trình duyệt Chrome'));

        $this->app->instance(OrderQuoteImageService::class, $imageService);

        $messenger = Mockery::mock(ConversationMessengerContract::class);
        $messenger->shouldReceive('notifyChanged')
            ->times(5)
            ->with(Mockery::type('int'), 'order_notice_changed');
        $this->app->instance(ConversationMessengerContract::class, $messenger);

        $preparer = app(OrderCustomerNoticePreparer::class);
        foreach (OrderCustomerNotice::query()->pluck('id') as $id) {
            $preparer->prepare((int) $id);
        }

        // Kiểm chứng kết quả từng mẫu
        $pickupNotice = OrderCustomerNotice::query()->where('order_id', $pickupOrder->id)->firstOrFail();
        $this->assertSame(OrderNoticeStatus::AwaitingApproval->value, $pickupNotice->status);
        $this->assertSame('Dạ đơn của mình làm xong rồi ạ, mình ghé lấy lúc nào tiện nha.', $pickupNotice->content);
        $this->assertSame([], $pickupNotice->attachments_json);

        $shippingNotice = OrderCustomerNotice::query()->where('order_id', $shippingOrder->id)->firstOrFail();
        $this->assertSame(OrderNoticeStatus::AwaitingApproval->value, $shippingNotice->status);
        $this->assertSame('Dạ đơn của mình làm xong rồi ạ, bên em chuẩn bị giao cho mình nha.', $shippingNotice->content);
        $this->assertSame([], $shippingNotice->attachments_json);

        $paidNotice = OrderCustomerNotice::query()->where('order_id', $paidDeliveredOrder->id)->firstOrFail();
        $this->assertSame(OrderNoticeStatus::AwaitingApproval->value, $paidNotice->status);
        $this->assertSame('Dạ đơn của mình đã giao rồi ạ, em cảm ơn mình nhiều nha.', $paidNotice->content);
        $this->assertSame([], $paidNotice->attachments_json);

        $unpaidNotice = OrderCustomerNotice::query()->where('order_id', $unpaidDeliveredOrder->id)->firstOrFail();
        $this->assertSame(OrderNoticeStatus::AwaitingApproval->value, $unpaidNotice->status);
        $this->assertStringContainsString('208.000đ', (string) $unpaidNotice->content);
        $this->assertStringContainsString('mã QR', (string) $unpaidNotice->content);
        $this->assertCount(1, $unpaidNotice->attachments_json ?? []);
        $this->assertSame([
            'type'           => 'image',
            'media_asset_id' => 555,
            'url'            => 'https://cdn.example.test/orders/ODR-DEBT-208.png',
            'name'           => 'Phieu-ODR-DEBT-208.png',
            'mime'           => 'image/png',
        ], $unpaidNotice->attachments_json[0]);

        $fallbackNotice = OrderCustomerNotice::query()->where('order_id', $imageErrorOrder->id)->firstOrFail();
        $this->assertSame(OrderNoticeStatus::AwaitingApproval->value, $fallbackNotice->status);
        $this->assertStringContainsString('208.000đ', (string) $fallbackNotice->content);
        $this->assertStringNotContainsString('mã QR', (string) $fallbackNotice->content);
        $this->assertSame([], $fallbackNotice->attachments_json);
    }

    /**
     * CHỨC NĂNG: Case 4 — Shop bấm hủy trong lúc Preparer đang tạo ảnh ngoài transaction -> vẫn giữ `cancelled`.
     */
    public function test_cancelling_notice_while_image_is_rendering_keeps_cancelled_status(): void
    {
        $customer = $this->makeCustomer('0909123459');
        $order = $this->makeOrder($customer, [
            'conversation_id' => 710,
            'status'          => OrderStatus::Completed->value,
            'total_amount'    => 308000,
            'paid_amount'     => 100000,
        ]);

        OrderDelivered::dispatch($order->id, 1);
        $notice = OrderCustomerNotice::query()
            ->where('order_id', $order->id)
            ->where('type', OrderNoticeType::Delivered->value)
            ->firstOrFail();

        $this->travel(11)->minutes();

        $messenger = Mockery::mock(ConversationMessengerContract::class);
        $messenger->shouldReceive('notifyChanged')
            ->once()
            ->with(710, 'order_notice_changed');
        $this->app->instance(ConversationMessengerContract::class, $messenger);

        $imageService = Mockery::mock(OrderQuoteImageService::class);
        $imageService->shouldReceive('buildDocumentFromOrder')
            ->once()
            ->andReturn(['code' => $order->order_code]);
        $imageService->shouldReceive('renderAndStore')
            ->once()
            ->andReturnUsing(function () use ($notice): array {
                // Nhân viên bấm Hủy ngay trong lúc Chrome đang chụp ảnh đơn
                app(OrderCustomerNoticeActionService::class)->cancel($notice);

                return [
                    'ok'             => true,
                    'media_asset_id' => 999,
                    'title'          => 'Late-Image.png',
                    'url'            => 'https://cdn.example.test/late.png',
                    'mime'           => 'image/png',
                ];
            });
        $this->app->instance(OrderQuoteImageService::class, $imageService);

        app(OrderCustomerNoticePreparer::class)->prepare($notice->id);

        $fresh = $notice->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame(OrderNoticeStatus::Cancelled->value, $fresh->status);
        $this->assertNull($fresh->content);
        $this->assertNull($fresh->prepared_at);
    }

    /**
     * CHỨC NĂNG: Case 5 — Gửi tin gọi `sendStaffApproved` đúng 1 lần với nội dung và ảnh; bấm lần hai trả 422, không gửi thêm.
     */
    public function test_send_dispatches_once_with_content_and_attachments_and_blocks_second_click(): void
    {
        $admin = $this->makeAdmin();
        $customer = $this->makeCustomer('0909123460');
        $order = $this->makeOrder($customer, [
            'conversation_id' => 720,
            'status'          => OrderStatus::Completed->value,
            'total_amount'    => 308000,
            'paid_amount'     => 100000,
        ]);

        $expectedAttachments = [[
            'type'           => 'image',
            'media_asset_id' => 321,
            'url'            => 'https://cdn.example.test/order-321.png',
            'name'           => 'Don-321.png',
            'mime'           => 'image/png',
        ]];
        $expectedContent = 'Dạ đơn của mình đã giao rồi ạ. Phần còn lại là 208.000đ, mình chuyển khoản theo mã QR giúp em nha. Nếu mình đã thanh toán rồi thì bỏ qua tin này giúp em ạ.';

        $notice = OrderCustomerNotice::query()->create([
            'order_id'         => $order->id,
            'conversation_id'  => 720,
            'type'             => OrderNoticeType::Delivered->value,
            'status'           => OrderNoticeStatus::AwaitingApproval->value,
            'content'          => $expectedContent,
            'attachments_json' => $expectedAttachments,
            'content_key'      => 'delivered:308000:100000',
            'scheduled_at'     => now()->subMinutes(5),
            'prepared_at'      => now()->subMinute(),
        ]);

        $messenger = Mockery::mock(ConversationMessengerContract::class);
        $messenger->shouldReceive('sendStaffApproved')
            ->once()
            ->with(720, $expectedContent, $expectedAttachments, $admin->id)
            ->andReturn([
                'ok'         => true,
                'message_id' => 8001,
                'reason'     => null,
                'message'    => null,
            ]);
        $messenger->shouldReceive('notifyChanged')
            ->once()
            ->with(720, 'order_notice_changed');
        $messenger->shouldReceive('deliveryStatuses')
            ->with([8001])
            ->andReturn([
                8001 => ['status' => 'pending', 'error' => null],
            ]);
        $this->app->instance(ConversationMessengerContract::class, $messenger);

        $firstRes = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/order/customer-notices/{$notice->id}/send");

        $firstRes->assertOk()
            ->assertJsonPath('data.status', OrderNoticeStatus::Sent->value)
            ->assertJsonPath('data.status_label', 'Đang gửi')
            ->assertJsonPath('data.can_send', false)
            ->assertJsonPath('data.can_cancel', false)
            ->assertJsonPath('data.can_resend', false)
            ->assertJsonPath('data.attachments.0.url', 'https://cdn.example.test/order-321.png')
            ->assertJsonPath('data.attachments.0.name', 'Don-321.png');

        // Bấm gửi lần 2 -> 422 và không gọi sendStaffApproved thêm
        $secondRes = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/order/customer-notices/{$notice->id}/send");

        $secondRes->assertStatus(422)
            ->assertJsonValidationErrors(['notice']);
    }

    /**
     * CHỨC NĂNG: Case 6 — Thu thêm tiền (hoặc đơn bị hủy) sau khi soạn rồi bấm gửi -> 422,
     * không gọi contract, trạng thái mới (`scheduled` / `skipped`) được lưu vào DB và dispatch job soạn lại.
     */
    public function test_send_after_payment_changed_persists_scheduled_dispatches_job_and_returns_422(): void
    {
        $admin = $this->makeAdmin();
        $customer = $this->makeCustomer('0909123461');
        $order = $this->makeOrder($customer, [
            'conversation_id' => 730,
            'status'          => OrderStatus::Completed->value,
            'total_amount'    => 308000,
            'paid_amount'     => 100000,
        ]);

        $notice = OrderCustomerNotice::query()->create([
            'order_id'         => $order->id,
            'conversation_id'  => 730,
            'type'             => OrderNoticeType::Delivered->value,
            'status'           => OrderNoticeStatus::AwaitingApproval->value,
            'content'          => 'Bản soạn cũ khi còn nợ 208.000đ',
            'attachments_json' => [],
            'content_key'      => 'delivered:308000:100000',
            'scheduled_at'     => now()->subMinutes(10),
            'prepared_at'      => now()->subMinutes(2),
        ]);

        // Shop thu thêm 100.000đ sau khi tin đã soạn
        $order->update(['paid_amount' => 200000]);

        Queue::fake();
        $messenger = Mockery::mock(ConversationMessengerContract::class);
        $messenger->shouldNotReceive('sendStaffApproved');
        $messenger->shouldNotReceive('notifyChanged');
        $this->app->instance(ConversationMessengerContract::class, $messenger);

        $res = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/order/customer-notices/{$notice->id}/send");

        $res->assertStatus(422)
            ->assertJsonPath(
                'errors.notice.0',
                'Số tiền hoặc cách nhận hàng của đơn vừa thay đổi. Tin đang được soạn lại, mình xem lại rồi bấm gửi giúp em.',
            );

        $fresh = $notice->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame(OrderNoticeStatus::Scheduled->value, $fresh->status);

        Queue::assertPushed(
            PrepareOrderCustomerNoticeJob::class,
            fn (PrepareOrderCustomerNoticeJob $job): bool => $job->noticeId === $notice->id,
        );

        // Kiểm tra thêm: đơn bị hủy sau khi soạn rồi bấm gửi -> lưu skipped (không bị rollback bởi 422)
        $cancelledOrder = $this->makeOrder($customer, [
            'conversation_id' => 731,
            'status'          => OrderStatus::Cancelled->value,
        ]);
        $skipNotice = OrderCustomerNotice::query()->create([
            'order_id'         => $cancelledOrder->id,
            'conversation_id'  => 731,
            'type'             => OrderNoticeType::Completed->value,
            'status'           => OrderNoticeStatus::AwaitingApproval->value,
            'content'          => 'Tin của đơn vừa bị hủy',
            'attachments_json' => [],
            'content_key'      => 'completed:pickup',
            'scheduled_at'     => now()->subMinutes(10),
            'prepared_at'      => now()->subMinute(),
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/order/customer-notices/{$skipNotice->id}/send")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['notice']);

        $this->assertSame(OrderNoticeStatus::Skipped->value, $skipNotice->fresh()?->status);
        $this->assertSame('order_cancelled', $skipNotice->fresh()?->skip_reason);
    }

    /**
     * CHỨC NĂNG: Case 7 — Contract trả `ok=false` -> trả 422 với thông báo của contract, giữ nguyên `awaiting_approval`.
     */
    public function test_send_keeps_awaiting_approval_when_messenger_returns_not_ok(): void
    {
        $admin = $this->makeAdmin();
        $customer = $this->makeCustomer('0909123462');
        $order = $this->makeOrder($customer, [
            'conversation_id' => 740,
            'status'          => OrderStatus::Completed->value,
            'shipping_method' => 'pickup',
        ]);

        $notice = OrderCustomerNotice::query()->create([
            'order_id'         => $order->id,
            'conversation_id'  => 740,
            'type'             => OrderNoticeType::Completed->value,
            'status'           => OrderNoticeStatus::AwaitingApproval->value,
            'content'          => 'Dạ đơn của mình làm xong rồi ạ, mình ghé lấy lúc nào tiện nha.',
            'attachments_json' => [],
            'content_key'      => 'completed:pickup',
            'scheduled_at'     => now()->subMinutes(10),
            'prepared_at'      => now()->subMinute(),
        ]);

        $messenger = Mockery::mock(ConversationMessengerContract::class);
        $messenger->shouldReceive('sendStaffApproved')
            ->once()
            ->andReturn([
                'ok'         => false,
                'message_id' => null,
                'reason'     => 'channel_offline',
                'message'    => 'Tài khoản Zalo đang mất kết nối, vui lòng thử lại sau.',
            ]);
        $messenger->shouldNotReceive('notifyChanged');
        $this->app->instance(ConversationMessengerContract::class, $messenger);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/order/customer-notices/{$notice->id}/send")
            ->assertStatus(422)
            ->assertJsonPath('errors.notice.0', 'Tài khoản Zalo đang mất kết nối, vui lòng thử lại sau.');

        $this->assertSame(OrderNoticeStatus::AwaitingApproval->value, $notice->fresh()?->status);
    }

    /**
     * CHỨC NĂNG: Case 8 — Tin `sent` mà trạng thái gửi thật `failed` thì `can_resend=true` và gửi lại được;
     * khi gửi thật `sent` thì không gửi lại được.
     */
    public function test_failed_delivery_allows_resend_while_succeeded_delivery_blocks_resend(): void
    {
        $admin = $this->makeAdmin();
        $customer = $this->makeCustomer('0909123463');
        $order = $this->makeOrder($customer, [
            'conversation_id' => 750,
            'status'          => OrderStatus::Completed->value,
            'shipping_method' => 'pickup',
        ]);

        $notice = OrderCustomerNotice::query()->create([
            'order_id'         => $order->id,
            'conversation_id'  => 750,
            'type'             => OrderNoticeType::Completed->value,
            'status'           => OrderNoticeStatus::Sent->value,
            'content'          => 'Dạ đơn của mình làm xong rồi ạ, mình ghé lấy lúc nào tiện nha.',
            'attachments_json' => [],
            'content_key'      => 'completed:pickup',
            'scheduled_at'     => now()->subMinutes(20),
            'prepared_at'      => now()->subMinutes(10),
            'sent_at'          => now()->subMinutes(5),
            'sent_by'          => $admin->id,
            'message_id'       => 9100,
        ]);

        $messenger = Mockery::mock(ConversationMessengerContract::class);
        $messenger->shouldReceive('deliveryStatuses')
            ->with([9100])
            ->andReturn([
                9100 => ['status' => 'failed', 'error' => 'Zalo timeout'],
            ]);
        $messenger->shouldReceive('sendStaffApproved')
            ->once()
            ->with(750, $notice->content, [], $admin->id)
            ->andReturn([
                'ok'         => true,
                'message_id' => 9101,
                'reason'     => null,
                'message'    => null,
            ]);
        $messenger->shouldReceive('notifyChanged')
            ->once()
            ->with(750, 'order_notice_changed');
        $messenger->shouldReceive('deliveryStatuses')
            ->with([9101])
            ->andReturn([
                9101 => ['status' => 'sent', 'error' => null],
            ]);
        $this->app->instance(ConversationMessengerContract::class, $messenger);

        // Kiểm tra resource hiển thị Gửi lỗi + error + can_resend=true
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/order/customer-notices?order_id={$order->id}")
            ->assertOk()
            ->assertJsonPath('data.items.0.status_label', 'Gửi lỗi')
            ->assertJsonPath('data.items.0.status_color', 'error')
            ->assertJsonPath('data.items.0.delivery_status', 'failed')
            ->assertJsonPath('data.items.0.delivery_error', 'Zalo timeout')
            ->assertJsonPath('data.items.0.can_send', false)
            ->assertJsonPath('data.items.0.can_resend', true);

        // Gửi lại thành công -> nhận message_id mới 9101 (trạng thái gửi thật 'sent')
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/order/customer-notices/{$notice->id}/send")
            ->assertOk()
            ->assertJsonPath('data.status_label', 'Đã gửi')
            ->assertJsonPath('data.can_resend', false);

        $this->assertSame(9101, $notice->fresh()?->message_id);

        // Khi gửi thật đã là 'sent' -> bấm gửi lại bị chặn 422
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/order/customer-notices/{$notice->id}/send")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['notice']);
    }

    /**
     * CHỨC NĂNG: Case 9 — Hủy tin, lọc theo `conversation_id`, tra cứu `customer-conversations` và kiểm tra quyền 403.
     */
    public function test_cancel_filter_by_conversation_customer_conversations_and_permissions(): void
    {
        $admin = $this->makeAdmin();
        $viewerOnly = $this->makeAdmin(['order.view']);
        $noPermUser = $this->makeAdmin([]);
        $customer = $this->makeCustomer('0909123464');

        // 1. Tạo các đơn cùng hội thoại 777 để kiểm tra bộ lọc ?conversation_id=777
        $orderScheduled = $this->makeOrder($customer, ['conversation_id' => 777]);
        $nScheduled = OrderCustomerNotice::query()->create([
            'order_id'        => $orderScheduled->id,
            'conversation_id' => 777,
            'type'            => OrderNoticeType::Completed->value,
            'status'          => OrderNoticeStatus::Scheduled->value,
            'scheduled_at'    => now()->addMinutes(5),
        ]);

        $orderAwaiting = $this->makeOrder($customer, ['conversation_id' => 777]);
        $nAwaiting = OrderCustomerNotice::query()->create([
            'order_id'        => $orderAwaiting->id,
            'conversation_id' => 777,
            'type'            => OrderNoticeType::Delivered->value,
            'status'          => OrderNoticeStatus::AwaitingApproval->value,
            'content'         => 'Chờ duyệt gửi',
            'content_key'     => 'delivered:308000:100000',
            'scheduled_at'    => now()->subMinutes(10),
            'prepared_at'     => now()->subMinute(),
        ]);

        $orderSentFailedRecent = $this->makeOrder($customer, ['conversation_id' => 777]);
        $nFailedRecent = OrderCustomerNotice::query()->create([
            'order_id'        => $orderSentFailedRecent->id,
            'conversation_id' => 777,
            'type'            => OrderNoticeType::Completed->value,
            'status'          => OrderNoticeStatus::Sent->value,
            'content'         => 'Gửi lỗi 2 ngày trước',
            'scheduled_at'    => now()->subDays(2),
            'sent_at'         => now()->subDays(2),
            'message_id'      => 9501,
        ]);

        $orderSentOkRecent = $this->makeOrder($customer, ['conversation_id' => 777]);
        OrderCustomerNotice::query()->create([
            'order_id'        => $orderSentOkRecent->id,
            'conversation_id' => 777,
            'type'            => OrderNoticeType::Completed->value,
            'status'          => OrderNoticeStatus::Sent->value,
            'content'         => 'Đã gửi thành công',
            'scheduled_at'    => now()->subDay(),
            'sent_at'         => now()->subDay(),
            'message_id'      => 9502,
        ]);

        $orderSentFailedOld = $this->makeOrder($customer, ['conversation_id' => 777]);
        OrderCustomerNotice::query()->create([
            'order_id'        => $orderSentFailedOld->id,
            'conversation_id' => 777,
            'type'            => OrderNoticeType::Completed->value,
            'status'          => OrderNoticeStatus::Sent->value,
            'content'         => 'Gửi lỗi 9 ngày trước (quá 7 ngày)',
            'scheduled_at'    => now()->subDays(9),
            'sent_at'         => now()->subDays(9),
            'message_id'      => 9503,
        ]);

        $orderCancelled = $this->makeOrder($customer, ['conversation_id' => 777]);
        OrderCustomerNotice::query()->create([
            'order_id'        => $orderCancelled->id,
            'conversation_id' => 777,
            'type'            => OrderNoticeType::Completed->value,
            'status'          => OrderNoticeStatus::Cancelled->value,
            'scheduled_at'    => now()->subHour(),
        ]);

        // Khi chưa bind contract -> customer-conversations trả rỗng an toàn
        $this->actingAs($viewerOnly, 'sanctum')
            ->getJson("/api/v1/admin/order/customer-conversations?customer_id={$customer->id}&conversation_id=777")
            ->assertOk()
            ->assertJsonPath('data.items', [])
            ->assertJsonPath('data.current', null);

        // Bind contract mock
        $messenger = Mockery::mock(ConversationMessengerContract::class);
        $messenger->shouldReceive('deliveryStatuses')
            ->once()
            ->with(Mockery::on(static fn (array $ids): bool => count($ids) === 2 && in_array(9501, $ids, true) && in_array(9502, $ids, true)))
            ->andReturn([
                9501 => ['status' => 'failed', 'error' => 'Mất kết nối'],
                9502 => ['status' => 'sent', 'error' => null],
            ]);
        $messenger->shouldReceive('notifyChanged')
            ->once()
            ->with(777, 'order_notice_changed');
        $messenger->shouldReceive('conversationsForCustomer')
            ->once()
            ->with($customer->id)
            ->andReturn([
                ['id' => 777, 'label' => 'Zalo Khách Tin Đơn Hàng', 'platform' => 'zalo_personal', 'channel_name' => 'Zalo Shop', 'last_message_at' => '2026-12-31T10:00:00+07:00'],
            ]);
        $messenger->shouldReceive('describeConversation')
            ->once()
            ->with(777)
            ->andReturn(['id' => 777, 'label' => 'Zalo Khách Tin Đơn Hàng', 'platform' => 'zalo_personal', 'channel_name' => 'Zalo Shop', 'last_message_at' => '2026-12-31T10:00:00+07:00']);
        $this->app->instance(ConversationMessengerContract::class, $messenger);

        // Validation: truyền thiếu hoặc truyền cả order_id lẫn conversation_id -> 422
        $this->actingAs($viewerOnly, 'sanctum')
            ->getJson('/api/v1/admin/order/customer-notices')
            ->assertStatus(422);
        $this->actingAs($viewerOnly, 'sanctum')
            ->getJson("/api/v1/admin/order/customer-notices?order_id={$orderScheduled->id}&conversation_id=777")
            ->assertStatus(422);

        // Lọc theo conversation_id=777: chỉ còn đúng 3 tin cần chú ý, sắp xếp mới nhất trước
        $listRes = $this->actingAs($viewerOnly, 'sanctum')
            ->getJson('/api/v1/admin/order/customer-notices?conversation_id=777')
            ->assertOk();

        $returnedIds = array_column($listRes->json('data.items'), 'id');
        $this->assertSame([$nFailedRecent->id, $nAwaiting->id, $nScheduled->id], $returnedIds);

        // customer-conversations khi đã bind contract
        $this->actingAs($viewerOnly, 'sanctum')
            ->getJson("/api/v1/admin/order/customer-conversations?customer_id={$customer->id}&conversation_id=777")
            ->assertOk()
            ->assertJsonPath('data.items.0.id', 777)
            ->assertJsonPath('data.current.id', 777);

        // Hủy tin đang awaiting_approval -> 200 cancelled; hủy lại lần 2 -> 422
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/order/customer-notices/{$nAwaiting->id}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', OrderNoticeStatus::Cancelled->value)
            ->assertJsonPath('data.can_cancel', false);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/order/customer-notices/{$nAwaiting->id}/cancel")
            ->assertStatus(422);

        // Kiểm tra phân quyền 403
        $this->actingAs($viewerOnly, 'sanctum')
            ->postJson("/api/v1/admin/order/customer-notices/{$nScheduled->id}/send")
            ->assertStatus(403);
        $this->actingAs($viewerOnly, 'sanctum')
            ->postJson("/api/v1/admin/order/customer-notices/{$nScheduled->id}/cancel")
            ->assertStatus(403);

        $this->actingAs($noPermUser, 'sanctum')
            ->getJson('/api/v1/admin/order/customer-notices?conversation_id=777')
            ->assertStatus(403);
        $this->actingAs($noPermUser, 'sanctum')
            ->getJson("/api/v1/admin/order/customer-conversations?customer_id={$customer->id}")
            ->assertStatus(403);
    }

    /** CHỨC NĂNG: Đơn đã giao trước rồi mới bấm Hoàn thành thì không báo "làm xong" cho khách nữa. */
    public function test_completing_an_already_delivered_order_does_not_schedule_completed_notice(): void
    {
        $order = $this->makeOrder($this->makeCustomer('0909123477'), ['conversation_id' => 777]);

        OrderDelivered::dispatch($order->id, 1);
        app(OrderService::class)->updateStatus($order, ['status' => OrderStatus::Completed->value]);

        $this->assertSame(
            [OrderNoticeType::Delivered->value],
            OrderCustomerNotice::query()->where('order_id', $order->id)->pluck('type')->all(),
        );
    }

    /** CHỨC NĂNG: Đơn bị hoàn tiền trong lúc chờ 10 phút thì tin chuyển sang bỏ qua, không soạn nội dung. */
    public function test_preparer_skips_notice_when_order_was_refunded_while_waiting(): void
    {
        $order = $this->makeOrder($this->makeCustomer('0909123478'), ['conversation_id' => 778]);
        OrderDelivered::dispatch($order->id, 1);
        $order->update(['payment_status' => OrderPaymentStatus::Refunded->value]);

        $this->travel(11)->minutes();
        $notice = OrderCustomerNotice::query()->where('order_id', $order->id)->firstOrFail();
        app(OrderCustomerNoticePreparer::class)->prepare($notice->id);

        $notice->refresh();
        $this->assertSame(OrderNoticeStatus::Skipped->value, $notice->status);
        $this->assertSame('order_refunded', $notice->skip_reason);
        $this->assertNull($notice->content);
    }
}
