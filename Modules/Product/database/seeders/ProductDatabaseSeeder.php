<?php

namespace Modules\Product\Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductVariant;
use Modules\Product\Services\ProductService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Seeder tạo 10 sản phẩm mẫu thực tế cho module Product.
 * =====================================================================
 *
 * Bao gồm 6 sản phẩm đơn lẻ (SKU mặc định) và 4 sản phẩm có nhiều biến thể
 * (SKU, đơn vị tính, giá bán, MOQ riêng trên từng biến thể). Có kiểm tra
 * trùng SKU để chạy lại an toàn nhiều lần.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - run(): nạp 10 sản phẩm mẫu qua `ProductService::create()`.
 * =====================================================================
 */
class ProductDatabaseSeeder extends Seeder
{
    public function run(): void
    {
        /** @var ProductService $service */
        $service = app(ProductService::class);

        $items = [
            [
                'name'               => 'Hộp Giấy Ivory Đựng Mỹ Phẩm Cao Cấp',
                'sku'                => 'FAKE-HG-IVR-01',
                'short_description'  => 'Hộp giấy Ivory 350gsm in Offset 4 màu sắc nét, cán màng mờ chống trầy xước.',
                'description'        => 'Phù hợp đóng gói serum, kem dưỡng, nước hoa cao cấp. Hỗ trợ ép kim logo và bế nổi theo khuôn riêng.',
                'consultation_notes' => 'Miễn phí thiết kế khuôn bế với đơn hàng từ 500 hộp trở lên.',
                'price'              => 4800,
                'unit'               => 'hộp',
                'min_order_qty'      => 200,
                'stock_qty'          => 1500,
                'status'             => ProductStatus::Active->value,
                'has_variants'       => false,
                'is_featured'        => true,
                'new_categories'     => ['Hộp Giấy Cao Cấp'],
                'new_tags'           => ['ivory', 'hop-my-pham'],
            ],
            [
                'name'               => 'Hộp Giấy Kraft Nắp Gài Thân Thiện Môi Trường',
                'sku'                => 'FAKE-HG-KFT-02',
                'short_description'  => 'Hộp Kraft Nhật 300gsm màu nâu tự nhiên, phù hợp quà tặng và thực phẩm khô.',
                'description'        => 'Giấy Kraft bền dai, không tẩy trắng, dễ gấp gọn khi lưu kho và thân thiện môi trường.',
                'consultation_notes' => 'In tối đa 2 màu đen/đỏ trên nền Kraft để đạt độ tương phản đẹp nhất.',
                'price'              => 3500,
                'unit'               => 'hộp',
                'min_order_qty'      => 100,
                'stock_qty'          => 2400,
                'status'             => ProductStatus::Active->value,
                'has_variants'       => false,
                'is_featured'        => false,
                'new_categories'     => ['Hộp Giấy Cao Cấp'],
                'new_tags'           => ['kraft', 'bao-bi-xanh'],
            ],
            [
                'name'               => 'Túi Giấy Couche Quai Dù Cán Mờ',
                'sku'                => 'FAKE-TG-COU-03',
                'short_description'  => 'Túi giấy Couche 250gsm cán màng mờ sang trọng, đóng mắt cáo chắc chắn.',
                'description'        => 'Chuyên dùng cho shop thời trang, mỹ phẩm và quà tặng sự kiện doanh nghiệp.',
                'consultation_notes' => 'Tải trọng chịu lực tốt đến 2.5kg nhờ lót đáy carton cứng.',
                'price'              => 6200,
                'unit'               => 'túi',
                'min_order_qty'      => 100,
                'stock_qty'          => 800,
                'status'             => ProductStatus::Active->value,
                'has_variants'       => false,
                'is_featured'        => true,
                'new_categories'     => ['Túi Giấy & Bao Bì'],
                'new_tags'           => ['tui-giay', 'couche'],
            ],
            [
                'name'               => 'Tem Nhãn Decal Chống Nước Cán Bóng',
                'sku'                => 'FAKE-TN-DEC-04',
                'short_description'  => 'Decal nhựa PVC bế tròn hoặc chữ nhật theo yêu cầu, bám dính tốt trên chai lọ.',
                'description'        => 'Chống thấm nước tuyệt đối, không phai màu khi bảo quản ngăn mát hoặc tủ đông.',
                'consultation_notes' => 'Cắt demi sẵn trên tờ A3, khách hàng chỉ cần bóc dán nhanh gọn.',
                'price'              => 450,
                'unit'               => 'tờ',
                'min_order_qty'      => 500,
                'stock_qty'          => null,
                'status'             => ProductStatus::Active->value,
                'has_variants'       => false,
                'is_featured'        => false,
                'new_categories'     => ['Tem Nhãn & Decal'],
                'new_tags'           => ['decal', 'tem-chong-nuoc'],
            ],
            [
                'name'               => 'Catalogue Giới Thiệu Doanh Nghiệp A4 16 Trang',
                'sku'                => 'FAKE-CT-A416-05',
                'short_description'  => 'Bìa C250 cán mờ, ruột C150 in Offset sắc nét, bấm kim giữa chắc chắn.',
                'description'        => 'Thiết kế chuẩn nhận diện thương hiệu giúp trình bày hồ sơ năng lực và bảng giá chuyên nghiệp.',
                'consultation_notes' => 'Thời gian sản xuất tiêu chuẩn 3 - 4 ngày làm việc kể từ khi duyệt maket.',
                'price'              => 18500,
                'unit'               => 'cuốn',
                'min_order_qty'      => 50,
                'stock_qty'          => null,
                'status'             => ProductStatus::Active->value,
                'has_variants'       => false,
                'is_featured'        => false,
                'new_categories'     => ['Ấn Phẩm Văn Phòng'],
                'new_tags'           => ['catalogue', 'in-offset'],
            ],
            [
                'name'               => 'Tờ Rơi Quảng Cáo A5 In 2 Mặt',
                'sku'                => 'FAKE-TR-A52M-06',
                'short_description'  => 'Giấy Couche 150gsm bóng mịn, in 2 mặt full màu phục vụ khai trương và khuyến mãi.',
                'description'        => 'Giải pháp truyền thông chi phí tối ưu cho nhà hàng, spa, phòng khám và bán lẻ.',
                'consultation_notes' => 'Đơn từ 2.000 tờ sẽ có giá sỉ ưu đãi hơn 25%.',
                'price'              => 380,
                'unit'               => 'tờ',
                'min_order_qty'      => 1000,
                'stock_qty'          => null,
                'status'             => ProductStatus::Active->value,
                'has_variants'       => false,
                'is_featured'        => false,
                'new_categories'     => ['Ấn Phẩm Quảng Cáo'],
                'new_tags'           => ['to-roi', 'a5'],
            ],
            [
                'name'               => 'Ly Nhựa PP In Logo Thương Hiệu Trà Sữa',
                'sku'                => null,
                'short_description'  => 'Ly nhựa PP chịu nhiệt ép màng hoặc dùng nắp cầu/nắp bật, in 1-4 màu sắc nét.',
                'description'        => 'Đủ các dung tích phổ biến cho quán trà sữa, cà phê mang đi với mực in an toàn thực phẩm.',
                'consultation_notes' => 'Hỗ trợ lưu khuôn in cho các lần đặt tiếp theo với chi phí tốt.',
                'price'              => 0,
                'unit'               => 'cái',
                'min_order_qty'      => 500,
                'status'             => ProductStatus::Active->value,
                'has_variants'       => true,
                'is_featured'        => true,
                'new_categories'     => ['Bao Bì F&B'],
                'new_tags'           => ['ly-nhua', 'tra-sua'],
                'variants'           => [
                    [
                        'name'          => 'Size 360ml (Nắp bằng/Ép màng)',
                        'sku'           => 'FAKE-LY-PP-360',
                        'price'         => 950,
                        'unit'          => 'cái',
                        'min_order_qty' => 1000,
                        'stock_qty'     => 10000,
                        'is_active'     => true,
                    ],
                    [
                        'name'          => 'Size 500ml (Tiêu chuẩn)',
                        'sku'           => 'FAKE-LY-PP-500',
                        'price'         => 1150,
                        'unit'          => 'cái',
                        'min_order_qty' => 1000,
                        'stock_qty'     => 15000,
                        'is_active'     => true,
                    ],
                    [
                        'name'          => 'Size 700ml (Khổng lồ)',
                        'sku'           => 'FAKE-LY-PP-700',
                        'price'         => 1450,
                        'unit'          => 'cái',
                        'min_order_qty' => 1000,
                        'stock_qty'     => 8000,
                        'is_active'     => true,
                    ],
                ],
            ],
            [
                'name'               => 'Thùng Carton Đóng Hàng TMĐT 3 Lớp',
                'sku'                => null,
                'short_description'  => 'Thùng carton sóng E/B cứng cáp, tối ưu kích thước vận chuyển sàn thương mại điện tử.',
                'description'        => 'Sản xuất theo kích thước chuẩn giao hàng nhanh, có thể in flexo logo 1 màu bên hông.',
                'consultation_notes' => 'Giao hàng gấp trong ngày tại nội thành cho các mã có sẵn kho.',
                'price'              => 0,
                'unit'               => 'thùng',
                'min_order_qty'      => 50,
                'status'             => ProductStatus::Active->value,
                'has_variants'       => true,
                'is_featured'        => false,
                'new_categories'     => ['Thùng Carton & Đóng Gói'],
                'new_tags'           => ['carton', 'tmdt'],
                'variants'           => [
                    [
                        'name'          => 'Size S • 20x15x10 cm',
                        'sku'           => 'FAKE-CTN-S2015',
                        'price'         => 3200,
                        'unit'          => 'thùng',
                        'min_order_qty' => 50,
                        'stock_qty'     => 1200,
                        'is_active'     => true,
                    ],
                    [
                        'name'          => 'Size M • 30x20x15 cm',
                        'sku'           => 'FAKE-CTN-M3020',
                        'price'         => 5400,
                        'unit'          => 'thùng',
                        'min_order_qty' => 50,
                        'stock_qty'     => 900,
                        'is_active'     => true,
                    ],
                    [
                        'name'          => 'Size L • 40x30x20 cm',
                        'sku'           => 'FAKE-CTN-L4030',
                        'price'         => 8900,
                        'unit'          => 'thùng',
                        'min_order_qty' => 30,
                        'stock_qty'     => 500,
                        'is_active'     => true,
                    ],
                ],
            ],
            [
                'name'               => 'Danh Thiếp / Namecard Doanh Nhân',
                'sku'                => null,
                'short_description'  => 'Đóng hộp nhựa cứng 100 tấm/hộp, tùy chọn giấy Couche 300gsm hoặc giấy mỹ thuật ép kim.',
                'description'        => 'In sắc nét chuẩn hệ màu CMYK, đường cắt phẳng mịn không xơ mép.',
                'consultation_notes' => 'Khách đặt theo hộp; mỗi hộp gồm đúng 100 danh thiếp cùng 1 nội dung.',
                'price'              => 0,
                'unit'               => 'hộp',
                'min_order_qty'      => 2,
                'status'             => ProductStatus::Active->value,
                'has_variants'       => true,
                'is_featured'        => false,
                'new_categories'     => ['Ấn Phẩm Văn Phòng'],
                'new_tags'           => ['namecard', 'danh-thiep'],
                'variants'           => [
                    [
                        'name'          => 'C300 Cán Mờ (100 tờ/hộp)',
                        'sku'           => 'FAKE-NC-C300',
                        'price'         => 55000,
                        'unit'          => 'hộp',
                        'min_order_qty' => 2,
                        'stock_qty'     => null,
                        'is_active'     => true,
                    ],
                    [
                        'name'          => 'Giấy Mỹ Thuật Gân (100 tờ/hộp)',
                        'sku'           => 'FAKE-NC-MYTHUAT',
                        'price'         => 110000,
                        'unit'          => 'hộp',
                        'min_order_qty' => 2,
                        'stock_qty'     => null,
                        'is_active'     => true,
                    ],
                    [
                        'name'          => 'Bo Góc Ép Kim Nhũ Vàng (100 tờ/hộp)',
                        'sku'           => 'FAKE-NC-EPKIM',
                        'price'         => 185000,
                        'unit'          => 'hộp',
                        'min_order_qty' => 2,
                        'stock_qty'     => null,
                        'is_active'     => true,
                    ],
                ],
            ],
            [
                'name'               => 'Túi Zip Kraft Ghép Cửa Sổ Đựng Cà Phê & Trà',
                'sku'                => null,
                'short_description'  => 'Túi đáy đứng có khóa zip tiện lợi, lớp lót thực phẩm giữ hương thơm lâu dài.',
                'description'        => 'Phù hợp đóng gói hạt cà phê rang xay, trà khô, granola và các loại hạt dinh dưỡng.',
                'consultation_notes' => 'Có thể đặt trơn kèm dán decal hoặc in trực tiếp lên túi từ 500 túi.',
                'price'              => 0,
                'unit'               => 'túi',
                'min_order_qty'      => 100,
                'status'             => ProductStatus::Active->value,
                'has_variants'       => true,
                'is_featured'        => true,
                'new_categories'     => ['Túi Giấy & Bao Bì'],
                'new_tags'           => ['tui-zip', 'ca-phe'],
                'variants'           => [
                    [
                        'name'          => 'Quy cách 100g (12x20 cm)',
                        'sku'           => 'FAKE-ZIP-100G',
                        'price'         => 1800,
                        'unit'          => 'túi',
                        'min_order_qty' => 200,
                        'stock_qty'     => 3000,
                        'is_active'     => true,
                    ],
                    [
                        'name'          => 'Quy cách 250g (15x22 cm)',
                        'sku'           => 'FAKE-ZIP-250G',
                        'price'         => 2400,
                        'unit'          => 'túi',
                        'min_order_qty' => 100,
                        'stock_qty'     => 2500,
                        'is_active'     => true,
                    ],
                    [
                        'name'          => 'Quy cách 500g (18x26 cm)',
                        'sku'           => 'FAKE-ZIP-500G',
                        'price'         => 3100,
                        'unit'          => 'túi',
                        'min_order_qty' => 100,
                        'stock_qty'     => 1800,
                        'is_active'     => true,
                    ],
                ],
            ],
        ];

        foreach ($items as $item) {
            if (! empty($item['sku']) && Product::withTrashed()->where('sku', $item['sku'])->exists()) {
                continue;
            }

            if (! empty($item['variants'])) {
                $variantSkus = array_filter(array_column($item['variants'], 'sku'));
                if ($variantSkus !== [] && ProductVariant::query()->whereIn('sku', $variantSkus)->exists()) {
                    continue;
                }
            }

            $service->create($item);
        }
    }
}
