<?php

namespace Modules\VisualStyle\Services\Harmony;

use Generator;
use InvalidArgumentException;
use Modules\VisualStyle\Enums\VisualColorHarmony;
use Modules\VisualStyle\Services\Imaging\VisualColorMetrics;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Nhận diện kiểu phối và tạo bảng màu in từ hai màu chính.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): Nhận bộ đổi màu và đo tương phản.
 * - detect(): Chọn kiểu phối gần nhất trên vòng màu.
 * - build(): Ghép hai màu chính, nền, chữ và tối đa bốn ô nhấn.
 * - surface(): Tạo nền hoặc chữ không trùng màu đã chọn.
 * - accents(): Chọn màu nhấn theo góc rồi theo sắc độ.
 * - isDistinct(): Đo khoảng cách sau khi đưa màu về sRGB.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Hai mã màu và kiểu phối nếu cần tạo bảng.
 * - OUTPUT: Kiểu phối hoặc danh sách màu có vai trò và tỷ lệ.
 * =====================================================================
 */
final readonly class VisualColorHarmonyService
{
    /** CHỨC NĂNG: Khởi tạo dịch vụ. INPUT: Bộ đổi OKLCH và đo sRGB. OUTPUT: Bộ phối màu. */
    public function __construct(
        private VisualOklchConverter $converter = new VisualOklchConverter(),
        private VisualColorMetrics $metrics = new VisualColorMetrics(),
    ) {}

    /**
     * CHỨC NĂNG: Phân loại theo trung điểm giữa các góc, ưu tiên góc nhỏ hơn tại biên.
     * INPUT : Hai mã hex. OUTPUT: Kiểu phối suy ra từ góc ngắn nhất.
     * EXCEPTION: InvalidArgumentException nếu sai mã.
     */
    public function detect(string $main1, string $main2): VisualColorHarmony
    {
        $a = $this->converter->fromHex($main1);
        $b = $this->converter->fromHex($main2);
        $delta = $this->converter->hueDifference($a['h'], $b['h']);

        return match (true) {
            min($a['c'], $b['c']) < VisualOklchConverter::NEUTRAL_CHROMA,
            $delta < 15 => VisualColorHarmony::monochromatic,
            $delta <= 60 => VisualColorHarmony::analogous,
            $delta <= 105 => VisualColorHarmony::square,
            $delta <= 135 => VisualColorHarmony::triad,
            $delta <= 165 => VisualColorHarmony::split_complementary,
            default => VisualColorHarmony::complementary,
        };
    }

    /**
     * CHỨC NĂNG: Giữ nguyên hai mã nhập, thêm nền và chữ tương phản rồi lọc từng màu nhấn.
     * INPUT : Kiểu phối và hai màu chính. OUTPUT: Bảng có tổng tỷ lệ bằng 1.
     * EXCEPTION: InvalidArgumentException nếu mã sai hoặc hai màu chính trùng nhau.
     *
     * @return list<array{role: string, hex: string, ratio: float}>
     */
    public function build(VisualColorHarmony $harmony, string $main1, string $main2): array
    {
        $a = $this->converter->fromHex($main1);
        $b = $this->converter->fromHex($main2);
        $used = [$this->metrics->normalizeHex($main1), $this->metrics->normalizeHex($main2)];
        if ($used[0] === $used[1]) {
            throw new InvalidArgumentException('Hai màu chính phải khác nhau.');
        }

        if ($a['c'] < VisualOklchConverter::NEUTRAL_CHROMA) {
            $a['h'] = $b['c'] < VisualOklchConverter::NEUTRAL_CHROMA ? 60.0 : $b['h'];
        }
        if ($b['c'] < VisualOklchConverter::NEUTRAL_CHROMA) {
            $b['h'] = $a['h'];
        }

        [$light, $dark] = $a['l'] >= $b['l'] ? [$a, $b] : [$b, $a];
        $used[] = $background = $this->surface(0.97, 0.013, $light['h'], $used);
        $used[] = $text = $this->surface(0.25, 0.038, $dark['h'], $used, $background);

        $palette = [
            ['role' => 'primary', 'hex' => $main1, 'ratio' => 0.25],
            ['role' => 'secondary', 'hex' => $main2, 'ratio' => 0.15],
            ['role' => 'background', 'hex' => $background, 'ratio' => 0.40],
            ['role' => 'text', 'hex' => $text, 'ratio' => 0.08],
        ];
        foreach ($this->accents($harmony, [$a, $b], $used) as $hex) {
            $palette[] = ['role' => 'accent', 'hex' => $hex, 'ratio' => 0.03];
            if (count($palette) === 8) {
                break;
            }
        }
        $palette[2]['ratio'] = (40 + 3 * (8 - count($palette))) / 100;

        return $palette;
    }

    /**
     * CHỨC NĂNG: Hạ dần L khi trùng mã hoặc chữ chưa đạt tương phản WCAG với nền.
     * INPUT : L, C, H, các mã đã dùng và nền nếu đang tạo chữ. OUTPUT: Mã nền hoặc chữ.
     */
    private function surface(float $l, float $c, float $h, array $used, ?string $background = null): string
    {
        do {
            $hex = $this->converter->toHex($l, $c, $h);
            $l -= 0.005;
        } while (in_array($hex, $used, true)
            || ($background !== null && $this->metrics->contrastRatio($hex, $background) < 4.5));

        return $hex;
    }

    /**
     * CHỨC NĂNG: Xoay lần lượt từng màu chính rồi xen kẽ các biến thể sáng và tối.
     * INPUT : Kiểu phối, tọa độ hai màu chính và các mã đã dùng. OUTPUT: Từng màu nhấn đủ xa.
     */
    private function accents(VisualColorHarmony $harmony, array $bases, array $used): Generator
    {
        // Chừa biên 0,002 để hạn chế sai số khi làm tròn về sRGB 8 bit.
        foreach ($bases as $base) {
            $c = max(0.092, min(0.148, $base['c']));
            $l = max(0.552, min(0.778, $base['l']));
            foreach ($harmony->offsets() as $offset) {
                $h = $base['h'] + $offset;
                // Mỗi góc chỉ lấy một màu, thử mức sáng khác nếu ứng viên quá gần.
                foreach ([$l, 0.552, 0.778, 0.665] as $level) {
                    $hex = $this->converter->toHex($level, $c, $h);
                    if ($this->isDistinct($hex, $used)) {
                        $used[] = $hex;
                        yield $hex;
                        break;
                    }
                }
            }
        }

        // Thử thêm các mức sát biên trước khi phải mở rộng dải L cho hai màu gần nhau.
        $levels = [0.778, 0.552, 0.702, 0.628, 0.716, 0.614, 0.665, 0.747, 0.583];
        foreach ([...$levels, 0.48, 0.85, 0.405, 0.33, 0.175, 0.10] as $l) {
            foreach ($bases as $base) {
                // Đơn sắc ưu tiên biến thể tối đậm hơn, sau đó thử hai biên độ rực.
                $chromas = match ($harmony) {
                    VisualColorHarmony::shades => [$base['c']],
                    VisualColorHarmony::monochromatic => [
                        max(0.092, min(0.148, 0.094 + min($base['c'], 0.15) * 0.15 + (0.778 - $l) * 0.13)),
                        0.092, 0.148,
                    ],
                    default => [max(0.092, min(0.148, $base['c']))],
                };
                foreach ($chromas as $c) {
                    $hex = $this->converter->toHex($l, $c, $base['h']);
                    if ($this->isDistinct($hex, $used)) {
                        $used[] = $hex;
                        yield $hex;
                        break;
                    }
                }
            }
        }
    }

    /** CHỨC NĂNG: Lọc màu nhấn. INPUT: Mã ứng viên và các mã đã nhận. OUTPUT: Đúng nếu đủ xa mọi màu. */
    private function isDistinct(string $hex, array $used): bool
    {
        foreach ($used as $other) {
            if ($this->converter->distance($hex, $other) < 0.06) {
                return false;
            }
        }

        return true;
    }
}
