<?php

namespace Modules\VisualStyle\Services\Harmony;

use InvalidArgumentException;
use Modules\VisualStyle\Services\Imaging\VisualColorMetrics;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chọn hai màu chính theo độ rực, diện tích và độ khác biệt.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): Nhận bộ đổi màu và chuẩn hóa mã.
 * - pick(): Xếp hạng và chọn cặp màu hoặc tạo thêm một sắc độ.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Bảng màu có thể thiếu vai trò và tỷ lệ.
 * - OUTPUT: Hai mã #RRGGBB hoặc lỗi nếu không có màu hợp lệ.
 * =====================================================================
 */
final readonly class VisualPaletteMainColorPicker
{
    /** CHỨC NĂNG: Nhận công cụ tính màu. INPUT: Bộ đổi OKLCH và đo sRGB. OUTPUT: Bộ chọn màu. */
    public function __construct(
        private VisualOklchConverter $converter = new VisualOklchConverter(),
        private VisualColorMetrics $metrics = new VisualColorMetrics(),
    ) {}

    /**
     * CHỨC NĂNG: Ưu tiên màu có sắc và giữ thứ tự nhập khi điểm bằng nhau.
     * INPUT : Các hàng màu, tỷ lệ mặc định là 1. OUTPUT: Cặp màu chính theo độ ưu tiên.
     * EXCEPTION: InvalidArgumentException khi không còn mã hợp lệ.
     *
     * @param  array<array{role?: string, hex: string, ratio?: ?float}>  $colors
     * @return array{0: string, 1: string}
     */
    public function pick(array $colors): array
    {
        $chromatic = $neutral = $areas = $hues = [];
        foreach ($colors as $row) {
            $hex = $this->metrics->normalizeHex($row['hex'] ?? null);
            if ($hex === null || isset($hues[$hex])) {
                continue;
            }

            $color = $this->converter->fromHex($hex);
            $hues[$hex] = $color['h'];
            $ratio = max(0.0, (float) ($row['ratio'] ?? 1.0));
            $score = $color['c'] * sqrt($ratio);
            if ($color['c'] < VisualOklchConverter::NEUTRAL_CHROMA) {
                $neutral[$hex] = $score;
                $areas[$hex] = $ratio;
            } else {
                $chromatic[$hex] = $score;
            }
        }

        // PHP giữ thứ tự nhập khi bằng điểm. Màu trung tính dự phòng ưu tiên diện tích.
        arsort($chromatic);
        $fallback = $chromatic ? $areas : $neutral;
        arsort($fallback);
        $ranked = $chromatic + $fallback;
        $first = array_key_first($ranked) ?? throw new InvalidArgumentException('Không có mã màu hợp lệ.');
        unset($ranked[$first]);

        foreach (array_keys($ranked) as $hex) {
            // Hai màu gần xám có thể lệch góc lớn chỉ vì một kênh lệch một đơn vị.
            if (($chromatic && $this->converter->hueDifference($hues[$first], $hues[$hex]) >= 20)
                || $this->converter->distance($first, $hex) >= 0.12) {
                return [$first, $hex];
            }
        }

        $base = $this->converter->fromHex($first);
        $lightness = $base['l'] < 0.5 ? $base['l'] + 0.25 : $base['l'] - 0.25;

        return [$first, $this->converter->toHex($lightness, $base['c'], $base['h'])];
    }
}
