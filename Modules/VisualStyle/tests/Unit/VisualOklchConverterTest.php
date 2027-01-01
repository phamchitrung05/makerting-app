<?php

namespace Modules\VisualStyle\Tests\Unit;

use InvalidArgumentException;
use Modules\VisualStyle\Services\Harmony\VisualOklchConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra phép đổi màu và số đo OKLab.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - samples() / test_coordinates(): Đối chiếu các màu mẫu.
 * - test_round_trip(): Kiểm tra sai số từng kênh.
 * - test_gamut_mapping(): Kiểm tra nén độ rực.
 * - test_distances(): Đo cung ngắn và khoảng cách Euclid.
 * - test_invalid_hex(): Kiểm tra mã sai.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Màu đối chiếu, lưới sRGB và màu ngoài gam.
 * - OUTPUT: Kết quả kiểm tra của PHPUnit.
 * =====================================================================
 */
final class VisualOklchConverterTest extends TestCase
{
    /** Mẫu đối chiếu. Input: Không. Output: Mã hex và L, C, H dự kiến. */
    public static function samples(): array
    {
        return [
            ['#133458', 0.32, 0.075, 253],
            ['#4F8D9C', 0.61, 0.068, 215],
            ['#86C79A', 0.77, 0.093, 154],
            ['#EDF7BD', 0.95, 0.076, 116],
            ['#FFF', 1, 0, null],
            ['000', 0, 0, null],
            ['#808080', 0.60, 0, null],
        ];
    }

    /** Đối chiếu tọa độ. Input: Mã và số đo. Output: Sai số trong giới hạn làm tròn. */
    #[DataProvider('samples')]
    public function test_coordinates(string $hex, float $l, float $c, ?float $h): void
    {
        $color = (new VisualOklchConverter())->fromHex($hex);
        self::assertEqualsWithDelta($l, $color['l'], 0.005);
        self::assertEqualsWithDelta($c, $color['c'], 0.0006);
        if ($h !== null) {
            self::assertEqualsWithDelta($h, $color['h'], 0.5);
        }
    }

    /** Đổi hai chiều. Input: Lưới 16³ màu gồm cả biên gam. Output: Lệch tối đa một đơn vị mỗi kênh. */
    public function test_round_trip(): void
    {
        $converter = new VisualOklchConverter();
        $levels = range(0, 255, 17);
        foreach ($levels as $r) {
            foreach ($levels as $g) {
                foreach ($levels as $b) {
                    $hex = sprintf('#%02X%02X%02X', $r, $g, $b);
                    $actual = $converter->toHex(...$converter->fromHex($hex));
                    foreach ([$r, $g, $b] as $i => $channel) {
                        self::assertEqualsWithDelta($channel, hexdec(substr($actual, 1 + 2 * $i, 2)), 1, $hex);
                    }
                }
            }
        }
    }

    /** Kiểm tra biên gam. Input: C quá lớn. Output: L và H ổn định, có một kênh chạm biên. */
    public function test_gamut_mapping(): void
    {
        $converter = new VisualOklchConverter();
        foreach ([-45, 30, 73, 155, 205, 270, 420] as $h) {
            $hex = $converter->toHex(0.65, 0.6, $h);
            self::assertMatchesRegularExpression('/^#[0-9A-F]{6}$/D', $hex);
            $channels = str_split(substr($hex, 1), 2);
            self::assertNotEmpty(array_intersect(['00', 'FF'], $channels));
            $color = $converter->fromHex($hex);
            self::assertEqualsWithDelta(0.65, $color['l'], 0.002);
            self::assertLessThan(0.6, $color['c']);
            self::assertLessThan(1.0, $converter->hueDifference($h, $color['h']));
        }
    }

    /** Đo khoảng cách. Input: Hai màu và các góc vượt vòng. Output: Đúng khoảng cách OKLab và góc nhỏ. */
    public function test_distances(): void
    {
        $converter = new VisualOklchConverter();
        self::assertEqualsWithDelta(0.470, $converter->distance('#133458', '#86C79A'), 0.001);
        self::assertSame(0.0, $converter->distance('#fff', 'FFFFFF'));
        self::assertSame(20.0, $converter->hueDifference(350, 10));
        self::assertSame(180.0, $converter->hueDifference(-90, 810));
        self::assertSame(0.0, $converter->hueDifference(720, 0));
    }

    /** Chặn mã sai. Input: Chuỗi không phải hex. Output: InvalidArgumentException. */
    public function test_invalid_hex(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new VisualOklchConverter())->fromHex('#ABCDE');
    }
}
