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
 * CHỨC NĂNG FILE: Tạo 10 đơn hàng mẫu đa dạng trạng thái, loại đơn & thanh toán/giao hàng.
 * =====================================================================
 *
 * Dùng `OrderService` và `OrderWorkflowService` để dữ liệu mẫu khớp 100%
 * với bảng `code_sequences`, `service_fee`, `CustomerStock`, `Payment` và `Shipment`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - run(): tạo 10 đơn hàng mẫu phủ đủ `Đơn mới`, `Đang xử lý`, `Hoàn thành`, `Đã hủy`,
 *   cả `one_time` và `consignment`, độc lập thu tiền / giao hàng.
 * =====================================================================
 */
class OrderSampleSeeder extends Seeder
{
    /**
     * CHỨC NĂNG: Chạy seed 10 đơn hàng mẫu gắn với Customer & Product có sẵn trong DB.
     */
    public function run(): void
    {
        $orderService = app(OrderService::class);
        $workflowService = app(OrderWorkflowService::class);

        $customers = Customer::query()->orderBy('id')->take(10)->get()->values();
        $products = Product::with(['variants' => fn ($q) => $q->orderBy('id')])
            ->orderBy('id')
            ->take(10)
            ->get()
            ->keyBy('id');

        if ($customers->isEmpty() || $products->isEmpty()) {
            $this->command?->warn('Cần có dữ liệu Customer và Product trước khi seed Order mẫu.');

            return;
        }

        $pickCustomer = static fn (int $idx): Customer => $customers->get($idx % $customers->count());
        $p = static fn (int $id): Product => $products->get($id) ?? $products->first();

        $variantItem = static function (Product $product, int $variantIndex, int $qty, ?string $spec = null): array {
            $v = $product->variants->get($variantIndex);

            return [
                'product_id'          => $product->id,
                'product_variant_id'  => $v?->id,
                'quantity'            => $qty,
                'specifications_note' => $spec,
            ];
        };

        $simpleItem = static fn (Product $product, int $qty, ?string $spec = null): array => [
            'product_id'          => $product->id,
            'quantity'            => $qty,
            'specifications_note' => $spec,
        ];

        $specs = [
            [
                'customer' => $pickCustomer(0),
                'payload'  => [
                    'order_type'           => OrderType::OneTime->value,
                    'status'               => OrderStatus::Pending->value,
                    'payment_status'       => OrderPaymentStatus::Unpaid->value,
                    'payment_method'       => OrderPaymentMethod::BankTransfer->value,
                    'source'               => OrderSource::OmniInbox->value,
                    'shipping_method'      => 'local_courier',
                    'shipping_fee'         => 35000,
                    'discount_amount'      => 50000,
                    'expected_delivery_at' => now()->addDays(2)->toDateString(),
                    'note'                 => 'Giao giờ hành chính, gọi trước 30 phút.',
                    'items'                => [
                        $variantItem($p(7), 0, 500, 'In logo 1 màu mặt trước'),
                        $variantItem($p(7), 1, 500, 'In logo 2 màu mặt trước'),
                    ],
                ],
            ],
            [
                'customer' => $pickCustomer(1),
                'payload'  => [
                    'order_type'           => OrderType::Consignment->value,
                    'status'               => OrderStatus::Pending->value,
                    'payment_status'       => OrderPaymentStatus::Unpaid->value,
                    'payment_method'       => OrderPaymentMethod::BankTransfer->value,
                    'shipping_method'      => 'freight',
                    'expected_delivery_at' => now()->addDays(5)->toDateString(),
                    'note'                 => 'Đơn ký gửi quán trà sữa, nhập kho lấy dần.',
                    'items'                => [
                        $variantItem($p(7), 2, 2000, 'In logo thương hiệu 2 mặt'),
                    ],
                ],
            ],
            [
                'customer' => $pickCustomer(2),
                'payload'  => [
                    'order_type'           => OrderType::OneTime->value,
                    'status'               => OrderStatus::Processing->value,
                    'payment_status'       => OrderPaymentStatus::Unpaid->value,
                    'payment_method'       => OrderPaymentMethod::Cash->value,
                    'shipping_method'      => 'express',
                    'shipping_fee'         => 40000,
                    'expected_delivery_at' => now()->addDays(1)->toDateString(),
                    'note'                 => 'Đang chạy máy cắt bế hộp mỹ phẩm.',
                    'items'                => [
                        $simpleItem($p(1), 200),
                        $simpleItem($p(4), 500),
                    ],
                ],
            ],
            [
                'customer' => $pickCustomer(3),
                'payload'  => [
                    'order_type'           => OrderType::Consignment->value,
                    'status'               => OrderStatus::Processing->value,
                    'payment_status'       => OrderPaymentStatus::Unpaid->value,
                    'payment_method'       => OrderPaymentMethod::BankTransfer->value,
                    'shipping_method'      => 'freight',
                    'expected_delivery_at' => now()->addDays(4)->toDateString(),
                    'note'                 => 'Đang gia công ghép màng cửa sổ túi zip.',
                    'items'                => [
                        $variantItem($p(10), 1, 500),
                        $variantItem($p(10), 2, 300),
                    ],
                ],
            ],
            [
                'customer' => $pickCustomer(4),
                'payload'  => [
                    'order_type'           => OrderType::OneTime->value,
                    'status'               => OrderStatus::Completed->value,
                    'payment_status'       => OrderPaymentStatus::Unpaid->value,
                    'payment_method'       => OrderPaymentMethod::Cash->value,
                    'shipping_method'      => 'local_courier',
                    'shipping_fee'         => 25000,
                    'expected_delivery_at' => now()->addDay()->toDateString(),
                    'note'                 => 'Đã xong hàng, chờ giao và thu COD.',
                    'items'                => [
                        $simpleItem($p(2), 150),
                    ],
                ],
            ],
            [
                'customer' => $pickCustomer(5),
                'payload'  => [
                    'order_type'           => OrderType::OneTime->value,
                    'status'               => OrderStatus::Completed->value,
                    'payment_status'       => OrderPaymentStatus::Unpaid->value,
                    'payment_method'       => OrderPaymentMethod::BankTransfer->value,
                    'shipping_method'      => 'express',
                    'shipping_fee'         => 30000,
                    'expected_delivery_at' => now()->toDateString(),
                    'note'                 => 'Đã giao hàng trước, khách công nợ cuối tuần.',
                    'items'                => [
                        $simpleItem($p(3), 100),
                    ],
                ],
                'confirm_delivery' => true,
            ],
            [
                'customer' => $pickCustomer(6),
                'payload'  => [
                    'order_type'           => OrderType::OneTime->value,
                    'status'               => OrderStatus::Completed->value,
                    'payment_status'       => OrderPaymentStatus::Unpaid->value,
                    'payment_method'       => OrderPaymentMethod::BankTransfer->value,
                    'shipping_method'      => 'local_courier',
                    'expected_delivery_at' => now()->addDay()->toDateString(),
                    'note'                 => 'Khách đã chuyển khoản đủ, chờ tài xế giao.',
                    'items'                => [
                        $variantItem($p(8), 0, 120),
                        $variantItem($p(8), 1, 80),
                    ],
                ],
                'collect_payment' => OrderPaymentMethod::BankTransfer->value,
            ],
            [
                'customer' => $pickCustomer(7),
                'payload'  => [
                    'order_type'           => OrderType::OneTime->value,
                    'status'               => OrderStatus::Completed->value,
                    'payment_status'       => OrderPaymentStatus::Unpaid->value,
                    'payment_method'       => OrderPaymentMethod::Cash->value,
                    'shipping_method'      => 'pickup',
                    'discount_amount'      => 20000,
                    'expected_delivery_at' => now()->subDay()->toDateString(),
                    'note'                 => 'Khách đã nhận tại xưởng và thanh toán tiền mặt.',
                    'items'                => [
                        $variantItem($p(9), 0, 10),
                        $variantItem($p(9), 2, 5),
                    ],
                ],
                'collect_payment'  => OrderPaymentMethod::Cash->value,
                'confirm_delivery' => true,
            ],
            [
                'customer' => $pickCustomer(8),
                'payload'  => [
                    'order_type'           => OrderType::Consignment->value,
                    'status'               => OrderStatus::Completed->value,
                    'payment_status'       => OrderPaymentStatus::Unpaid->value,
                    'payment_method'       => OrderPaymentMethod::BankTransfer->value,
                    'shipping_method'      => 'freight',
                    'expected_delivery_at' => now()->addDays(7)->toDateString(),
                    'note'                 => 'Đã nhập kho ký gửi 3.000 ly 500ml.',
                    'items'                => [
                        $variantItem($p(7), 1, 3000, 'In logo mực đen sắc nét'),
                    ],
                ],
                'collect_payment' => OrderPaymentMethod::BankTransfer->value,
            ],
            [
                'customer' => $pickCustomer(9),
                'payload'  => [
                    'order_type'           => OrderType::OneTime->value,
                    'status'               => OrderStatus::Cancelled->value,
                    'payment_status'       => OrderPaymentStatus::Unpaid->value,
                    'payment_method'       => OrderPaymentMethod::BankTransfer->value,
                    'shipping_method'      => 'express',
                    'cancel_reason'        => 'Khách thay đổi nội dung thiết kế catalogue.',
                    'expected_delivery_at' => now()->addDays(3)->toDateString(),
                    'items'                => [
                        $simpleItem($p(5), 50),
                    ],
                ],
            ],
        ];

        foreach ($specs as $spec) {
            $payload = array_merge($spec['payload'], [
                'customer_id' => $spec['customer']->id,
            ]);

            $order = $orderService->create($payload);

            if (! empty($spec['collect_payment'])) {
                $order = $workflowService->collectFullPayment($order, $spec['collect_payment']);
            }
            if (! empty($spec['confirm_delivery'])) {
                $workflowService->confirmDelivery($order);
            }
        }
    }
}
