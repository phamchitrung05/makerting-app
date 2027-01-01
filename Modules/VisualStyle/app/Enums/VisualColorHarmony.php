<?php

namespace Modules\VisualStyle\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo chín kiểu phối trên vòng màu OKLCH.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - label(): Lấy tên kiểu phối.
 * - description(): Gợi ý mẫu thiết kế phù hợp.
 * - offsets(): Lấy các góc xoay theo thứ tự ưu tiên.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Kiểu phối màu.
 * - OUTPUT: Nhãn, mô tả và danh sách góc tính bằng độ.
 * =====================================================================
 */
enum VisualColorHarmony: string
{
    case analogous = 'analogous';
    case monochromatic = 'monochromatic';
    case triad = 'triad';
    case complementary = 'complementary';
    case split_complementary = 'split_complementary';
    case double_split = 'double_split';
    case square = 'square';
    case compound = 'compound';
    case shades = 'shades';

    /** CHỨC NĂNG: Lấy tên hiển thị. INPUT: Kiểu phối hiện tại. OUTPUT: Nhãn tiếng Việt. */
    public function label(): string
    {
        return match ($this) {
            self::analogous => 'Liền kề',
            self::monochromatic => 'Đơn sắc',
            self::triad => 'Bộ ba',
            self::complementary => 'Đối lập',
            self::split_complementary => 'Đối lập lệch',
            self::double_split => 'Đối lập lệch kép',
            self::square => 'Hình vuông',
            self::compound => 'Phức hợp',
            self::shades => 'Sắc độ',
        };
    }

    /** CHỨC NĂNG: Gợi ý ứng dụng. INPUT: Kiểu phối hiện tại. OUTPUT: Một câu tiếng Việt. */
    public function description(): string
    {
        return match ($this) {
            self::analogous => 'Hợp với nhãn mỹ phẩm cần chuyển màu nhẹ nhàng.',
            self::monochromatic => 'Hợp với bộ nhận diện lấy một màu thương hiệu làm chủ đạo.',
            self::triad => 'Hợp với bao bì đồ chơi cần ba mảng màu vui mắt.',
            self::complementary => 'Hợp với áp phích khuyến mãi cần làm nổi bật giá bán.',
            self::split_complementary => 'Hợp với thực đơn cần hai màu nhấn tương phản vừa phải.',
            self::double_split => 'Hợp với nhãn sản phẩm cần phân biệt nhiều hương vị.',
            self::square => 'Hợp với bản đồ sự kiện cần phân biệt bốn khu vực.',
            self::compound => 'Hợp với bìa tạp chí cần điểm nhấn trên các mảng màu gần nhau.',
            self::shades => 'Hợp với thiệp tối giản dùng độ sáng để tạo chiều sâu.',
        };
    }

    /** CHỨC NĂNG: Tra góc xoay. INPUT: Kiểu phối hiện tại. OUTPUT: Danh sách độ lệch từ góc gốc. */
    public function offsets(): array
    {
        return match ($this) {
            self::analogous => [-30, 30],
            self::monochromatic, self::shades => [],
            self::triad => [120, 240],
            self::complementary => [180],
            self::split_complementary => [150, 210],
            self::double_split => [-30, 30, 150, 210],
            self::square => [90, 180, 270],
            self::compound => [30, 150, 180],
        };
    }
}
