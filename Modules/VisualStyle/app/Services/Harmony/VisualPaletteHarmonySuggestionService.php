<?php

namespace Modules\VisualStyle\Services\Harmony;

use Modules\VisualStyle\Enums\VisualColorHarmony;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Gợi ý bảng màu theo thứ tự các kiểu phối đã khai báo.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): Nhận bộ chọn màu, đổi màu và dựng bảng.
 * - suggest(): Chọn cặp chính khi cần, đo góc và dựng từng phương án.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Màu gốc và hai màu chính tùy chọn đã kiểm tra.
 * - OUTPUT: Cặp màu, độ lệch, kiểu nhận diện và chín bảng gợi ý.
 * =====================================================================
 */
final readonly class VisualPaletteHarmonySuggestionService
{
    /** CHỨC NĂNG: Nhận phụ thuộc. INPUT: Ba dịch vụ màu. OUTPUT: Bộ gợi ý. */
    public function __construct(
        private VisualPaletteMainColorPicker $picker,
        private VisualOklchConverter $converter,
        private VisualColorHarmonyService $harmonies,
    ) {}

    /** CHỨC NĂNG: Tính tại chỗ. INPUT: Bảng gốc, cặp chính nếu có. OUTPUT: Góc tròn đến độ và các kiểu phối. */
    public function suggest(array $colors, ?array $mains = null): array
    {
        [$first, $second] = $mains ?? $this->picker->pick($colors);
        $angle = $this->converter->hueDifference(
            $this->converter->fromHex($first)['h'],
            $this->converter->fromHex($second)['h'],
        );

        return [
            'mains' => [$first, $second],
            'hue_difference' => (int) round($angle),
            'detected' => $this->harmonies->detect($first, $second)->value,
            'options' => array_map(fn (VisualColorHarmony $type) => [
                'key' => $type->value,
                'label' => $type->label(),
                'description' => $type->description(),
                'colors' => $this->harmonies->build($type, $first, $second),
            ], VisualColorHarmony::cases()),
        ];
    }
}
