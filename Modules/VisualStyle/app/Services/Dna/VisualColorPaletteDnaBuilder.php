<?php

namespace Modules\VisualStyle\Services\Dna;

use Modules\VisualStyle\Services\Imaging\VisualColorMetrics;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo DNA bảng màu bằng phép đo và cảm xúc do người dùng chọn.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): Khởi tạo bộ dựng DNA.
 * - build(): Tính DNA từ các màu hợp lệ.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Danh sách vai trò màu, mã cảm xúc và kiểu phối tùy chọn.
 * - OUTPUT: DNA riêng đã chuẩn hóa, kèm mô tả và thẻ tìm kiếm.
 * =====================================================================
 */
final class VisualColorPaletteDnaBuilder
{
    /** CHỨC NĂNG: Khởi tạo bộ dựng DNA. INPUT: Danh mục và bộ đo màu. OUTPUT: Dịch vụ sẵn sàng sử dụng. */
    public function __construct(
        private readonly VisualIngredientDnaSchemaService $schema,
        private readonly VisualColorMetrics $metrics,
    ) {}

    /** CHỨC NĂNG: Dựng DNA. INPUT: Vai trò, cảm xúc và kiểu phối. OUTPUT: DNA và mô tả tìm kiếm bằng tiếng Việt. */
    public function build(array $colorRoles, ?string $moodGroup = null, ?string $harmony = null): array
    {
        $catalog = $this->schema->fields('color_palette');
        $rows = [];
        foreach ($colorRoles as $row) {
            if (is_array($row)) {
                $rows[] = ['locked' => false, 'allow_override' => true] + $row;
            }
        }
        $fields = $this->schema->normalize('color_palette', [
            'fields' => ['color_roles' => $rows, 'mood_group' => $moodGroup, 'harmony' => $harmony],
        ])['fields'];
        $colors = $fields['color_roles'] ?? [];
        $byRole = [];
        foreach ($colors as $color) {
            $byRole[$color['role']][] = $color['hex'];
        }
        $fields['palette_hex'] = [];
        foreach (['primary', 'secondary', 'accent', 'background', 'text'] as $role) {
            array_push($fields['palette_hex'], ...($byRole[$role] ?? []));
        }

        $labels = [];
        foreach (['temperature', 'saturation', 'contrast'] as $key) {
            $fields[$key] = $this->metrics->$key($colors);
            $labels[$key] = mb_strtolower($catalog[$key]['value_labels'][$fields[$key]]);
        }
        $tags = ['bảng màu', $labels['temperature']];
        if (isset($fields['harmony'])) {
            $labels[] = 'phối kiểu '.mb_strtolower($catalog['harmony']['value_labels'][$fields['harmony']]);
        }
        if (isset($fields['mood_group'])) {
            $mood = mb_strtolower($catalog['mood_group']['value_labels'][$fields['mood_group']]);
            $labels[] = 'cảm xúc '.$mood;
            $tags[] = $mood;
        }

        $names = [];
        foreach (['primary', 'background', 'text'] as $role) {
            if (isset($byRole[$role])) {
                $label = mb_strtolower($catalog['color_roles']['role_labels'][$role]);
                $names[$role] = $label.' '.$this->metrics->colorName($byRole[$role][0]);
            }
        }
        if (isset($names['primary'])) {
            $tags[] = $names['primary'];
        }
        $summary = 'Bảng màu '.implode(', ', $labels);
        if ($names !== []) {
            $summary .= '; '.implode(', ', $names);
        }

        return $this->schema->normalize('color_palette', [
            'fields' => $fields,
            'style_summary' => $summary.'.',
            'tag_suggestions' => $tags,
            'confidence' => null,
        ]);
    }
}
