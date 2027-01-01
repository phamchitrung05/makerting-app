<?php

namespace Modules\VisualStyle\Services\Imaging;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Gán vai trò cho tối đa tám màu theo độ sáng, tương phản, độ tươi và diện tích.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): Khởi tạo bộ gán vai trò.
 * - assign(): Gán vai trò ổn định khi bằng điểm.
 * - prominence(): Chấm điểm nổi bật để chọn màu chủ đạo.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Danh sách màu và mã nền tùy chọn.
 * - OUTPUT: Các màu không trùng theo thứ tự nhập, kèm vai trò và tỷ lệ.
 * =====================================================================
 */
final class VisualPaletteRoleAssigner
{
    /** Màu chiếm ít hơn mức này trong ảnh thường là viền răng cưa hoặc nhiễu, không chọn làm màu chữ. */
    private const MIN_TEXT_RATIO = 0.04;

    /** CHỨC NĂNG: Khởi tạo bộ gán vai trò. INPUT: Bộ đo màu. OUTPUT: Đối tượng sẵn sàng sử dụng. */
    public function __construct(private readonly VisualColorMetrics $metrics) {}

    /** CHỨC NĂNG: Gán vai trò ổn định khi bằng điểm. INPUT: Các màu và nền ưu tiên. OUTPUT: Danh sách theo thứ tự gốc. */
    public function assign(array $colors, ?string $backgroundHex = null): array
    {
        $rows = [];
        foreach ($colors as $color) {
            $hex = $this->metrics->normalizeHex($color['hex'] ?? null);
            if ($hex === null || isset($rows[$hex])) {
                continue;
            }
            $rows[$hex] = [
                'role' => 'primary',
                'hex' => $hex,
                'ratio' => isset($color['ratio']) ? (float) $color['ratio'] : null,
            ];
            if (count($rows) === 8) {
                break;
            }
        }

        if (count($rows) < 2) {
            return array_values($rows);
        }

        $remaining = array_keys($rows);
        $background = $this->metrics->normalizeHex($backgroundHex);
        if ($background === null || ! isset($rows[$background])) {
            $light = array_map($this->metrics->luminance(...), $remaining);
            $background = $remaining[array_search(max($light), $light, true)];
        }
        $rows[$background]['role'] = 'background';
        $remaining = array_diff($remaining, [$background]);

        if (count($remaining) >= 2) {
            $candidates = array_filter($remaining, static fn (string $hex) => ($rows[$hex]['ratio'] ?? 1.0) >= self::MIN_TEXT_RATIO) ?: $remaining;
            $contrast = array_map(fn (string $hex) => $this->metrics->contrastRatio($hex, $background), $candidates);
            $text = $remaining[array_search(max($contrast), $contrast, true)];
            $rows[$text]['role'] = 'text';
            $remaining = array_diff($remaining, [$text]);
        }

        // PHP giữ thứ tự nhập khi hai màu có cùng điểm.
        $scores = array_map(fn (string $hex) => $this->prominence($rows[$hex]), $remaining);
        arsort($scores);
        foreach (array_keys($scores) as $rank => $index) {
            $rows[$remaining[$index]]['role'] = ['primary', 'secondary'][$rank] ?? 'accent';
        }

        return array_values($rows);
    }

    /**
     * CHỨC NĂNG: Chấm điểm nổi bật. Chỉ có mã màu thì xét độ tươi; có tỷ lệ đo từ ảnh thì nhân thêm căn bậc hai
     *            diện tích, để mảng màu lớn thắng một chấm nhỏ rực hơn đôi chút.
     * INPUT : Màu kèm tỷ lệ hoặc null. OUTPUT: Điểm từ 0 đến 1.
     *
     * @param  array{hex: string, ratio: ?float}  $row
     */
    private function prominence(array $row): float
    {
        return $this->metrics->chroma($row['hex']) * sqrt(max(0.0, $row['ratio'] ?? 1.0));
    }
}
