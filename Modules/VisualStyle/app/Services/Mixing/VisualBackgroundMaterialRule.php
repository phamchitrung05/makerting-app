<?php

namespace Modules\VisualStyle\Services\Mixing;

use Modules\VisualStyle\DTOs\VisualColorIntentDto;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Services\Imaging\VisualColorMetrics;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Ghép bề mặt và giữ màu đo của vật liệu khó đổi màu khi mượn bảng màu.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nhận bộ ghép vai trò và bộ đo tương phản.
 * - apply(): xét yêu cầu khách, điều chỉnh nguồn màu và cảnh báo.
 * - preserveBackground(): giữ nền khi chốt mẫu ghép chéo.
 * - restoreRevoked(): gỡ bề mặt và màu đi kèm ảnh bị thu hồi.
 * - currentFields(): kiểm tra ngăn và hiệu lực của DNA riêng.
 * - fixedBackground(): lấy màu đo khi vật liệu khó đổi màu.
 * - withBackground(): thay nền và chọn lại chữ trong chính bảng màu.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Ảnh nguồn environment, bảng màu và yêu cầu khách.
 * - OUTPUT: Nhóm màu hoặc các nguồn, ghi đè và cảnh báo đã điều chỉnh.
 * =====================================================================
 */
final class VisualBackgroundMaterialRule
{
    public const SURFACE_FIELDS = ['surface_texture', 'texture_intensity'];

    /** CHỨC NĂNG: Khởi tạo. INPUT: Dịch vụ màu. OUTPUT: Luật phối nền. */
    public function __construct(
        private readonly VisualColorRoleResolver $resolver,
        private readonly VisualColorMetrics $metrics,
    ) {}

    /**
     * CHỨC NĂNG: Xét màu nền trước khi ghép bảng màu và áp yêu cầu khách.
     * INPUT : Ảnh nền đã kiểm quyền, nguồn màu, ý màu, ghi đè và cảnh báo.
     * OUTPUT: Nguồn, ghi đè dùng riêng cho lần phối này và cảnh báo.
     */
    public function apply(VisualReference $material, array $sources, array $intent, array $overrides, array $warnings): array
    {
        $background = $this->fixedBackground($material);
        if ($background === null) {
            return [$sources, $overrides, $warnings];
        }

        $explicit = (array) ($overrides['color_mood'] ?? []);
        $roles = array_column($this->resolver->roles($explicit), 'hex', 'role');
        $requested = VisualColorIntentDto::fromArray($intent, 'staff')->hex('background');
        $override = $this->metrics->normalizeHex($explicit['background_color'] ?? null) ?? $roles['background'] ?? null;
        if (($requested ?? $override ?? $background) !== $background) {
            $warnings[] = [
                'code' => 'background_material_recolored',
                'severity' => 'warning',
                'message' => "Chất liệu nền #{$material->id} khó đổi màu (ví dụ gỗ, giấy kraft). Bản phối đang đổi nền theo yêu cầu khách, hãy kiểm tra lại.",
            ];

            return [$sources, $overrides, $warnings];
        }

        if (! empty($explicit['color_roles']) || ! empty($explicit['palette_hex'])) {
            // Lớp ghi đè thay cả bảng. Chỉ bổ sung nền, giữ nguyên chữ khách đã chọn.
            if (! isset($roles['background'])) {
                $overrides['color_mood'] = $this->resolver->mergeLayer($explicit, ['background_color' => $background]);
            }
        } elseif (isset($sources['color_mood']) && $this->resolver->hexes($sources['color_mood'][1]) !== []) {
            $sources['color_mood'][1] = $this->withBackground($sources['color_mood'][1], $background);
        }

        return [$sources, $overrides, $warnings];
    }

    /**
     * CHỨC NĂNG: Giữ màu vật liệu trên bảng màu đã ghép khi chốt mẫu, rồi áp lại màu khách yêu cầu.
     * INPUT : Nhóm color_mood, ảnh chất liệu nền, ý màu và ghi đè của khách.
     * OUTPUT: Nhóm màu đã đồng bộ hoặc nguyên bản nếu không có nền cần giữ.
     * SIDE EFFECT: Đọc latestAnalysis nếu ảnh chưa nạp quan hệ này.
     */
    public function preserveBackground(array $color, VisualReference $material, array $intent = [], array $overrides = []): array
    {
        if ($this->resolver->hexes($color) === []) {
            $background = $this->fixedBackground($material);

            return $background === null ? $color : $this->withBackground($color, $background);
        }
        [$sources] = $this->apply($material, ['color_mood' => [$material->id, $color]], $intent, $overrides, []);
        $kept = $sources['color_mood'][1];

        // Truyền đủ vai trò để yêu cầu màu chủ đạo không xóa các màu còn lại của bảng.
        return $kept === $color ? $color
            : $this->resolver->applyIntent($kept, VisualColorIntentDto::fromArray($intent, 'staff'), VisualColorIntentDto::ROLES);
    }

    /**
     * CHỨC NĂNG: Khôi phục phần ảnh nền từng đóng góp vào bản đã chốt khi thu hồi quyền.
     * INPUT : Bản chốt, DNA đã loại ảnh, ID nguồn và vai trò màu còn hiệu lực.
     * OUTPUT: DNA không còn bề mặt và màu phụ thuộc vào ảnh bị thu hồi.
     * SIDE EFFECT: Đọc bản phân tích để phân biệt ảnh cũ với nền có DNA riêng.
     */
    public function restoreRevoked(array $locked, array $base, array $refIds, array $sourceRoles): array
    {
        $analysis = VisualReferenceAnalysis::query()->where('visual_reference_id', $refIds['environment'])
            ->where('is_stale', false)->latest('id')->first();
        $ingredient = $analysis?->ingredient_dna_json;
        $own = ($ingredient['category'] ?? null) === VisualIngredientCategory::BackgroundTexture->value;
        $measured = $this->resolver->backgroundHex((array) ($analysis?->raw_dna_json['color_mood'] ?? []));
        if ($sourceRoles === [] || ($own && ($ingredient['fields']['recolorable'] ?? null) === false
            && $measured !== null && $measured === $this->resolver->backgroundHex((array) ($locked['color_mood'] ?? [])))) {
            $locked['color_mood'] = $base['color_mood'] ?? [];
        }
        if ($own && ! isset($refIds['camera'])) {
            $fields = array_flip(self::SURFACE_FIELDS);
            $locked['camera'] = array_diff_key((array) ($locked['camera'] ?? []), $fields)
                + array_intersect_key((array) ($base['camera'] ?? []), $fields);
        }

        return $locked;
    }

    /**
     * CHỨC NĂNG: Nhận diện ảnh nền có DNA riêng đúng phiên bản.
     * INPUT : Ảnh nguồn. OUTPUT: Các trường riêng hoặc mảng rỗng nếu không còn hiệu lực.
     */
    public function currentFields(VisualReference $material): array
    {
        $category = VisualIngredientCategory::BackgroundTexture->value;
        if ($material->ingredient_category !== $category || $material->status === VisualReference::STATUS_REVOKED) {
            return [];
        }
        $analysis = $material->latestAnalysis;
        $dna = $analysis?->ingredient_dna_json;
        if ($analysis === null || $analysis->is_stale || $analysis->reference_revision !== $material->revision
            || ($analysis->ingredient_category ?? $category) !== $category
            || ($dna['category'] ?? null) !== $category || ! is_array($dna['fields'] ?? null)) {
            return [];
        }

        return $dna['fields'];
    }

    /** CHỨC NĂNG: Lấy nền khó đổi. INPUT: Ảnh chất liệu. OUTPUT: Mã màu đo hoặc null. */
    private function fixedBackground(VisualReference $material): ?string
    {
        if (($this->currentFields($material)['recolorable'] ?? null) !== false) {
            return null;
        }

        return $this->resolver->backgroundHex((array) ($material->latestAnalysis->raw_dna_json['color_mood'] ?? []));
    }

    /**
     * CHỨC NĂNG: Xét mọi màu kể cả nền cũ trước khi thay vai trò và tính lại sắc thái.
     * INPUT : Bảng màu và nền đo. OUTPUT: Nhóm màu đã giữ nền và ưu tiên chữ dễ đọc.
     */
    private function withBackground(array $color, string $background): array
    {
        $roles = [['role' => 'background', 'hex' => $background]];
        $text = array_column($this->resolver->roles($color), 'hex', 'role')['text'] ?? null;
        if ($text !== null && $this->metrics->contrastRatio($text, $background) < 4.5) {
            $candidates = $this->resolver->hexes($color);
            $ratios = array_map(fn (string $hex) => $this->metrics->contrastRatio($hex, $background), $candidates);
            $roles[] = ['role' => 'text', 'hex' => $candidates[array_search(max($ratios), $ratios, true)]];
        }

        return $this->resolver->applyIntent($color, VisualColorIntentDto::fromArray(['roles' => $roles], 'staff'));
    }
}
