<?php

namespace Modules\Customer\Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Customer\Models\Customer;
use Modules\Customer\Services\CustomerService;
use Modules\Media\Actions\StoreGeneratedMediaAction;
use Modules\Media\DTOs\StoreGeneratedMediaDto;
use Modules\Media\Models\MediaAsset;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Seeder tạo 10 khách hàng mẫu với đầy đủ mọi trường.
 * =====================================================================
 *
 * Sinh 10 hồ sơ khách hàng Việt Nam đầy đủ `name`, `phone`, `address`,
 * `note`, `is_active`, `last_order` và ảnh đại diện PNG lưu qua Media
 * (`folder = 'customers'`, slot `'customer.avatar'`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - run(): nạp danh sách 10 khách hàng mẫu qua `CustomerService::create()`.
 * - makeAvatarPngBytes(string $initials, array $rgb): vẽ ảnh PNG 256x256 bằng GD.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `CustomerService`, `StoreGeneratedMediaAction`.
 * - OUTPUT: 10 bản ghi `Customer` kèm `MediaAsset` avatar trong DB.
 * =====================================================================
 */
class CustomerSampleSeeder extends Seeder
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo 10 khách hàng mẫu với đầy đủ các field và avatar.
     * =====================================================================
     *
     * INPUT: không.
     * OUTPUT: void.
     * SIDE EFFECT: Ghi dữ liệu vào `customers`, `media_assets` và `media_asset_usages`.
     * =====================================================================
     */
    public function run(): void
    {
        /** @var CustomerService $customerService */
        $customerService = app(CustomerService::class);

        /** @var StoreGeneratedMediaAction $storeMedia */
        $storeMedia = app(StoreGeneratedMediaAction::class);

        $samples = [
            [
                'name'       => 'Nguyễn Thị Minh Châu',
                'phone'      => '0903 456 789',
                'address'    => '125 Nguyễn Huệ, Phường Bến Nghé, Quận 1, TP. Hồ Chí Minh',
                'note'       => 'Khách VIP đặt định kỳ hàng tháng, ưu tiên giao buổi sáng trước 11h.',
                'is_active'  => true,
                'last_order' => now()->subDays(1)->setTime(9, 45),
                'initials'   => 'MC',
                'rgb'        => [115, 103, 240],
            ],
            [
                'name'       => 'Trần Quốc Bảo',
                'phone'      => '0912 889 321',
                'address'    => '48 Tràng Tiền, Phường Tràng Tiền, Quận Hoàn Kiếm, Hà Nội',
                'note'       => 'Khách mua sỉ phụ kiện, xuất hóa đơn VAT theo thông tin công ty.',
                'is_active'  => true,
                'last_order' => now()->subDays(3)->setTime(15, 20),
                'initials'   => 'QB',
                'rgb'        => [40, 199, 111],
            ],
            [
                'name'       => 'Lê Thị Thanh Hằng',
                'phone'      => '0938 214 560',
                'address'    => '210 Bạch Đằng, Phường Hải Châu I, Quận Hải Châu, Đà Nẵng',
                'note'       => 'Quan tâm dòng sản phẩm chăm sóc da tự nhiên, hay đặt combo quà tặng.',
                'is_active'  => true,
                'last_order' => now()->subDays(5)->setTime(11, 10),
                'initials'   => 'TH',
                'rgb'        => [0, 207, 232],
            ],
            [
                'name'       => 'Phạm Hoàng Nam',
                'phone'      => '0368 034 219',
                'address'    => 'Số 18 Đại lộ Bình Dương, Phường Phú Hòa, TP. Thủ Dầu Một, Bình Dương',
                'note'       => 'Chủ shop phân phối khu vực Bình Dương, thanh toán chuyển khoản trước.',
                'is_active'  => true,
                'last_order' => now()->subDays(7)->setTime(16, 30),
                'initials'   => 'HN',
                'rgb'        => [255, 159, 67],
            ],
            [
                'name'       => 'Võ Ngọc Bích',
                'phone'      => '0977 512 840',
                'address'    => '74 Đường 30/4, Phường Xuân Khánh, Quận Ninh Kiều, Cần Thơ',
                'note'       => 'Liên hệ qua Zalo trước khi gửi hàng, không gọi điện vào giờ nghỉ trưa.',
                'is_active'  => true,
                'last_order' => now()->subDays(10)->setTime(14, 15),
                'initials'   => 'NB',
                'rgb'        => [234, 84, 85],
            ],
            [
                'name'       => 'Đặng Đức Anh',
                'phone'      => '0984 620 118',
                'address'    => '92 Lạch Tray, Phường Lạch Tray, Quận Ngô Quyền, Hải Phòng',
                'note'       => 'Khách mới chuyển đổi từ Facebook Ads, đã nhận 2 đơn dùng thử.',
                'is_active'  => true,
                'last_order' => now()->subDays(14)->setTime(10, 0),
                'initials'   => 'DA',
                'rgb'        => [102, 126, 234],
            ],
            [
                'name'       => 'Bùi Thị Thu Thảo',
                'phone'      => '0398 032 457',
                'address'    => '305 Phạm Văn Thuận, Phường Thống Nhất, TP. Biên Hòa, Đồng Nai',
                'note'       => 'Tạm ngưng nhập hàng cuối tháng để kiểm kê kho, hẹn gọi lại đầu tháng sau.',
                'is_active'  => false,
                'last_order' => now()->subDays(28)->setTime(17, 5),
                'initials'   => 'TT',
                'rgb'        => [130, 134, 139],
            ],
            [
                'name'       => 'Hoàng Gia Huy',
                'phone'      => '0905 731 994',
                'address'    => '62 Trần Phú, Phường Lộc Thọ, TP. Nha Trang, Khánh Hòa',
                'note'       => 'Khách hệ thống spa/resort, thường đặt số lượng lớn vào đầu tuần.',
                'is_active'  => true,
                'last_order' => now()->subDays(2)->setTime(8, 50),
                'initials'   => 'GH',
                'rgb'        => [16, 185, 129],
            ],
            [
                'name'       => 'Ngô Phương Linh',
                'phone'      => '0946 318 205',
                'address'    => '15 Phan Đình Phùng, Phường 1, TP. Đà Lạt, Lâm Đồng',
                'note'       => 'Yêu cầu đóng gói chống ẩm kỹ khi gửi tuyến xe Đà Lạt.',
                'is_active'  => true,
                'last_order' => now()->subDays(9)->setTime(13, 40),
                'initials'   => 'PL',
                'rgb'        => [236, 72, 153],
            ],
            [
                'name'       => 'Phan Văn Kiên',
                'phone'      => '0918 904 672',
                'address'    => '27 Lê Lợi, Phường Vĩnh Ninh, TP. Huế, Thừa Thiên Huế',
                'note'       => 'Chưa phản hồi chương trình ưu đãi quý IV, cần CSKH nhắn lại sau 2 tuần.',
                'is_active'  => false,
                'last_order' => now()->subDays(41)->setTime(19, 25),
                'initials'   => 'VK',
                'rgb'        => [100, 116, 139],
            ],
        ];

        foreach ($samples as $index => $item) {
            if (Customer::query()->where('name', $item['name'])->where('phone', $item['phone'])->exists()) {
                continue;
            }

            $pngBytes = $this->makeAvatarPngBytes($item['initials'], $item['rgb']);
            $slug = 'customer-avatar-' . ($index + 1);

            $asset = $storeMedia->executeContent(
                content: $pngBytes,
                dto: new StoreGeneratedMediaDto(
                    tmpPath: '',
                    kind: MediaAsset::KIND_IMAGE,
                    title: "Avatar {$item['name']}",
                    folder: 'customers',
                    visibility: MediaAsset::VISIBILITY_PUBLIC,
                    source: 'seeder',
                    altText: $item['name'],
                    fileName: "{$slug}.png",
                    mime: 'image/png',
                    dedupe: true,
                ),
            );

            $customerService->create([
                'name'            => $item['name'],
                'phone'           => $item['phone'],
                'address'         => $item['address'],
                'note'            => $item['note'],
                'is_active'       => $item['is_active'],
                'last_order'      => $item['last_order']->format('Y-m-d H:i:s'),
                'avatar_media_id' => $asset->id,
            ]);
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo ảnh avatar PNG 256x256 gọn nhẹ bằng PHP GD.
     * =====================================================================
     *
     * INPUT:
     * - $initials: 2 ký tự đại diện hiển thị giữa ảnh.
     * - $rgb: mảng [R, G, B] màu chủ đạo của avatar.
     *
     * OUTPUT: string (binary PNG).
     * SIDE EFFECT: không.
     * =====================================================================
     */
    private function makeAvatarPngBytes(string $initials, array $rgb): string
    {
        $size = 256;
        $img = imagecreatetruecolor($size, $size);

        [$r, $g, $b] = $rgb;
        $bgColor = imagecolorallocate($img, $r, $g, $b);
        $ringColor = imagecolorallocate($img, min(255, $r + 35), min(255, $g + 35), min(255, $b + 35));
        $white = imagecolorallocate($img, 255, 255, 255);

        imagefilledrectangle($img, 0, 0, $size, $size, $bgColor);
        imagefilledellipse($img, 128, 128, 188, 188, $ringColor);
        imagefilledellipse($img, 128, 128, 168, 168, $bgColor);

        // Vẽ 2 ký tự viết tắt căn giữa bằng font built-in cỡ lớn (font 5).
        $text = strtoupper(substr($initials, 0, 2));
        $font = 5;
        $charWidth = imagefontwidth($font);
        $charHeight = imagefontheight($font);
        $x = (int) (($size - ($charWidth * strlen($text))) / 2);
        $y = (int) (($size - $charHeight) / 2);
        imagestring($img, $font, $x, $y, $text, $white);

        ob_start();
        imagepng($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return $bytes;
    }
}
