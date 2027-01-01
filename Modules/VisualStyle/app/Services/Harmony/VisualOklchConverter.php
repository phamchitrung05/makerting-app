<?php

namespace Modules\VisualStyle\Services\Harmony;

use InvalidArgumentException;
use Modules\VisualStyle\Services\Imaging\VisualColorMetrics;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đổi sRGB, OKLab và OKLCH theo ma trận của Björn Ottosson.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): Nhận bộ chuẩn hóa mã màu.
 * - fromHex() / toHex(): Đổi hai chiều giữa hex và OKLCH.
 * - distance() / hueDifference(): Đo khoảng cách màu và góc.
 * - lab(): Đổi hex sang tọa độ OKLab.
 * - linearRgb(): Đổi OKLab về sRGB tuyến tính.
 * - inGamut(): Kiểm tra giới hạn của ba kênh.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Mã hex hoặc tọa độ màu, góc tính bằng độ.
 * - OUTPUT: Tọa độ, mã #RRGGBB hoặc số đo khoảng cách.
 * =====================================================================
 */
final readonly class VisualOklchConverter
{
    public const NEUTRAL_CHROMA = 0.03;

    /** CHỨC NĂNG: Khởi tạo bộ đổi màu. INPUT: Bộ đo sRGB. OUTPUT: Đối tượng sẵn dùng. */
    public function __construct(private VisualColorMetrics $metrics = new VisualColorMetrics()) {}

    /**
     * CHỨC NĂNG: Đổi tọa độ vuông góc sang tọa độ cực, bỏ nhiễu góc ở màu xám.
     * INPUT : Mã hex hợp lệ. OUTPUT: L, C và góc H trong [0, 360).
     * EXCEPTION: InvalidArgumentException nếu sai mã.
     *
     * @return array{l: float, c: float, h: float}
     */
    public function fromHex(string $hex): array
    {
        [$l, $a, $b] = $this->lab($hex);
        $c = hypot($a, $b);
        if ($c < 1e-7) {
            return ['l' => $l, 'c' => 0.0, 'h' => 0.0];
        }

        return ['l' => $l, 'c' => $c, 'h' => fmod(rad2deg(atan2($b, $a)) + 360, 360)];
    }

    /**
     * CHỨC NĂNG: Giữ L và H, tìm nhị phân C lớn nhất còn nằm trong gam trước khi mã hóa sRGB.
     * INPUT : Độ sáng, độ rực và góc màu. OUTPUT: Mã #RRGGBB viết hoa.
     */
    public function toHex(float $l, float $c, float $h): string
    {
        $l = max(0.0, min(1.0, $l));
        $c = max(0.0, $c);
        $x = cos(deg2rad($h));
        $y = sin(deg2rad($h));
        $rgb = $this->linearRgb($l, $c * $x, $c * $y);
        if (! $this->inGamut($rgb)) {
            $low = 0.0;
            $high = min($c, 0.5); // Toàn bộ gam sRGB có C dưới 0,5.
            for ($i = 0; $i < 22; $i++) {
                $mid = ($low + $high) / 2;
                if ($this->inGamut($this->linearRgb($l, $mid * $x, $mid * $y))) {
                    $low = $mid;
                } else {
                    $high = $mid;
                }
            }
            $rgb = $this->linearRgb($l, $low * $x, $low * $y);
        }

        $channels = [];
        foreach ($rgb as $v) {
            $encoded = $v <= 0.0031308 ? 12.92 * $v : 1.055 * $v ** (1 / 2.4) - 0.055;
            $channels[] = (int) round(255 * $encoded);
        }

        return sprintf('#%02X%02X%02X', ...$channels);
    }

    /** CHỨC NĂNG: Đo khoảng cách Euclid. INPUT: Hai mã hex hợp lệ. OUTPUT: Khoảng cách OKLab. */
    public function distance(string $a, string $b): float
    {
        [$l1, $a1, $b1] = $this->lab($a);
        [$l2, $a2, $b2] = $this->lab($b);

        return sqrt(($l1 - $l2) ** 2 + ($a1 - $a2) ** 2 + ($b1 - $b2) ** 2);
    }

    /** CHỨC NĂNG: Đo cung ngắn hơn. INPUT: Hai góc bất kỳ. OUTPUT: Độ lệch từ 0 đến 180. */
    public function hueDifference(float $a, float $b): float
    {
        $delta = fmod(abs($a - $b), 360);

        return min($delta, 360 - $delta);
    }

    /**
     * CHỨC NĂNG: Tuyến tính hóa sRGB, qua LMS rồi lấy căn bậc ba trước khi đổi sang OKLab.
     * INPUT : Mã hex. OUTPUT: Bộ ba L, a, b. EXCEPTION: InvalidArgumentException nếu sai mã.
     */
    private function lab(string $hex): array
    {
        $hex = $this->metrics->normalizeHex($hex) ?? throw new InvalidArgumentException('Mã màu không hợp lệ.');
        $rgb = [];
        foreach (str_split(substr($hex, 1), 2) as $channel) {
            $v = hexdec($channel) / 255;
            $rgb[] = $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }
        [$r, $g, $b] = $rgb;

        $l = (0.4122214708 * $r + 0.5363325363 * $g + 0.0514459929 * $b) ** (1 / 3);
        $m = (0.2119034982 * $r + 0.6806995451 * $g + 0.1073969566 * $b) ** (1 / 3);
        $s = (0.0883024619 * $r + 0.2817188376 * $g + 0.6299787005 * $b) ** (1 / 3);

        return [
            0.2104542553 * $l + 0.7936177850 * $m - 0.0040720468 * $s,
            1.9779984951 * $l - 2.4285922050 * $m + 0.4505937099 * $s,
            0.0259040371 * $l + 0.7827717662 * $m - 0.8086757660 * $s,
        ];
    }

    /** CHỨC NĂNG: Áp ma trận nghịch đảo. INPUT: L, a, b. OUTPUT: Ba kênh sRGB tuyến tính chưa giới hạn. */
    private function linearRgb(float $l, float $a, float $b): array
    {
        $x = ($l + 0.3963377774 * $a + 0.2158037573 * $b) ** 3;
        $y = ($l - 0.1055613458 * $a - 0.0638541728 * $b) ** 3;
        $z = ($l - 0.0894841775 * $a - 1.2914855480 * $b) ** 3;

        return [
            4.0767416621 * $x - 3.3077115913 * $y + 0.2309699292 * $z,
            -1.2684380046 * $x + 2.6097574011 * $y - 0.3413193965 * $z,
            -0.0041960863 * $x - 0.7034186147 * $y + 1.7076147010 * $z,
        ];
    }

    /** CHỨC NĂNG: Bù sai số ma trận ở biên gam. INPUT: Ba kênh tuyến tính. OUTPUT: Đúng nếu trong gam. */
    private function inGamut(array $rgb): bool
    {
        return min($rgb) >= -2e-7 && max($rgb) <= 1 + 2e-7;
    }
}
