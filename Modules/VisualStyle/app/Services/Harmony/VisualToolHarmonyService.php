<?php

namespace Modules\VisualStyle\Services\Harmony;

use InvalidArgumentException;
use Modules\VisualStyle\DTOs\VisualColorIntentDto;
use Modules\VisualStyle\Enums\VisualColorHarmony;
use Modules\VisualStyle\Services\Imaging\VisualColorMetrics;
use Modules\VisualStyle\Services\Matching\VisualToolInputService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Điều phối phối màu thuần PHP, giữ màu khóa và kiểm tra WCAG.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nhận các dịch vụ màu hiện có.
 * - suggest(): xác thực và đóng gói chín phương án cùng ý màu cho resolver.
 * - companion(): tạo màu đồng hành khi chỉ có một màu gốc.
 * - palette(): áp khóa màu, giới hạn nhấn và hoàn lại tỷ lệ cho nền.
 * - surface(): tạo nền/chữ không trùng màu gốc, đúng độ sáng yêu cầu.
 * - avoided(): so khoảng cách OKLab hoặc tên màu cấm.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Tham số tool → phương án màu; không gọi AI/DB.
 * =====================================================================
 */
final readonly class VisualToolHarmonyService
{
    /** CHỨC NĂNG: Nhận phụ thuộc. INPUT: Bộ gợi ý, đổi màu, đo màu. OUTPUT: Dịch vụ thuần PHP. */
    public function __construct(
        private VisualPaletteHarmonySuggestionService $suggestions,
        private VisualOklchConverter $converter,
        private VisualColorMetrics $metrics,
    ) {}

    /**
     * CHỨC NĂNG: Tính các phương án hợp lệ và DTO dùng trực tiếp cho phối trộn.
     * INPUT: Tham số đã giải mã từ SDK/Workflow. OUTPUT: Mảng kết quả; InvalidArgumentException khi nhập sai.
     */
    public function suggest(array $args): array
    {
        $raw = VisualToolInputService::strings($args['anchor_hexes'] ?? $args['anchor_hexes_json'] ?? null, 'anchor_hexes');
        $anchors = [];
        foreach ($raw as $value) {
            $anchors[] = $this->metrics->normalizeHex($value)
                ?? throw new InvalidArgumentException("Mã HEX không hợp lệ: {$value}.");
        }
        $anchors = array_values(array_unique($anchors));
        if (count($anchors) < 1 || count($anchors) > 5) {
            throw new InvalidArgumentException('Cần từ 1 đến 5 màu HEX khác nhau.');
        }
        $type = $args['harmony_type'] ?? null;
        $type = $type === '' ? null : $type;
        if ($type !== null && (! is_string($type) || ! VisualColorHarmony::tryFrom($type))) {
            throw new InvalidArgumentException('Kiểu phối màu không hợp lệ.');
        }
        $lock = $args['lock_mode'] ?? 'brand_preservation';
        if (! in_array($lock, ['strict_palette', 'brand_preservation', 'expand_neutral'], true)) {
            throw new InvalidArgumentException('Chế độ khóa màu không hợp lệ.');
        }
        $light = filter_var($args['prefer_light_background'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($light === null || is_array($args['prefer_light_background'] ?? null)) {
            throw new InvalidArgumentException('prefer_light_background phải là boolean.');
        }
        $avoid = VisualToolInputService::avoid($args['avoid_colors'] ?? $args['avoid_colors_json'] ?? null);
        $single = count($anchors) === 1;
        $mains = $single ? [$anchors[0], $this->companion($anchors[0], $type)] : (count($anchors) === 2 ? $anchors : null);
        $result = $this->suggestions->suggest(array_map(static fn ($hex) => ['hex' => $hex], $anchors), $mains);
        $selected = $type ?? ($single ? 'monochromatic' : $result['detected']);
        $options = [];
        foreach ($result['options'] as $option) {
            if ($type !== null && $option['key'] !== $type) {
                continue;
            }
            $option['colors'] = $this->palette($option['colors'], $anchors, $result['mains'], $lock, $light, $avoid);
            $roles = array_column($option['colors'], 'hex', 'role');
            $option['wcag_contrast_ratio'] = $this->metrics->contrastRatio($roles['text'], $roles['background']);
            $option['wcag_aa_passed'] = $option['wcag_contrast_ratio'] >= 4.5;
            $options[] = $option;
        }
        $chosen = array_values(array_filter($options, static fn ($option) => $option['key'] === $selected))[0];
        $warnings = [];
        foreach ($anchors as $hex) {
            if ($this->avoided($hex, $avoid)) {
                $warnings[] = ['code' => 'anchor_conflicts_with_avoid', 'hex' => $hex,
                    'message' => "Giữ màu thương hiệu {$hex} dù trùng màu cần tránh."];
            }
        }

        return [
            'ok' => true, 'anchor_hexes' => $anchors, 'mains' => $result['mains'],
            'single_anchor_derived_secondary' => $single, 'hue_difference' => $result['hue_difference'],
            'detected' => $result['detected'], 'selected_harmony' => $selected,
            'lock_mode' => $lock, 'prefer_light_background' => $light,
            'wcag_contrast_ratio' => $chosen['wcag_contrast_ratio'], 'wcag_aa_passed' => $chosen['wcag_aa_passed'],
            'options' => $options,
            'recommended_color_intent' => VisualColorIntentDto::fromArray([
                'roles' => $chosen['colors'], 'avoid' => $avoid, 'questions' => [],
            ], 'ai')->toArray(),
            'warnings' => $warnings,
        ];
    }

    /** CHỨC NĂNG: Sinh cặp khác màu kể cả màu trung tính. INPUT: HEX gốc, kiểu phối. OUTPUT: HEX đồng hành. */
    private function companion(string $hex, ?string $type): string
    {
        $base = $this->converter->fromHex($hex);
        $offsets = $type === null ? [] : VisualColorHarmony::from($type)->offsets();
        if ($offsets) {
            $other = $this->converter->toHex(max(0.35, min(0.72, $base['l'])), max(0.06, min(0.15, $base['c'])), $base['h'] + $offsets[0]);
            if ($other !== $hex) {
                return $other;
            }
        }
        $l = $base['l'] <= 0.53 ? min(0.78, max(0.28, $base['l'] + 0.22)) : max(0.28, $base['l'] - 0.22);

        return $this->converter->toHex($l, $base['c'], $base['h']);
    }

    /**
     * CHỨC NĂNG: Bảo toàn toàn bộ màu gốc; chỉ giới hạn số nhấn sinh thêm.
     * INPUT: Bảng gợi ý, màu gốc/chính, khóa, nền sáng, avoid. OUTPUT: Tối đa 8 vai trò, tổng tỷ lệ 1.
     */
    private function palette(array $colors, array $anchors, array $mains, string $lock, bool $light, array $avoid): array
    {
        $originals = array_values(array_unique([...array_intersect($mains, $anchors), ...$anchors]));
        $rows = [];
        foreach ($originals as $index => $hex) {
            $rows[] = ['role' => match ($index) { 0 => 'primary', 1 => 'secondary', default => 'accent' },
                'hex' => $hex, 'ratio' => $index === 0 ? 0.25 : ($index === 1 ? 0.15 : 0.03)];
        }
        $hue = $this->converter->fromHex($originals[0])['h'];
        $background = $this->surface($light ? 0.97 : 0.18, 0.013, $hue, $originals);
        $text = $this->surface($light ? 0.25 : 0.96, 0.02, $hue, [...$originals, $background], $background);
        $rows[] = ['role' => 'text', 'hex' => $text, 'ratio' => 0.08];
        // DTO hiện có chỉ giữ tám dòng: chừa chỗ cho màu khóa và hai bề mặt.
        $max = min(8 - count($originals) - 2, match ($lock) { 'strict_palette' => 0, 'brand_preservation' => 1, default => 3 });
        $added = 0;
        foreach ($colors as $row) {
            if ($added >= $max) {
                break;
            }
            if ($row['role'] !== 'accent' || in_array($row['hex'], [...$originals, $background, $text], true)) {
                continue;
            }
            $added++;
            // Không bù bằng nhấn khác: tỷ lệ nhấn bị cấm sẽ được trả về nền.
            if (! $this->avoided($row['hex'], $avoid)) {
                $rows[] = $row;
            }
        }
        $rows[] = ['role' => 'background', 'hex' => $background, 'ratio' => round(1 - array_sum(array_column($rows, 'ratio')), 8)];

        return $rows;
    }

    /** CHỨC NĂNG: Tìm bề mặt riêng biệt trong dải sáng/tối. INPUT: LCH, màu đã dùng, nền. OUTPUT: HEX đạt WCAG nếu là chữ. */
    private function surface(float $l, float $c, float $h, array $used, ?string $background = null): string
    {
        for ($i = 0; $i <= 30; $i++) {
            $level = $l + ($l > 0.9 ? -1 : 1) * $i * 0.001;
            $hex = $this->converter->toHex($level, $c, $h);
            if (! in_array($hex, $used, true) && ($background === null || $this->metrics->contrastRatio($hex, $background) >= 4.5)) {
                return $hex;
            }
        }
        throw new InvalidArgumentException('Không tìm được cặp nền/chữ đạt tương phản.');
    }

    /** CHỨC NĂNG: Nhận diện màu cấm theo yêu cầu tool. INPUT: HEX, dòng avoid. OUTPUT: Có trùng màu cấm hay không. */
    private function avoided(string $hex, array $avoid): bool
    {
        foreach ($avoid as $row) {
            if ($row['name'] !== null
                ? $this->metrics->colorName($hex) === $this->metrics->colorName($row['hex'])
                : $this->converter->distance($hex, $row['hex']) < 0.12) {
                return true;
            }
        }

        return false;
    }
}
