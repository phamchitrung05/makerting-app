<?php

namespace Modules\VisualStyle\Tests\Unit;

use InvalidArgumentException;
use Modules\VisualStyle\Services\Harmony\VisualOklchConverter;
use Modules\VisualStyle\Services\Harmony\VisualPaletteMainColorPicker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra thứ tự chọn và phương án bù màu chính.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - palettes() / test_pick(): Đối chiếu các nhánh xếp hạng.
 * - test_single_color(): Kiểm tra sắc độ bù.
 * - test_no_valid_color(): Kiểm tra lỗi thiếu màu.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Các hàng màu giả lập, có hoặc không có tỷ lệ.
 * - OUTPUT: Kết quả đối chiếu của PHPUnit.
 * =====================================================================
 */
final class VisualPaletteMainColorPickerTest extends TestCase
{
    /** Tạo tình huống chọn màu. Input: Không. Output: Các bảng màu và cặp dự kiến. */
    public static function palettes(): array
    {
        return [
            'diện tích và độ rực' => [[
                ['hex' => '#133458', 'ratio' => 0.4129], ['hex' => '#4F8D9C', 'ratio' => 0.306],
                ['hex' => '#86C79A', 'ratio' => 0.2125], ['hex' => '#EDF7BD', 'ratio' => 0.0622],
            ], ['#133458', '#86C79A']],
            'thiếu tỷ lệ và bỏ mã sai' => [[
                [], ['hex' => 'zzz'], ['hex' => ' f00 ', 'role' => 'text'], ['hex' => '#00f'],
            ], ['#0000FF', '#FF0000']],
            'bỏ màu quá gần trước khi lấy trung tính' => [[
                ['hex' => '#FFF'], ['hex' => '#133458'], ['hex' => '#143457'], ['hex' => '#4F8D9C'],
            ], ['#133458', '#4F8D9C']],
            'chỉ lệch góc' => [[
                ['hex' => '#CA6E8C', 'ratio' => 1], ['hex' => '#CE7162', 'ratio' => 0.2],
            ], ['#CA6E8C', '#CE7162']],
            'chỉ lệch độ sáng' => [[
                ['hex' => '#133458'], ['hex' => '#336699'],
            ], ['#336699', '#133458']],
            'một màu có sắc' => [[
                ['hex' => '#000', 'ratio' => 0.2], ['hex' => '#FF0000', 'ratio' => 0.001],
                ['hex' => '#EEEEEF', 'ratio' => 0.7], ['hex' => '#FFF', 'ratio' => 0.1],
            ], ['#FF0000', '#EEEEEF']],
            'chỉ có trung tính' => [[
                ['hex' => '#333'], ['hex' => '#333334', 'ratio' => 0], ['hex' => '#fff'],
            ], ['#333333', '#FFFFFF']],
            'đồng điểm giữ thứ tự' => [[
                ['hex' => '#F00', 'ratio' => 0], ['hex' => '#0F0', 'ratio' => 0], ['hex' => '#00F', 'ratio' => 0],
            ], ['#FF0000', '#00FF00']],
        ];
    }

    /** Chọn màu. Input: Các hàng và cặp mong đợi. Output: Đúng hai mã theo thứ tự. */
    #[DataProvider('palettes')]
    public function test_pick(array $rows, array $expected): void
    {
        self::assertSame($expected, (new VisualPaletteMainColorPicker())->pick($rows));
    }

    /** Tạo sắc độ bù. Input: Một màu phân biệt. Output: Giữ màu đầu và đủ chênh sáng. */
    public function test_single_color(): void
    {
        $converter = new VisualOklchConverter();
        foreach (['#FFFFFF', '#000000', '#133458', '#FF0000'] as $hex) {
            [$a, $b] = (new VisualPaletteMainColorPicker())->pick([['hex' => $hex], ['hex' => strtolower($hex)]]);
            self::assertSame($hex, $a);
            $first = $converter->fromHex($a);
            $second = $converter->fromHex($b);
            self::assertGreaterThanOrEqual(0.12, abs($first['l'] - $second['l']));
            if ($first['c'] > 0) {
                self::assertLessThan(2, $converter->hueDifference($first['h'], $second['h']));
            }
        }
    }

    /** Chặn dữ liệu rỗng sau lọc. Input: Mã sai và thiếu. Output: Lỗi tiếng Việt. */
    public function test_no_valid_color(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Không có mã màu hợp lệ');
        (new VisualPaletteMainColorPicker())->pick([[], ['hex' => null], ['hex' => '#12']]);
    }
}
