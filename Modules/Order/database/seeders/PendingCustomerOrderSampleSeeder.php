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
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductVariant;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo 20 khách hàng mẫu và 20 đơn hàng ở trạng thái Đơn mới (`pending`).
 * =====================================================================
 *
 * Dùng `OrderService::create()` để sinh mã đơn tuần tự chuẩn `code_sequences`,
 * snapshot đầy đủ thông tin SKU/giá bán vào `order_items`, tự tính `service_fee`
 * và đồng bộ mốc `last_order` trên từng `Customer`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - run(): tạo 20 `Customer` mẫu và 20 `Order` gắn kèm đều ở trạng thái `pending`.
 * =====================================================================
 */
class PendingCustomerOrderSampleSeeder extends Seeder
{
    /**
     * CHỨC NĂNG: Seed 20 khách hàng và 20 đơn hàng mới tạo (`pending`).
     * INPUT: không. OUTPUT: void.
     */
    public function run(): void
    {
        /** @var OrderService $orderService */
        $orderService = app(OrderService::class);

        $productsBySku = Product::query()
            ->whereNotNull('sku')
            ->get()
            ->keyBy('sku');

        $variantsBySku = ProductVariant::query()
            ->with('product')
            ->whereNotNull('sku')
            ->where('is_active', true)
            ->get()
            ->keyBy('sku');

        // Dự phòng nếu DB chưa có các mã FAKE-* thì lấy sản phẩm hợp lệ bất kỳ đang hoạt động.
        $fallbackProducts = Product::query()
            ->with(['variants' => static fn ($q) => $q->where('is_active', true)->whereNotNull('sku')->orderBy('id')])
            ->where(static function ($q): void {
                $q->whereNotNull('sku')
                    ->orWhereHas('variants', static fn ($vq) => $vq->where('is_active', true)->whereNotNull('sku'));
            })
            ->orderBy('id')
            ->get()
            ->values();

        if ($productsBySku->isEmpty() && $variantsBySku->isEmpty() && $fallbackProducts->isEmpty()) {
            $this->command?->warn('Chưa có sản phẩm/SKU hợp lệ trong DB để tạo đơn hàng mẫu.');

            return;
        }

        $resolveSkuItem = static function (string $sku, int $qty, ?string $spec, int $seedIdx) use ($variantsBySku, $productsBySku, $fallbackProducts): array {
            /** @var ?ProductVariant $variant */
            $variant = $variantsBySku->get($sku);
            if ($variant !== null) {
                return [
                    'product_id'          => (int) $variant->product_id,
                    'product_variant_id'  => (int) $variant->id,
                    'quantity'            => max($qty, (int) ($variant->min_order_qty ?: 1)),
                    'specifications_note' => $spec,
                ];
            }

            /** @var ?Product $product */
            $product = $productsBySku->get($sku);
            if ($product !== null) {
                return [
                    'product_id'          => (int) $product->id,
                    'quantity'            => max($qty, (int) ($product->min_order_qty ?: 1)),
                    'specifications_note' => $spec,
                ];
            }

            /** @var Product $fallback */
            $fallback = $fallbackProducts->get($seedIdx % $fallbackProducts->count());
            $fallbackVariant = $fallback->variants->first();

            return array_filter([
                'product_id'          => (int) $fallback->id,
                'product_variant_id'  => $fallbackVariant ? (int) $fallbackVariant->id : null,
                'quantity'            => max($qty, (int) ($fallbackVariant?->min_order_qty ?: $fallback->min_order_qty ?: 1)),
                'specifications_note' => $spec,
            ], static fn ($v): bool => $v !== null);
        };

        $customerRows = [
            ['name' => 'Tiệm Trà Chanh Phố Cổ',      'phone' => '0901234001', 'address' => '18 Nguyễn Huệ, TP. Quy Nhơn, Bình Định',       'note' => 'Khách sỉ quán đồ uống, đặt ly in định kỳ mỗi tháng.'],
            ['name' => 'Cửa Hàng Mỹ Phẩm Lá Xanh',    'phone' => '0912234002', 'address' => '245 Lê Hồng Phong, Quận 5, TP. HCM',            'note' => 'Ưu tiên hộp Ivory cán mờ, đóng thùng carton chống ẩm.'],
            ['name' => 'Tiệm Bánh Ngọt Mùa Thu',      'phone' => '0933234003', 'address' => '62 Trần Phú, TP. Nha Trang, Khánh Hòa',         'note' => 'Đặt hộp kraft và tem nhãn decal dán nắp hộp.'],
            ['name' => 'Xưởng Rang Xay Cà Phê Đồi',   'phone' => '0974234004', 'address' => '109 Phan Đình Phùng, TP. Đà Lạt, Lâm Đồng',     'note' => 'Dùng túi zip kraft có cửa sổ 250g và 500g.'],
            ['name' => 'Spa Dưỡng Sinh An Nhiên',     'phone' => '0985234005', 'address' => '44 Nguyễn Văn Linh, Hải Châu, Đà Nẵng',         'note' => 'Cần in namecard ép kim và catalogue dịch vụ mới.'],
            ['name' => 'Trà Sữa Mây Trắng',           'phone' => '0356234006', 'address' => '87 Hai Bà Trưng, Quận 1, TP. HCM',              'note' => 'Khách hỏi in 2 mặt ly 500ml và 700ml nắp cầu.'],
            ['name' => 'Shop Quà Tặng Góc Nhỏ',       'phone' => '0387234007', 'address' => '15 Lý Thường Kiệt, Hoàn Kiếm, Hà Nội',          'note' => 'Đặt túi giấy couche quai dù cho mùa lễ hội.'],
            ['name' => 'Nông Sản Sạch Cao Nguyên',    'phone' => '0778234008', 'address' => '312 Trường Chinh, TP. Pleiku, Gia Lai',         'note' => 'Đơn hàng đóng thùng carton kích thước M và L.'],
            ['name' => 'Phòng Khám Nha Khoa Nụ Cười', 'phone' => '0899234009', 'address' => '54 Cách Mạng Tháng 8, Ninh Kiều, Cần Thơ',      'note' => 'In tờ rơi A5 và danh thiếp C300 định kỳ hàng quý.'],
            ['name' => 'Tiệm Trà Sữa Nhà Đậu',        'phone' => '0904234010', 'address' => '128 Tăng Bạt Hổ, TP. Quy Nhơn, Bình Định',      'note' => 'Quan tâm gói ký gửi ly nhựa PP 360ml và 500ml.'],
            ['name' => 'Thương Hiệu Trà Hoa Mộc',     'phone' => '0915234011', 'address' => '76 Hùng Vương, TP. Huế, Thừa Thiên Huế',        'note' => 'Cần tư vấn tem chống nước cho hũ thủy tinh trà hoa.'],
            ['name' => 'Bánh Tráng Phơi Sương Cô Ba', 'phone' => '0936234012', 'address' => '210 Quang Trung, Gò Vấp, TP. HCM',              'note' => 'Đặt túi zip kraft 100g số lượng lớn bán online.'],
            ['name' => 'Salon Tóc Thảo Vy',           'phone' => '0977234013', 'address' => '93 Lê Lợi, TP. Vinh, Nghệ An',                  'note' => 'Đặt danh thiếp giấy mỹ thuật gân và voucher A5.'],
            ['name' => 'Cửa Hàng Đặc Sản Miền Trung', 'phone' => '0988234014', 'address' => '19 An Dương Vương, TP. Quy Nhơn, Bình Định',    'note' => 'Đặt thùng carton đóng hàng TMĐT gửi chuyển phát nhanh.'],
            ['name' => 'Học Viện Ngoại Ngữ Sao Mai',  'phone' => '0369234015', 'address' => '401 Cầu Giấy, Quận Cầu Giấy, Hà Nội',           'note' => 'In catalogue giới thiệu khóa học và tờ rơi tuyển sinh.'],
            ['name' => 'Tiệm Nước Ép Tươi Mát',       'phone' => '0391234016', 'address' => '68 Phan Chu Trinh, TP. Tam Kỳ, Quảng Nam',      'note' => 'Thử mẫu ly 500ml và tem decal dán cốc nhựa.'],
            ['name' => 'Nhà Thuốc Tâm Đức',           'phone' => '0792234017', 'address' => '145 Nguyễn Thái Học, TP. Long Xuyên, An Giang', 'note' => 'Đặt túi giấy couche và hộp giấy kraft đựng thực phẩm chức năng.'],
            ['name' => 'Studio Áo Cưới Hoàng Gia',    'phone' => '0863234018', 'address' => '28 Võ Thị Sáu, TP. Biên Hòa, Đồng Nai',         'note' => 'In catalogue bảng giá và namecard bo góc ép kim nhũ vàng.'],
            ['name' => 'Chuỗi Cà Phê Sáng Tạo',       'phone' => '0907234019', 'address' => '333 Điện Biên Phủ, Bình Thạnh, TP. HCM',        'note' => 'Đơn ký gửi ly PP 700ml cho 2 chi nhánh mới mở.'],
            ['name' => 'Mỹ Phẩm Thiên Nhiên An Lành', 'phone' => '0918234020', 'address' => '112 Trần Hưng Đạo, TP. Tuy Hòa, Phú Yên',       'note' => 'Đơn mới gồm hộp Ivory cao cấp và tem chống nước.'],
        ];

        $orderTemplates = [
            [['FAKE-LY-PP-360', 1000, 'In logo 1 màu mặt trước'], ['FAKE-LY-PP-500', 1000, 'In logo 1 màu mặt trước']],
            [['FAKE-HG-IVR-01', 300, 'Cán màng mờ chống trầy'], ['FAKE-CTN-S2015', 50, null]],
            [['FAKE-HG-KFT-02', 200, null], ['FAKE-TN-DEC-04', 1000, 'Bế tròn đường kính 5cm']],
            [['FAKE-ZIP-250G', 300, 'Dán tem thương hiệu mặt trước'], ['FAKE-ZIP-500G', 200, null]],
            [['FAKE-NC-EPKIM', 5, 'Ép kim vàng logo mặt chính'], ['FAKE-CT-A416-05', 50, 'Cán mờ bìa ngoài']],
            [['FAKE-LY-PP-500', 1500, 'In logo 2 màu mặt trước & sau'], ['FAKE-LY-PP-700', 1000, 'In logo 2 màu mặt trước & sau']],
            [['FAKE-TG-COU-03', 250, 'Xỏ dây dù màu kem'], ['FAKE-NC-C300', 4, null]],
            [['FAKE-CTN-M3020', 120, 'In mực đen logo góc phải'], ['FAKE-CTN-L4030', 60, null]],
            [['FAKE-TR-A52M-06', 2000, null], ['FAKE-NC-C300', 6, null]],
            [['FAKE-LY-PP-360', 2000, 'In logo xanh lá 1 mặt'], ['FAKE-LY-PP-500', 2000, 'In logo xanh lá 1 mặt']],
            [['FAKE-TN-DEC-04', 1500, 'Cắt bế demi theo viền'], ['FAKE-ZIP-100G', 400, null]],
            [['FAKE-ZIP-100G', 600, null], ['FAKE-CTN-S2015', 80, null]],
            [['FAKE-NC-MYTHUAT', 4, null], ['FAKE-TR-A52M-06', 1000, 'Gấp đôi khổ A5']],
            [['FAKE-CTN-M3020', 150, null], ['FAKE-CTN-L4030', 80, null]],
            [['FAKE-CT-A416-05', 100, 'Đóng kim giữa'], ['FAKE-TR-A52M-06', 3000, null]],
            [['FAKE-LY-PP-500', 1000, 'In 1 màu đen'], ['FAKE-TN-DEC-04', 500, null]],
            [['FAKE-TG-COU-03', 150, null], ['FAKE-HG-KFT-02', 300, null]],
            [['FAKE-CT-A416-05', 60, 'Giấy Couche 200gsm'], ['FAKE-NC-EPKIM', 3, 'Bo 4 góc']],
            [['FAKE-LY-PP-700', 2000, 'In 2 mặt theo file AI']],
            [['FAKE-HG-IVR-01', 400, 'Ép kim tên thương hiệu'], ['FAKE-TN-DEC-04', 1000, null]],
        ];

        $shippingMethods = ['express', 'local_courier', 'freight', 'pickup'];
        $paymentMethods = [OrderPaymentMethod::BankTransfer->value, OrderPaymentMethod::Cash->value];
        $sources = [OrderSource::Admin->value, OrderSource::OmniInbox->value];

        $createdCustomers = 0;
        $createdOrders = 0;

        foreach ($customerRows as $index => $row) {
            $customer = Customer::query()->where('phone', $row['phone'])->first();
            if ($customer === null) {
                $customer = Customer::query()->create([
                    'name'      => $row['name'],
                    'phone'     => $row['phone'],
                    'address'   => $row['address'],
                    'note'      => $row['note'],
                    'is_active' => true,
                ]);
                $createdCustomers++;
            }

            if ($customer->orders()->exists()) {
                continue;
            }

            $isConsignment = in_array($index, [5, 9, 18], true);
            $shippingMethod = $isConsignment ? 'freight' : $shippingMethods[$index % count($shippingMethods)];
            $items = [];
            foreach ($orderTemplates[$index] as $itemIdx => [$sku, $qty, $spec]) {
                $items[] = $resolveSkuItem($sku, $qty, $spec, $index + $itemIdx);
            }

            $orderService->create([
                'customer_id'          => $customer->id,
                'order_type'           => $isConsignment ? OrderType::Consignment->value : OrderType::OneTime->value,
                'status'               => OrderStatus::Pending->value,
                'payment_status'       => OrderPaymentStatus::Unpaid->value,
                'payment_method'       => $paymentMethods[$index % count($paymentMethods)],
                'source'               => $sources[$index % count($sources)],
                'shipping_method'      => $shippingMethod,
                'shipping_fee'         => ($isConsignment || $shippingMethod === 'pickup') ? 0 : (25000 + (($index % 4) * 5000)),
                'discount_amount'      => $index % 5 === 0 ? 30000 : 0,
                'expected_delivery_at' => now()->addDays(2 + ($index % 7))->toDateString(),
                'note'                 => 'Đơn mới tạo: ' . $row['note'],
                'items'                => $items,
            ]);

            $createdOrders++;
        }

        $this->command?->info(sprintf(
            'Đã tạo mới %d khách hàng và %d đơn hàng trạng thái Đơn mới (pending).',
            $createdCustomers,
            $createdOrders,
        ));
    }
}
