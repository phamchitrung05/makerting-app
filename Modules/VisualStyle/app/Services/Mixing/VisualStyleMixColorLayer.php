<?php

namespace Modules\VisualStyle\Services\Mixing;

use Modules\VisualStyle\DTOs\VisualColorIntentDto;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceSource;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Services\Imaging\VisualColorMetrics;
use Modules\VisualStyle\Services\VisualStyleDnaAdapter;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Điều phối các nguồn màu, tóm tắt thay đổi và câu cấm trong bản phối.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nhận bộ quyết định màu cuối.
 * - prepareSource(): chọn một nhấn hợp lệ từ ngăn Bảng màu trước khi ghép nền.
 * - applySources(): ghép chất liệu trước bảng màu chỉ định.
 * - applyCustomer(): điều phối ý màu và ghi đè tường minh.
 * - updateForbidden() / ban(): cập nhật câu cấm theo vai trò.
 * - label(): gọi tên màu để hiển thị.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : DNA, nguồn đã kiểm quyền, brief đã phân tích và ghi đè.
 * - OUTPUT: DNA, nguồn gốc màu và các dòng tóm tắt.
 * =====================================================================
 */
final class VisualStyleMixColorLayer
{
    private const LABELS = [
        'background' => 'Nền', 'text' => 'Chữ', 'primary' => 'Màu chủ đạo',
        'secondary' => 'Màu phụ', 'accent' => 'Điểm nhấn',
    ];

    /** CHỨC NĂNG: Nhận bộ ghép. INPUT: Bộ xử lý vai trò. OUTPUT: Dịch vụ điều phối. */
    public function __construct(private readonly VisualColorRoleResolver $resolver) {}

    /**
     * CHỨC NĂNG: Chỉ rút bảng màu trong kho để vật liệu không chọn mã đã bỏ làm màu chữ.
     * INPUT : Ảnh đã kiểm quyền, nhóm màu gốc và ý màu đã chuẩn hóa của khách.
     * OUTPUT: Bản sao dùng cho lần phối, giữ nguyên ảnh khách và các ngăn khác.
     * SIDE EFFECT: Bổ sung tên cho lệnh tránh để câu cấm không đưa mã đã bỏ trở lại prompt.
     */
    public function prepareSource(VisualReference $ref, array $color, array &$intent): array
    {
        if ($ref->ingredient_category !== VisualIngredientCategory::ColorPalette->value
            || $ref->source_type === VisualReferenceSource::Customer->value) {
            return $color;
        }

        $palette = $this->resolver->limitPaletteAccents($color, $intent['avoid'] ?? []);
        if (empty($intent['avoid'])) {
            return $palette;
        }
        $removed = array_diff($this->resolver->hexes($color), $this->resolver->hexes($palette));
        foreach ($intent['avoid'] as $index => $entry) {
            if (in_array($entry['hex'], $removed, true) && $this->label($entry) === $entry['hex']) {
                $intent['avoid'][$index]['name'] = (new VisualColorMetrics())->colorName($entry['hex']);
            }
        }

        return $palette;
    }

    /**
     * CHỨC NĂNG: Ghép theo ưu tiên cố định, không phụ thuộc thứ tự khóa dna_sources.
     *            Chất liệu nền chỉ đổi màu nền; bảng màu đã chọn thay toàn bộ màu.
     * INPUT : DNA, danh sách nguồn đã kiểm quyền theo nhóm, lịch sử và tóm tắt.
     * OUTPUT: DNA, lịch sử, tóm tắt và các vai trò có màu đến từ nguồn đã chọn.
     */
    public function applySources(array $dna, array $sources, array $provenance, array $kept): array
    {
        $sourceRoles = [];
        if (isset($sources['environment'])) {
            [$refId, $layer] = $sources['environment'];
            $background = $this->resolver->backgroundHex($layer);
            if ($background !== null) {
                $dna['color_mood'] = $this->resolver->mergeLayer((array) ($dna['color_mood'] ?? []), ['background_color' => $background]);
                $dna['section_states']['color_mood'] = VisualStyleDnaAdapter::STATE_APPLICABLE;
                $kept[] = "Lấy màu nền {$background} từ chất liệu #{$refId}";
                $sourceRoles = ['background'];
            }
        }
        if (isset($sources['color_mood'])) {
            [$refId, $layer] = $sources['color_mood'];
            $dna['color_mood'] = $this->resolver->mergeLayer((array) ($dna['color_mood'] ?? []), $layer);
            if ($this->resolver->hexes($layer) !== []) {
                $dna['section_states']['color_mood'] = VisualStyleDnaAdapter::STATE_APPLICABLE;
                $provenance['color_mood'] = "layer_3_dna_source:ref_{$refId}";
                $kept[] = "Giữ nhóm color_mood từ ảnh tham khảo #{$refId}";
                $sourceRoles = VisualColorIntentDto::ROLES;
            }
        }

        return [$dna, $provenance, $kept, $sourceRoles];
    }

    /**
     * CHỨC NĂNG: Áp màu khách và giữ bảng tường minh cùng lượt nếu có.
     * INPUT : DNA, tín hiệu, nhóm ghi đè, vai trò có màu từ nguồn đã chọn và các tóm tắt.
     * OUTPUT: DNA, nguồn gốc, tóm tắt và vai trò bị loại vì yêu cầu tránh màu.
     */
    public function applyCustomer(
        array $dna, array $parsed, array $explicit, array $sourceRoles,
        array $provenance, array $overridden, array $excluded,
    ): array {
        $raw = $parsed['color_intent'] ?? [];
        $intent = VisualColorIntentDto::fromArray($raw, $raw['source'] ?? 'keywords');
        $missing = [];
        if (! $intent->isEmpty() || $explicit) {
            $color = (array) ($dna['color_mood'] ?? []);
            if (! empty($explicit['palette_hex']) || ! empty($explicit['color_roles'])) {
                $background = $intent->hex('background');
                if ($background && ! in_array('background', array_column((array) ($explicit['color_roles'] ?? []), 'role'), true)) {
                    $explicit['background_color'] ??= $background;
                }
            } else {
                $before = $color;
                $color = $this->resolver->applyIntent($color, $intent, $sourceRoles);
                if ($intent->avoid && ($sourceRoles !== [] || ! $intent->hex('primary'))) {
                    $missing = array_diff(
                        array_intersect($intent->hex('primary') ? array_intersect(['background', 'text'], $sourceRoles) : ['background', 'text'], array_column($this->resolver->roles($before), 'role')),
                        array_column($color['color_roles'], 'role'),
                    );
                }
            }
            $dna['color_mood'] = $this->resolver->mergeLayer($color, $explicit);
            $dna['section_states']['color_mood'] = VisualStyleDnaAdapter::STATE_APPLICABLE;
            $provenance['color_mood'] = 'layer_2_customer_override';
        }

        if ($intent->roles) {
            $items = [];
            foreach ($intent->roles as $entry) {
                $label = $this->label($entry);
                $items[] = self::LABELS[$entry['role']].' '.$label.($label === $entry['hex'] ? '' : " ({$entry['hex']})");
            }
            $overridden[] = 'Màu theo yêu cầu: '.implode(', ', $items);
        } elseif (! $explicit && ! empty($parsed['overrides']['color_overridden']) && ! $intent->avoid) {
            $overridden[] = 'Khách yêu cầu đổi màu hoặc tông màu';
        }
        if ($intent->avoid) {
            $excluded[] = 'Không dùng: '.implode(', ', array_map($this->label(...), $intent->avoid));
        }
        if (! $intent->isEmpty()) {
            $dna = $this->updateForbidden($dna, $intent);
        }

        return [$dna, $provenance, $overridden, $excluded, $missing];
    }

    /** CHỨC NĂNG: Gỡ cấm đúng vai trò hoặc cấm chung khi chọn lại. INPUT: DNA, ý màu. OUTPUT: DNA đã cập nhật. */
    private function updateForbidden(array $dna, VisualColorIntentDto $intent): array
    {
        $forbidden = (array) ($dna['subject_rules']['forbidden'] ?? []);
        foreach ($intent->roles as $entry) {
            $forbidden = array_diff($forbidden, [
                $this->ban($entry['role'], $this->label($entry)),
                $this->ban(null, $this->label($entry)),
                $this->ban($entry['role'], $entry['hex']),
                $this->ban(null, $entry['hex']),
            ]);
        }
        foreach ($intent->avoid as $entry) {
            $forbidden[] = $this->ban($entry['role'], $this->label($entry));
        }
        if ($forbidden || isset($dna['subject_rules']['forbidden'])) {
            $dna['subject_rules']['forbidden'] = array_values(array_unique($forbidden));
        }

        return $dna;
    }

    /** CHỨC NĂNG: Viết câu cấm. INPUT: Vai trò hoặc null và tên màu. OUTPUT: Câu cho negative prompt. */
    private function ban(?string $role, string $name): string
    {
        return 'Không dùng '.mb_strtolower(self::LABELS[$role] ?? 'màu').' '.$name;
    }

    /** CHỨC NĂNG: Tra tên chuẩn khi chỉ có mã. INPUT: Một màu. OUTPUT: Tên hoặc mã gốc. */
    private function label(array $entry): string
    {
        static $names = null;
        $names ??= array_flip(array_map(static fn ($item) => $item['hex'], require __DIR__.'/../../../config/brief_colors.php'));

        return $entry['name'] ?? $names[$entry['hex']] ?? $entry['hex'];
    }
}
