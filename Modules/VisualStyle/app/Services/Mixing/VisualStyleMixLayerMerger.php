<?php

namespace Modules\VisualStyle\Services\Mixing;

use Illuminate\Support\Facades\Schema;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceRole;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleVersion;
use Modules\VisualStyle\Services\VisualStyleDnaAdapter;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ hợp nhất các lớp DNA (Lớp 4 Style phát hành →
 * Lớp 3 nguồn ảnh chỉ định `dna_sources` → Lớp 2 ghi đè từ brief khách)
 * và dựng `prompt_payload` gọn sạch cho `VisualStyleMixResolverService`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - resolveBaseStyleSnapshot(): đọc DNA bản phát hành của Style (không đọc nháp).
 * - applyDesignatedDnaSources(): nạp DNA theo từng nhóm ảnh chỉ định có qua `VisualStyleMixGuard`.
 * - applyCustomerOverrides(): áp dụng ghi đè từ brief tiếng Việt & mảng `overrides`.
 * - buildPromptPayload(): đóng gói JSON sạch cho Agent (0 rò rỉ thương hiệu/SĐT mẫu).
 * =====================================================================
 */
class VisualStyleMixLayerMerger
{
    /** CHỨC NĂNG: Nhận các dịch vụ phụ thuộc qua DI. */
    public function __construct(
        private readonly VisualStyleMixGuard $guard,
    ) {}

    /**
     * CHỨC NĂNG: Nạp bản DNA đã phát hành của Style (ưu tiên snapshot `VisualStyleVersion`).
     * INPUT : ?int $styleId, ?int $requestedVersion.
     * OUTPUT: array{0: ?VisualStyle, 1: ?int, 2: array<string, mixed>, 3: list<string>}. SIDE EFFECT: không.
     *
     * @return array{0: ?VisualStyle, 1: ?int, 2: array<string, mixed>, 3: list<string>}
     */
    public function resolveBaseStyleSnapshot(?int $styleId, ?int $requestedVersion): array
    {
        if ($styleId === null || $styleId <= 0) {
            return [null, null, [], []];
        }

        $style = VisualStyle::query()->find($styleId);
        if ($style === null) {
            return [null, null, [], []];
        }

        $versionNumber = $requestedVersion ?: (int) ($style->active_version_number ?: $style->version ?: 1);
        $dna = is_array($style->dna_json) ? $style->dna_json : [];

        if (Schema::hasTable('visual_style_versions')) {
            $ver = VisualStyleVersion::query()
                ->where('visual_style_id', $style->id)
                ->where('version_number', $versionNumber)
                ->first();
            if ($ver !== null && is_array($ver->dna_snapshot_json) && $ver->dna_snapshot_json !== []) {
                $dna = $ver->dna_snapshot_json;
            }
        }

        return [$style, $versionNumber, $dna, $this->flattenContentExclusions($dna['content_exclusions'] ?? [])];
    }

    /**
     * CHỨC NĂNG: Liệt kê các nhóm DNA đang lấy từ ảnh đã bị thu hồi quyền dùng.
     * INPUT : array $dnaSources (vd `['typography' => 'ref:22']`). OUTPUT: list<string>. SIDE EFFECT: không.
     *
     * @param  array<string, mixed>  $dnaSources
     * @return list<string>
     */
    public function revokedSections(array $dnaSources): array
    {
        $refIds = array_filter(array_map(fn (mixed $spec): ?int => $this->parseReferenceId($spec), $dnaSources));
        $revoked = $refIds === [] ? [] : VisualReference::query()
            ->whereIn('id', array_values($refIds))
            ->where('status', VisualReference::STATUS_REVOKED)
            ->pluck('id')
            ->all();

        return array_keys(array_intersect($refIds, $revoked));
    }

    /**
     * CHỨC NĂNG: Hợp nhất Lớp 3 — nạp thông số từng nhóm DNA từ nguồn ảnh chỉ định (`dna_sources`).
     * INPUT : array $resolvedDna, array $dnaSources, array $provenance, list $keptSummary, list $excludedSummary, list $warnings.
     * OUTPUT: array{0: array, 1: array, 2: list, 3: list, 4: list, 5: list<int>, 6: list<string>}. SIDE EFFECT: không.
     *
     * @param  array<string, mixed>  $resolvedDna
     * @param  array<string, mixed>  $dnaSources
     * @param  array<string, string>  $provenance
     * @param  list<string>  $keptSummary
     * @param  list<string>  $excludedSummary
     * @param  list<array<string, mixed>>  $warnings
     * @return array{0: array<string, mixed>, 1: array<string, string>, 2: list<string>, 3: list<string>, 4: list<array<string, mixed>>, 5: list<int>, 6: list<string>}
     */
    public function applyDesignatedDnaSources(
        array $resolvedDna,
        array $dnaSources,
        array $provenance,
        array $keptSummary,
        array $excludedSummary,
        array $warnings,
    ): array {
        $allowedImgRefs = [];
        $doNotCopy = [];
        $validSections = VisualStyleDnaAdapter::allSections();

        foreach ($dnaSources as $section => $sourceSpec) {
            if (! in_array($section, $validSections, true)) {
                continue;
            }

            $refId = $this->parseReferenceId($sourceSpec);
            if ($refId === null) {
                $provenance[$section] = 'layer_3_dna_source:' . (is_scalar($sourceSpec) ? (string) $sourceSpec : 'brief');
                continue;
            }

            $ref = VisualReference::query()->with('latestAnalysis')->find($refId);
            $perm = $this->guard->inspectReferencePermission($ref, $section);
            if ($perm['warning'] !== null) {
                $warnings[] = $perm['warning'];
            }
            if ($perm['exclusion'] !== null) {
                $excludedSummary[] = $perm['exclusion'];
            }
            if (! $perm['allow_dna'] || $ref === null) {
                continue;
            }
            if ($perm['allow_image_gen']) {
                $allowedImgRefs[] = (int) $ref->id;
            }

            $rawRefDna = ($ref->latestAnalysis !== null && ! $ref->latestAnalysis->is_stale && is_array($ref->latestAnalysis->raw_dna_json))
                ? $ref->latestAnalysis->raw_dna_json
                : [];
            $doNotCopy = array_merge($doNotCopy, $this->flattenContentExclusions($rawRefDna['content_exclusions'] ?? []));

            $sectionTraits = is_array($rawRefDna[$section] ?? null) ? $rawRefDna[$section] : [];
            if (
                $section === 'camera'
                && $ref->ingredient_category === VisualIngredientCategory::BackgroundTexture->value
            ) {
                $sectionTraits = array_intersect_key(
                    $sectionTraits,
                    array_flip(VisualReferenceRole::BACKGROUND_CAMERA_SURFACE_FIELDS),
                );
            }
            if ($sectionTraits !== []) {
                $resolvedDna[$section] = array_merge(is_array($resolvedDna[$section] ?? null) ? $resolvedDna[$section] : [], $sectionTraits);
                $resolvedDna['section_states'][$section] = VisualStyleDnaAdapter::STATE_APPLICABLE;
                $provenance[$section] = "layer_3_dna_source:ref_{$ref->id}";
                $keptSummary[] = "Giữ nhóm {$section} từ ảnh tham khảo #{$ref->id}";
            }
        }

        return [
            $resolvedDna,
            $provenance,
            $keptSummary,
            $excludedSummary,
            $warnings,
            array_values(array_unique($allowedImgRefs)),
            array_values(array_unique($doNotCopy)),
        ];
    }

    /**
     * CHỨC NĂNG: Hợp nhất Lớp 2 — áp dụng ghi đè mới nhất của khách (từ briefText & `overrides`).
     * INPUT : array $resolvedDna, array $parsedBrief, array $explicitOverrides, array $provenance, list $overriddenSummary, list $excludedSummary.
     * OUTPUT: array{0: array, 1: array, 2: list, 3: list}. SIDE EFFECT: không.
     *
     * @param  array<string, mixed>  $resolvedDna
     * @param  array<string, mixed>  $parsedBrief
     * @param  array<string, mixed>  $explicitOverrides
     * @param  array<string, string>  $provenance
     * @param  list<string>  $overriddenSummary
     * @param  list<string>  $excludedSummary
     * @return array{0: array<string, mixed>, 1: array<string, string>, 2: list<string>, 3: list<string>}
     */
    public function applyCustomerOverrides(
        array $resolvedDna,
        array $parsedBrief,
        array $explicitOverrides,
        array $provenance,
        array $overriddenSummary,
        array $excludedSummary,
    ): array {
        $ov = (array) ($parsedBrief['overrides'] ?? []);

        if (! empty($ov['color_overridden'])) {
            $hexes = (array) ($parsedBrief['target_colors_hex'] ?? []);
            $resolvedDna['color_mood'] = is_array($resolvedDna['color_mood'] ?? null) ? $resolvedDna['color_mood'] : [];
            if ($hexes !== []) {
                $resolvedDna['color_mood']['background_color'] = $hexes[0];
                $resolvedDna['color_mood']['palette_hex'] = $hexes;
            }
            $provenance['color_mood'] = 'layer_2_customer_override';
            $overriddenSummary[] = 'Ghi đè màu nền/bảng màu theo brief' . ($hexes !== [] ? ' (' . implode(', ', $hexes) . ')' : '');
        }

        if (! empty($ov['remove_character'])) {
            $resolvedDna['subject_rules']['forbidden'] = array_values(array_unique(array_merge(
                (array) ($resolvedDna['subject_rules']['forbidden'] ?? []),
                ['Không vẽ nhân vật hoặc linh vật'],
            )));
            $resolvedDna['decoration'] = is_array($resolvedDna['decoration'] ?? null) ? $resolvedDna['decoration'] : [];
            $resolvedDna['decoration']['excluded_motifs'] = array_values(array_unique(array_merge(
                (array) ($resolvedDna['decoration']['excluded_motifs'] ?? []),
                ['nhân vật', 'mascot'],
            )));
            $excludedSummary[] = 'Loại bỏ nhân vật/linh vật theo yêu cầu khách';
        }

        if (! empty($ov['subject_swap'])) {
            $overriddenSummary[] = 'Đổi chủ thể chính sang: ' . $ov['subject_swap'];
        }

        if (! empty($ov['brand_emphasis'])) {
            $resolvedDna['typography'] = is_array($resolvedDna['typography'] ?? null) ? $resolvedDna['typography'] : [];
            $resolvedDna['typography']['primary_emphasis'] = 'brand_name_prominent';
            $overriddenSummary[] = 'Tăng kích thước & điểm nhấn chữ: ' . $ov['brand_emphasis'];
        }

        foreach (VisualStyleDnaAdapter::allSections() as $sec) {
            if (is_array($explicitOverrides[$sec] ?? null) && $explicitOverrides[$sec] !== []) {
                $resolvedDna[$sec] = array_merge(is_array($resolvedDna[$sec] ?? null) ? $resolvedDna[$sec] : [], $explicitOverrides[$sec]);
                $resolvedDna['section_states'][$sec] = VisualStyleDnaAdapter::STATE_APPLICABLE;
                $provenance[$sec] = 'layer_2_customer_override';
                $overriddenSummary[] = "Ghi đè nhóm {$sec}: " . implode(', ', array_keys($explicitOverrides[$sec]));
            }
        }

        return [$resolvedDna, $provenance, $overriddenSummary, $excludedSummary];
    }

    /**
     * CHỨC NĂNG: Đóng gói `prompt_payload` gọn sạch cho Agent Thiết kế (không truyền thư viện hay mẫu cũ).
     *
     * @param  array<string, mixed>  $resolvedDna
     * @param  array<string, mixed>  $brief
     * @param  array<string, mixed>  $printProfile
     * @param  list<int>  $allowedImageGenRefIds
     * @param  list<string>  $doNotCopy
     * @param  list<array<string, mixed>>  $warnings
     * @return array<string, mixed>
     */
    public function buildPromptPayload(
        ?VisualStyle $style,
        ?int $styleVersion,
        string $designType,
        array $resolvedDna,
        array $brief,
        array $printProfile,
        array $allowedImageGenRefIds,
        array $doNotCopy,
        array $warnings,
    ): array {
        $dnaClean = [];
        foreach (VisualStyleDnaAdapter::allSections() as $sec) {
            if (is_array($resolvedDna[$sec] ?? null) && $resolvedDna[$sec] !== []) {
                $dnaClean[$sec] = $resolvedDna[$sec];
            }
        }

        return [
            'design_type'              => $designType,
            'base_style'               => $style ? ['id' => $style->id, 'name' => $style->name, 'version' => $styleVersion] : null,
            'dna'                      => $dnaClean,
            'subject_rules'            => $resolvedDna['subject_rules'] ?? ['preserve' => [], 'forbidden' => []],
            'customer_brief'           => $brief,
            'print_profile'            => $printProfile,
            'allowed_reference_ids'    => $allowedImageGenRefIds,
            'do_not_copy_from_samples' => $doNotCopy,
            'warnings'                 => array_column($warnings, 'message'),
        ];
    }

    /** CHỨC NĂNG: Lấy ID ảnh tham chiếu từ dạng số, mảng hoặc `ref:<id>`. */
    private function parseReferenceId(mixed $spec): ?int
    {
        if (is_int($spec) && $spec > 0) {
            return $spec;
        }
        if (is_array($spec) && is_numeric($spec['reference_id'] ?? null)) {
            return (int) $spec['reference_id'];
        }
        if (is_string($spec) && preg_match('/^ref[_:](\d+)$/i', trim($spec), $m) === 1) {
            return (int) $m[1];
        }

        return null;
    }

    /** @return list<string> */
    private function flattenContentExclusions(mixed $exclusions): array
    {
        if (! is_array($exclusions)) {
            return [];
        }
        $out = [];
        foreach ($exclusions as $val) {
            if (is_string($val) && trim($val) !== '') {
                $out[] = trim($val);
            } elseif (is_array($val)) {
                foreach ($val as $item) {
                    if (is_string($item) && trim($item) !== '') {
                        $out[] = trim($item);
                    }
                }
            }
        }

        return array_values(array_unique($out));
    }
}
