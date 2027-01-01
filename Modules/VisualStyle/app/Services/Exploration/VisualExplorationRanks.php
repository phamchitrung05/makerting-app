<?php

namespace Modules\VisualStyle\Services\Exploration;

use Illuminate\Support\Arr;
use Modules\VisualStyle\Enums\VisualExplorationAngle;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Xếp thứ tự thử các hạng Style và năm ngăn chất liệu.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - plans(): ưu tiên các góc riêng rồi mới ghép chéo.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Style, nhóm chất liệu đã chuẩn hóa và cờ cố định bảng màu.
 * - OUTPUT: Danh sách góc kèm hạng, không truy vấn kho.
 * =====================================================================
 */
final class VisualExplorationRanks
{
    /**
     * INPUT: Danh sách Style, ứng viên và cờ nhân viên chọn bảng.
     * OUTPUT: Hạng Style, chữ, khung, nền, họa tiết, bảng màu. Hạng 0 giữ màu Style.
     */
    public static function plans(array $styles, array $sections, bool $fixed): array
    {
        $palettes = $sections['color_mood'];
        $second = ! $fixed && isset($palettes[1]);
        $useStyle = ! $fixed && ! $second && $palettes && $styles;
        $plans = [
            ['angle' => VisualExplorationAngle::BestFit,       'ranks' => [1, 1, 1, 1, 1, 1]],
            ['angle' => VisualExplorationAngle::AltTypography, 'ranks' => [1, 2, 2, 1, 1, 1]],
        ];
        // Khi chỉ đổi được màu, để góc Đổi bảng màu nhận công thức này trước khi khử trùng.
        if (! $second || isset($styles[1]) || isset($sections['environment'][1])) {
            $plans[] = ['angle' => VisualExplorationAngle::AltStylePalette, 'ranks' => [2, 1, 1, 2, 1, $second ? 2 : 1]];
        }
        if ($second || $useStyle) {
            $plans[] = ['angle' => VisualExplorationAngle::AltColorPalette, 'ranks' => [1, 1, 1, 1, 1, $second ? 2 : 0]];
        }
        $plans[] = ['angle' => VisualExplorationAngle::AltMotifCreative, 'ranks' => [1, 1, 1, 1, 2, 1]];

        $hybrids = [
            [2, 2, 1, 1, 2, 1], [3, 1, 1, 1, 1, 1], [3, 2, 2, 1, 1, 1],
            [2, 1, 2, 1, 1, 1], [1, 2, 1, 2, 1, 1],
        ];
        $pairs = [1, 2];
        $combinations = Arr::crossJoin([1, 2, 3], $pairs, $pairs, $pairs, $pairs, $second ? $pairs : [1]);
        foreach ([...$hybrids, ...$combinations] as $ranks) {
            $plans[] = ['angle' => VisualExplorationAngle::CustomHybrid, 'ranks' => $ranks];
        }

        return $plans;
    }
}
