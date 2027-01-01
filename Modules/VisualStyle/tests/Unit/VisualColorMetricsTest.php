<?php

namespace Modules\VisualStyle\Tests\Unit;

use Modules\VisualStyle\Services\Imaging\VisualColorMetrics;
use PHPUnit\Framework\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra các phép đo sRGB và tên màu.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - test_hex_and_wcag(): Kiểm tra mã và WCAG.
 * - test_temperature_and_saturation(): Kiểm tra sắc và độ tươi.
 * - test_contrast(): Kiểm tra ưu tiên vai trò.
 * - test_names(): Kiểm tra tên tìm kiếm.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Dữ liệu bảng màu giả lập.
 * - OUTPUT: Kết quả đối chiếu của PHPUnit.
 * =====================================================================
 */
class VisualColorMetricsTest extends TestCase
{
    /** Kiểm tra mã và WCAG. Input: Mã ngắn, dài và sai. Output: Mã chuẩn, số đo và null. */
    public function test_hex_and_wcag(): void
    {
        $m = new VisualColorMetrics();
        foreach ([' #abc ', 'aBc', '#aabbcc', 'AABBCC'] as $value) {
            $this->assertSame('#AABBCC', $m->normalizeHex($value));
        }
        foreach ([null, [], 123, '#abcd', '##abc', 'zzzzzz', ''] as $value) {
            $this->assertNull($m->normalizeHex($value));
        }
        $this->assertSame(21.0, $m->contrastRatio('#FFF', '#000'));
        $this->assertSame(3.68, $m->contrastRatio('#1E88E5', '#FFFFFF'));
        $this->assertEqualsWithDelta(0.235415, $m->luminance('#1E88E5'), 0.000001);
        $this->assertEqualsWithDelta(0.003035, $m->luminance('#0A0A0A'), 0.000001);
        $this->assertSame(1.0, $m->chroma('#F00'));
        $this->assertSame(46 / 255, $m->chroma('#FFD1DC'));
    }

    /** Kiểm tra sắc và độ tươi. Input: Màu ở biên góc và tỷ lệ. Output: Phân loại có trọng số. */
    public function test_temperature_and_saturation(): void
    {
        $m = new VisualColorMetrics();
        $red = ['hex' => '#F00'];
        $blue = ['hex' => '#00F'];
        $pink = ['hex' => '#FFD1DC'];
        $gray = [['hex' => '#000'], ['hex' => '#888'], ['hex' => '#FFF']];
        foreach ([[], $gray, [$red, $blue], [$red + ['ratio' => 0.59], $blue + ['ratio' => 0.41]]] as $colors) {
            $this->assertSame('neutral', $m->temperature($colors));
        }
        $this->assertSame('warm', $m->temperature([$red + ['ratio' => 0.6], $blue + ['ratio' => 0.4]]));
        $this->assertSame('cool', $m->temperature([$pink, $blue]));
        $this->assertSame('cool', $m->temperature([['hex' => '#BDFC00']]));
        $this->assertSame('warm', $m->temperature([['hex' => '#FF00FF']]));
        $this->assertSame('muted', $m->saturation($gray));
        $this->assertSame('muted', $m->saturation([$pink]));
        $this->assertSame('vivid', $m->saturation([$red, ...$gray]));
        $this->assertSame('balanced', $m->saturation([$pink + ['ratio' => 0.8], $red + ['ratio' => 0.2]]));
        $this->assertSame('muted', $m->saturation([$red + ['ratio' => 0]]));
    }

    /** Kiểm tra ưu tiên vai trò. Input: Nền và chữ gần nhau. Output: Không dùng màu thứ ba nếu đủ cặp. */
    public function test_contrast(): void
    {
        $m = new VisualColorMetrics();
        $colors = [['hex' => '#FFF', 'role' => 'background'], ['hex' => '#EEE', 'role' => 'text']];
        $this->assertSame('muted', $m->contrast([...$colors, ['hex' => '#000']]));
        $this->assertSame('high', $m->contrast([$colors[0], ['hex' => '#000']]));
        $this->assertSame('low', $m->contrast([['hex' => '#F00']]));
        $this->assertSame('muted', $m->contrast([$colors[0]]));
    }

    /** Kiểm tra tên tìm kiếm. Input: Các màu điển hình. Output: Tên tiếng Việt. */
    public function test_names(): void
    {
        $m = new VisualColorMetrics();
        foreach ([
            '#FFF' => 'trắng', '#FFF7E6' => 'kem', '#AAA' => 'xám', '#000' => 'đen',
            '#8B4513' => 'nâu', '#F00' => 'đỏ', '#FFA500' => 'cam', '#FF0' => 'vàng',
            '#0F0' => 'xanh lá', '#0FF' => 'xanh ngọc', '#1E88E5' => 'xanh dương',
            '#800080' => 'tím', '#FFD1DC' => 'hồng',
        ] as $hex => $name) {
            $this->assertSame($name, $m->colorName($hex), $hex);
        }
    }
}
