<?php

namespace Modules\Order\Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Customer\Models\Customer;
use Modules\Order\Enums\OrderPaymentMethod;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderSource;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Enums\OrderType;
use Modules\Order\Services\OrderService;
use Modules\Order\Services\OrderWorkflowService;
use Modules\Product\Models\Product;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo thêm 50 đơn hàng mẫu đa dạng cho màn danh sách & báo cáo.
 * =====================================================================
 *
 * Sinh 50 đơn hàng mới qua `OrderService` và `OrderWorkflowService` để mã đơn tăng tuần tự
 * đúng chuẩn bảng `code_sequences`, tự tính `service_fee` khi có quy cách in, và đồng bộ
 * đầy đủ sang `CustomerStock`, `Payment`, `Shipping`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - run(): tạo 50 đơn hàng mẫu phân bổ đều qua các khách hàng, sản phẩm và trạng thái.
 * =====================================================================
 */
class OrderBulkSampleSeeder extends Seeder
{
    private const TOTAL_ORDERS = 50;

    /**
     * CHỨC NĂNG: Chạy seed 50 đơn hàng mẫu gắn với Customer & Product đang có trong DB.
     */
    public function run(): void
    {
        $orderService = app(OrderService::class);
        $workflowService = app(OrderWorkflowService::class);

        $customers = Customer::query()->orderBy('id')->get()->values();
        $products = Product::with(['variants' => fn ($q) => $q->orderBy('id')])
            ->orderBy('id')
            ->get()
            ->values();

        if ($customers->isEmpty() || $products->isEmpty()) {
            $this->command?->warn('Cần có dữ liệu Customer và Product trước khi seed 50 Order mẫu.');

            return;
        }

        $statuses = [
            OrderStatus::Pending->value,
            OrderStatus::Processing->value,
            OrderStatus::Completed->value,
            OrderStatus::Completed->value,
            OrderStatus::Cancelled->value,
        ];

        $shippingMethods = ['local_courier', 'express', 'freight', 'pickup'];
        $paymentMethods = [
            OrderPaymentMethod::BankTransfer->value,
            OrderPaymentMethod::Cash->value,
        ];
        $specNotes = [
            'In logo 1 màu mặt trước',
            'In logo 2 màu + cán màng mờ',
            'Ép kim thương hiệu mặt chính',
            'Đóng gói riêng từng xấp 50 cái',
            null,
            null,
        ];
        $cancelReasons = [
            'Khách hoãn lịch khai trương sang tháng sau',
            'Khách thay đổi kích thước và quy cách túi',
            'Khách gộp chung vào đơn ký gửi mới',
        ];
        $sampleNotes = [
            'Khách yêu cầu gọi trước khi giao 30 phút.',
            'Ưu tiên sản xuất kịp tiến độ khai trương.',
            'Hàng in theo file duyệt qua Zalo ngày hôm nay.',
            'Khách đặt định kỳ hàng tháng.',
            'Kiểm tra kỹ độ bám mực trước khi xuất xưởng.',
            'Giao ngoài giờ trưa hoặc cuối buổi chiều.',
        ];

        $productCount = $products->count();
        $customerCount = $customers->count();

        for ($i = 0; $i < self::TOTAL_ORDERS; $i++) {
            /** @var Customer $customer */
            $customer = $customers->get(($i * 3) % $customerCount);
            $isConsignment = $i % 3 === 1;
            $status = $statuses[$i % count($statuses)];
            $paymentMethod = $paymentMethods[$i % count($paymentMethods)];
            $shippingMethod = $isConsignment ? 'freight' : $shippingMethods[$i % count($shippingMethods)];

            $itemsCount = ($i % 2) + 1;
            $items = [];
            for ($j = 0; $j < $itemsCount; $j++) {
                /** @var Product $product */
                $product = $products->get(($i + ($j * 3)) % $productCount);
                $spec = $specNotes[($i + $j) % count($specNotes)];

                $availableVariants = $product->variants
                    ->filter(static fn ($v): bool => $v->stock_qty === null || (int) $v->stock_qty > 0)
                    ->values();
                $variant = $availableVariants->isNotEmpty()
                    ? $availableVariants->get($j % $availableVariants->count())
                    : $product->variants->first();

                $maxQty = $variant && $variant->stock_qty !== null
                    ? (int) $variant->stock_qty
                    : ($product->stock_qty !== null ? (int) $product->stock_qty : 1000);
                $baseQty = $isConsignment ? 300 + (($i % 5) * 100) : 40 + (($i % 6) * 25);
                $qty = max(5, min($baseQty, max(5, $maxQty)));

                $row = [
                    'product_id'          => $product->id,
                    'quantity'            => $qty,
                    'specifications_note' => $spec,
                ];
                if ($variant) {
                    $row['product_variant_id'] = $variant->id;
                }

                $items[] = $row;
            }

            $payload = [
                'customer_id'          => $customer->id,
                'order_type'           => $isConsignment ? OrderType::Consignment->value : OrderType::OneTime->value,
                'status'               => $status,
                'payment_status'       => OrderPaymentStatus::Unpaid->value,
                'payment_method'       => $paymentMethod,
                'source'               => $i % 4 === 0 ? OrderSource::OmniInbox->value : OrderSource::Admin->value,
                'shipping_method'      => $shippingMethod,
                'shipping_fee'         => $isConsignment || $shippingMethod === 'pickup' ? 0 : (20000 + (($i % 4) * 5000)),
                'discount_amount'      => $i % 5 === 0 ? 25000 : 0,
                'expected_delivery_at' => now()->addDays(($i % 14) - 3)->toDateString(),
                'note'                 => $sampleNotes[$i % count($sampleNotes)],
                'items'                => $items,
            ];

            if ($status === OrderStatus::Cancelled->value) {
                $payload['cancel_reason'] = $cancelReasons[$i % count($cancelReasons)];
            }

            $order = $orderService->create($payload);

            if ($status === OrderStatus::Completed->value && ! $isConsignment) {
                if ($i % 2 === 0) {
                    $order = $workflowService->collectFullPayment($order, $paymentMethod);
                }
                if ($i % 4 === 2 || $i % 4 === 0) {
                    $workflowService->confirmDelivery($order);
                }
            }
        }
    }
}
