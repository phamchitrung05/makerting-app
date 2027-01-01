<?php

namespace Modules\VisualStyle\Services\Imaging;

use InvalidArgumentException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đo đặc tính màu trực tiếp từ ba kênh sRGB.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - normalizeHex(): Chuẩn hóa mã ngắn hoặc dài.
 * - blend(): Pha hai mã màu theo tỷ lệ.
 * - rgb(): Tách ba kênh màu.
 * - luminance(): Đo độ sáng tương đối theo WCAG 2.
 * - contrastRatio(): Đo tương phản WCAG 2.
 * - chroma(): Đo độ tươi tuyệt đối.
 * - hue(): Tính góc màu theo kênh trội.
 * - weightedColors(): Bỏ màu gần xám và tỷ lệ bằng 0.
 * - temperature(): So sánh tổng sắc ấm và lạnh.
 * - saturation(): Tính độ tươi trung bình.
 * - contrast(): Ưu tiên cặp nền và chữ.
 * - colorName(): Gọi tên gần đúng theo độ sáng và góc màu.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Mã hex hoặc danh sách màu kèm tỷ lệ và vai trò.
 * - OUTPUT: Mã chuẩn, số đo hoặc nhãn phân loại.
 * =====================================================================
 */
final class VisualColorMetrics
{
    /** CHỨC NĂNG: Chuẩn hóa mã ngắn hoặc dài. INPUT: Giá trị bất kỳ. OUTPUT: #RRGGBB hoặc null. */
    public function normalizeHex(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^#?([a-f0-9]{3}|[a-f0-9]{6})$/iD', trim($value), $matches)) {
            return null;
        }

        $hex = strtoupper($matches[1]);

        return '#'.(strlen($hex) === 3 ? preg_replace('/(.)/', '$1$1', $hex) : $hex);
    }

    /** CHỨC NĂNG: Pha tuyến tính trong sRGB. INPUT: Hai mã, tỷ phần màu sau. OUTPUT: #RRGGBB. */
    public function blend(string $base, string $other, float $amount): string
    {
        $amount = min(1, max(0, $amount));
        $channels = array_map(
            static fn (int $a, int $b): int => (int) round($a + ($b - $a) * $amount),
            $this->rgb($base), $this->rgb($other),
        );

        return sprintf('#%02X%02X%02X', ...$channels);
    }

    /** CHỨC NĂNG: Tách ba kênh màu. INPUT: Mã hex. OUTPUT: RGB 0–255, lỗi InvalidArgumentException nếu sai mã. */
    private function rgb(string $hex): array
    {
        $code = $this->normalizeHex($hex) ?? throw new InvalidArgumentException("Mã màu không hợp lệ: {$hex}");

        return array_map('hexdec', str_split(substr($code, 1), 2));
    }

    /** CHỨC NĂNG: Đo độ sáng tương đối theo WCAG 2. INPUT: Mã hex. OUTPUT: Số từ 0 đến 1. */
    public function luminance(string $hex): float
    {
        $linear = [];
        foreach ($this->rgb($hex) as $channel) {
            $c = $channel / 255;
            $linear[] = $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }

        return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
    }

    /** CHỨC NĂNG: Đo tương phản WCAG 2. INPUT: Hai mã hex. OUTPUT: Tỷ số làm tròn hai chữ số. */
    public function contrastRatio(string $a, string $b): float
    {
        $x = $this->luminance($a);
        $y = $this->luminance($b);

        return round((max($x, $y) + 0.05) / (min($x, $y) + 0.05), 2);
    }

    /** CHỨC NĂNG: Đo độ tươi tuyệt đối. INPUT: Mã hex. OUTPUT: Biên độ RGB từ 0 đến 1. */
    public function chroma(string $hex): float
    {
        $rgb = $this->rgb($hex);

        return (max($rgb) - min($rgb)) / 255;
    }

    /** CHỨC NĂNG: Tính góc màu theo kênh trội. INPUT: Mã hex. OUTPUT: Góc từ 0 đến dưới 360 độ. */
    private function hue(string $hex): float
    {
        $rgb = $this->rgb($hex);
        [$r, $g, $b] = $rgb;
        $delta = max($rgb) - min($rgb);
        if ($delta === 0) {
            return 0.0;
        }

        $sector = match (max($rgb)) {
            $r => ($g - $b) / $delta,
            $g => 2 + ($b - $r) / $delta,
            $b => 4 + ($r - $g) / $delta,
        };

        return fmod(360 + 60 * $sector, 360);
    }

    /** CHỨC NĂNG: Bỏ màu gần xám và tỷ lệ bằng 0. INPUT: Bảng màu. OUTPUT: Từng bộ mã, chroma và trọng số. */
    private function weightedColors(array $colors): \Generator
    {
        foreach ($colors as $color) {
            $chroma = $this->chroma($color['hex']);
            $weight = $color['ratio'] ?? 1 / count($colors);
            if ($chroma >= 0.08 && $weight > 0) {
                yield [$color['hex'], $chroma, $weight];
            }
        }
    }

    /** CHỨC NĂNG: So sánh tổng sắc ấm và lạnh. INPUT: Bảng màu. OUTPUT: warm, cool hoặc neutral. */
    public function temperature(array $colors): string
    {
        $warm = $cool = 0.0;
        foreach ($this->weightedColors($colors) as [$hex, $chroma, $weight]) {
            $hue = $this->hue($hex);
            if ($hue < 75 || $hue >= 300) {
                $warm += $weight * $chroma;
            } else {
                $cool += $weight * $chroma;
            }
        }

        // So sánh tỷ phần để tránh sai số phép trừ ngay tại mốc 60/40.
        $total = $warm + $cool;
        if ($total == 0 || max($warm, $cool) / $total < 0.6) {
            return 'neutral';
        }

        return $warm > $cool ? 'warm' : 'cool';
    }

    /** CHỨC NĂNG: Tính độ tươi trung bình. INPUT: Bảng màu. OUTPUT: muted, balanced hoặc vivid. */
    public function saturation(array $colors): string
    {
        $sum = $total = 0.0;
        foreach ($this->weightedColors($colors) as [, $chroma, $weight]) {
            $sum += $weight * $chroma;
            $total += $weight;
        }
        $average = $total > 0 ? $sum / $total : 0;

        return $average < 0.25 ? 'muted' : ($average >= 0.55 ? 'vivid' : 'balanced');
    }

    /** CHỨC NĂNG: Ưu tiên cặp nền và chữ. INPUT: Bảng màu có thể thiếu vai trò. OUTPUT: high, low hoặc muted. */
    public function contrast(array $colors): string
    {
        $roles = array_column($colors, 'hex', 'role');
        if (isset($roles['background'], $roles['text'])) {
            $ratio = $this->contrastRatio($roles['background'], $roles['text']);
        } elseif (count($colors) >= 2) {
            $hexes = array_column($colors, 'hex');
            $light = array_map($this->luminance(...), $hexes);
            $ratio = $this->contrastRatio($hexes[array_search(min($light), $light)], $hexes[array_search(max($light), $light)]);
        } else {
            $ratio = 1;
        }

        return $ratio >= 4.5 ? 'high' : ($this->saturation($colors) === 'muted' ? 'muted' : 'low');
    }

    /** CHỨC NĂNG: Gọi tên gần đúng theo độ sáng và góc màu. INPUT: Mã hex. OUTPUT: Tên phổ thông tiếng Việt. */
    public function colorName(string $hex): string
    {
        $rgb = $this->rgb($hex);
        $hue = $this->hue($hex);

        return match (true) {
            max($rgb) <= 32 => 'đen',
            min($rgb) >= 245 => 'trắng',
            $hue >= 30 && $hue <= 65 && min($rgb) >= 190 && max($rgb) >= 240 => 'kem',
            $this->chroma($hex) < 0.08 => 'xám',
            $hue < 45 && max($rgb) <= 175 && $rgb[1] >= $rgb[0] * 0.2 => 'nâu',
            $hue < 15 || $hue >= 345 => min($rgb) >= 100 ? 'hồng' : 'đỏ',
            $hue >= 320 => 'hồng',
            $hue < 45 => 'cam',
            $hue < 75 => 'vàng',
            $hue < 160 => 'xanh lá',
            $hue < 195 => 'xanh ngọc',
            $hue < 255 => 'xanh dương',
            default => 'tím',
        };
    }
}
