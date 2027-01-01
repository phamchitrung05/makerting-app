<?php

namespace Modules\VisualStyle\Services\Mixing;

use Illuminate\Support\Facades\Schema;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleVersion;
use Modules\VisualStyle\Services\Dna\VisualIngredientDnaBridge;
use Modules\VisualStyle\Services\VisualStyleDnaAdapter;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ hợp nhất các lớp DNA (Lớp 4 Style phát hành →
 * Lớp 3 nguồn ảnh chỉ định `dna_sources` theo phạm vi ngăn chất liệu →
 * Lớp 2 ghi đè từ brief khách) và dựng `prompt_payload` gọn sạch cho
 * `VisualStyleMixResolverService`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nhận dịch vụ kiểm quyền, ghép màu và ánh xạ DNA.
 * - resolveBaseStyleSnapshot(): ưu tiên DNA phiên bản, dùng DNA Style khi bản chụp thiếu hoặc rỗng.
 * - revertRevokedSections(): trả nhóm lấy từ ảnh đã thu hồi quyền trong bản đã chốt về DNA nền.
 * - applyDesignatedDnaSources() / applySourcesWithMaterial(): ghép nguồn và xét màu nền theo yêu cầu khách.
 * - applyCustomerOverrides(): áp dụng ghi đè từ brief tiếng Việt & mảng `overrides`.
 * - buildPromptPayload(): đóng gói JSON sạch cho Agent (0 rò rỉ thương hiệu/SĐT mẫu).
 * - extractReferenceDna() / mergeDesignatedSection() / applyPendingCompanions(): phụ trợ ghép ngăn.
 * - parseReferenceId() / flattenContentExclusions(): phụ trợ chuẩn hóa nguồn & loại trừ.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Style, nguồn tham khảo và tín hiệu khách.
 * - OUTPUT: DNA, tóm tắt và dữ liệu prompt.
 * =====================================================================
 */
class VisualStyleMixLayerMerger
{
    private readonly VisualStyleMixColorLayer $colors;

    /** CHỨC NĂNG: Khởi tạo. INPUT: Guard, lớp màu và cầu nối. OUTPUT: Bộ hợp nhất. */
    public function __construct(
        private readonly VisualStyleMixGuard $guard,
        VisualColorRoleResolver $colorRoles,
        private readonly VisualIngredientDnaBridge $bridge,
    ) {
        $this->colors = new VisualStyleMixColorLayer($colorRoles);
    }

    /**
     * CHỨC NĂNG: Ưu tiên `VisualStyleVersion::dna_json`, fallback DNA Style khi phiên bản thiếu hoặc rỗng.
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
            if ($ver !== null && is_array($ver->dna_json) && $ver->dna_json !== []) {
                $dna = $ver->dna_json;
            }
        }

        return [$style, $versionNumber, $dna, $this->flattenContentExclusions($dna['content_exclusions'] ?? [])];
    }

    /**
     * CHỨC NĂNG: Thu hồi cả khung, bề mặt và màu đi kèm ảnh đã mất quyền trong bản đã chốt.
     * INPUT : array $lockedDna, array $baseDna (DNA vừa phối lại, không còn ảnh thu hồi), array $dnaSources, vai trò có màu từ nguồn đã chọn.
     * OUTPUT: array<string, mixed>. SIDE EFFECT: đọc `visual_references`.
     *
     * @param  array<string, mixed>  $lockedDna
     * @param  array<string, mixed>  $baseDna
     * @param  array<string, mixed>  $dnaSources
     * @return array<string, mixed>
     */
    public function revertRevokedSections(array $lockedDna, array $baseDna, array $dnaSources, array $sourceRoles = []): array
    {
        $refIds = array_filter(array_map(fn (mixed $spec): ?int => $this->parseReferenceId($spec), $dnaSources));
        $revoked = $refIds === [] ? [] : VisualReference::query()
            ->whereIn('id', array_values($refIds))
            ->where('status', VisualReference::STATUS_REVOKED)
            ->pluck('ingredient_category', 'id')
            ->all();

        $sections = array_keys(array_intersect($refIds, array_keys($revoked)));
        if (($revoked[$refIds['environment'] ?? 0] ?? null) === VisualIngredientCategory::BackgroundTexture->value) {
            $lockedDna = app(VisualBackgroundMaterialRule::class)->restoreRevoked($lockedDna, $baseDna, $refIds, $sourceRoles);
        }
        foreach ($sections as $section) {
            $lockedDna[$section] = $baseDna[$section] ?? [];
        }

        return in_array('composition', $sections, true) ? $this->bridge->replaceFrameFields($lockedDna, $baseDna) : $lockedDna;
    }

    /**
     * CHỨC NĂNG: Hợp nhất Lớp 3 — nạp thông số từng nhóm DNA từ nguồn ảnh chỉ định (`dna_sources`).
     * INPUT : array $resolvedDna, array $dnaSources, array $provenance, list $keptSummary, list $excludedSummary, list $warnings.
     * OUTPUT: array{0: array, 1: array, 2: list, 3: list, 4: list, 5: list<int>, 6: list<string>, 7: list<string>}. SIDE EFFECT: đọc ảnh và bản phân tích.
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>, 2: list<string>, 3: list<string>, 4: list<array<string, mixed>>, 5: list<int>, 6: list<string>, 7: list<string>}
     */
    public function applyDesignatedDnaSources(
        array $resolvedDna, array $dnaSources, array $provenance,
        array $keptSummary, array $excludedSummary, array $warnings,
    ): array {
        return array_slice($this->applySourcesWithMaterial($resolvedDna, $dnaSources, $provenance, $keptSummary, $excludedSummary, $warnings), 0, 8);
    }

    /**
     * CHỨC NĂNG: Ghép nguồn, chọn nhấn và xét màu khách yêu cầu trước khi chọn chữ trên chất liệu nền.
     * INPUT : Dữ liệu lớp 3, ý màu và ghi đè. OUTPUT: Kết quả lớp 3 và ý màu có tên thay mã nhấn đã bỏ.
     * SIDE EFFECT: Bổ sung nền vào ghi đè thiếu nền.
     */
    public function applySourcesWithMaterial(
        array $resolvedDna, array $dnaSources, array $provenance, array $keptSummary,
        array $excludedSummary, array $warnings, array $colorIntent = [], array &$overrides = [],
    ): array {
        $material = null;
        $allowedImgRefs = [];
        $doNotCopy = [];
        $pendingCompanions = [];
        $colorSources = [];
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

            $rawRefDna = $this->extractReferenceDna($ref);
            $doNotCopy = array_merge($doNotCopy, $this->flattenContentExclusions($rawRefDna['content_exclusions'] ?? []));

            $companions = $this->bridge->companionFields($ref->ingredient_category, $section);
            if ($section === 'color_mood' || ($section === 'environment' && $ref->ingredient_category === VisualIngredientCategory::BackgroundTexture->value)) {
                if (is_array($rawRefDna['color_mood'] ?? null) && $rawRefDna['color_mood'] !== []) {
                    $colorSources[$section] = [$ref->id, $this->colors->prepareSource($ref, $rawRefDna['color_mood'], $colorIntent)];
                }
                if ($section === 'color_mood') {
                    continue;
                }
                $material = $ref;
                $materialRule = app(VisualBackgroundMaterialRule::class);
                if (! isset($dnaSources['camera']) && $materialRule->currentFields($ref)) {
                    $companions['camera'] = VisualBackgroundMaterialRule::SURFACE_FIELDS;
                }
            }

            $mergedTraits = $this->mergeDesignatedSection($section, $ref, $resolvedDna, $rawRefDna);
            if ($mergedTraits !== null) {
                $resolvedDna[$section] = $mergedTraits;
                $resolvedDna['section_states'][$section] = VisualStyleDnaAdapter::STATE_APPLICABLE;
                $provenance[$section] = "layer_3_dna_source:ref_{$ref->id}";
                $keptSummary[] = "Giữ nhóm {$section} từ ảnh tham khảo #{$ref->id}";
            }

            if ($companions !== []) {
                $pendingCompanions[] = ['ref_id' => (int) $ref->id, 'raw_dna' => $rawRefDna, 'companions' => $companions];
            }
        }

        if ($material !== null) {
            [$colorSources, $overrides, $warnings] = $materialRule->apply($material, $colorSources, $colorIntent, $overrides, $warnings);
        }
        [$resolvedDna, $provenance, $keptSummary, $sourceRoles] = $this->colors->applySources(
            $resolvedDna, $colorSources, $provenance, $keptSummary,
        );
        [$resolvedDna, $provenance, $keptSummary] = $this->applyPendingCompanions(
            $resolvedDna, $provenance, $keptSummary, $pendingCompanions,
        );

        return [
            $resolvedDna, $provenance, $keptSummary, $excludedSummary, $warnings,
            array_values(array_unique($allowedImgRefs)),
            array_values(array_unique($doNotCopy)),
            $sourceRoles, $colorIntent,
        ];
    }

    /**
     * CHỨC NĂNG: Hợp nhất Lớp 2 — áp dụng ghi đè mới nhất của khách (từ briefText & `overrides`).
     * INPUT : array $resolvedDna, array $parsedBrief, array $explicitOverrides, array $provenance, list $overriddenSummary, list $excludedSummary.
     * OUTPUT: array{0: array, 1: array, 2: list, 3: list, 4: list}. SIDE EFFECT: không.
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>, 2: list<string>, 3: list<string>, 4: list<string>}
     */
    public function applyCustomerOverrides(
        array $resolvedDna,
        array $parsedBrief,
        array $explicitOverrides,
        array $provenance,
        array $overriddenSummary,
        array $excludedSummary,
        array $sourceRoles = [],
    ): array {
        $ov = (array) ($parsedBrief['overrides'] ?? []);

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
                if ($sec !== 'color_mood') {
                    $resolvedDna[$sec] = array_merge(is_array($resolvedDna[$sec] ?? null) ? $resolvedDna[$sec] : [], $explicitOverrides[$sec]);
                }
                $resolvedDna['section_states'][$sec] = VisualStyleDnaAdapter::STATE_APPLICABLE;
                $provenance[$sec] = 'layer_2_customer_override';
                $overriddenSummary[] = "Ghi đè nhóm {$sec}: " . implode(', ', array_keys($explicitOverrides[$sec]));
            }
        }

        return $this->colors->applyCustomer(
            $resolvedDna, $parsedBrief, is_array($explicitOverrides['color_mood'] ?? null) ? $explicitOverrides['color_mood'] : [],
            $sourceRoles, $provenance, $overriddenSummary, $excludedSummary,
        );
    }

    /**
     * CHỨC NĂNG: Đóng gói `prompt_payload` gọn sạch cho Agent Thiết kế (không truyền thư viện hay mẫu cũ).
     *
     * INPUT : Style, DNA, brief, thông số in và quyền ảnh. OUTPUT: Mảng dữ liệu biên dịch.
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

    /**
     * CHỨC NĂNG: Đọc mảng DNA thô từ bản phân tích mới nhất còn hiệu lực của ảnh tham chiếu.
     *
     * INPUT : Ảnh. OUTPUT: DNA còn hiệu lực hoặc mảng rỗng.
     * @return array<string, mixed>
     */
    private function extractReferenceDna(VisualReference $ref): array
    {
        return ($ref->latestAnalysis !== null && ! $ref->latestAnalysis->is_stale && is_array($ref->latestAnalysis->raw_dna_json))
            ? $ref->latestAnalysis->raw_dna_json
            : [];
    }

    /**
     * CHỨC NĂNG: Ghép một nhóm DNA chính từ ảnh tham chiếu; trả `null` nếu ảnh không đóng góp được trường nào.
     *
     * INPUT : Ảnh và nhóm đích. OUTPUT: Nhóm đã ghép hoặc null.
     * @param  array<string, mixed>  $resolvedDna
     * @param  array<string, mixed>  $rawRefDna
     * @return array<string, mixed>|null
     */
    private function mergeDesignatedSection(
        string $section,
        VisualReference $ref,
        array $resolvedDna,
        array $rawRefDna,
    ): ?array {
        $sectionTraits = is_array($rawRefDna[$section] ?? null) ? $rawRefDna[$section] : [];
        if ($sectionTraits === []) {
            return null;
        }

        $currentTraits = is_array($resolvedDna[$section] ?? null) ? $resolvedDna[$section] : [];

        if ($this->bridge->applyTraits($ref->ingredient_category, $section, [], $sectionTraits) === []) {
            return null;
        }

        return $this->bridge->applyTraits($ref->ingredient_category, $section, $currentTraits, $sectionTraits);
    }

    /**
     * CHỨC NĂNG: Ghép khung và bề mặt sau khi duyệt mọi nguồn chính để không phụ thuộc thứ tự chọn ảnh.
     *
     * INPUT : DNA và trường đi kèm. OUTPUT: DNA, nguồn gốc và tóm tắt.
     * @param  array<string, mixed>  $resolvedDna
     * @param  array<string, string>  $provenance
     * @param  list<string>  $keptSummary
     * @param  list<array{ref_id: int, raw_dna: array<string, mixed>, companions: array<string, list<string>>}>  $pendingCompanions
     * @return array{0: array<string, mixed>, 1: array<string, string>, 2: list<string>}
     */
    private function applyPendingCompanions(
        array $resolvedDna,
        array $provenance,
        array $keptSummary,
        array $pendingCompanions,
    ): array {
        $validSections = VisualStyleDnaAdapter::allSections();

        foreach ($pendingCompanions as $item) {
            $refId = $item['ref_id'];
            $rawDna = $item['raw_dna'];

            foreach ($item['companions'] as $targetSection => $fields) {
                if (! in_array($targetSection, $validSections, true) || $fields === []) {
                    continue;
                }

                $sourceTraits = is_array($rawDna[$targetSection] ?? null) ? $rawDna[$targetSection] : [];
                $allowedKeys = array_flip($fields);
                $incoming = array_intersect_key($sourceTraits, $allowedKeys);
                if ($incoming === []) {
                    continue;
                }

                $currentTarget = is_array($resolvedDna[$targetSection] ?? null) ? $resolvedDna[$targetSection] : [];
                $resolvedDna[$targetSection] = array_merge(array_diff_key($currentTarget, $allowedKeys), $incoming);
                $resolvedDna['section_states'][$targetSection] = VisualStyleDnaAdapter::STATE_APPLICABLE;

                if (! str_starts_with($provenance[$targetSection] ?? '', 'layer_3_dna_source:')) {
                    $provenance[$targetSection] = "layer_3_dna_source:ref_{$refId}";
                }

                $label = $targetSection === 'camera' ? 'bề mặt nền' : 'kiểu khung viền';
                $keptSummary[] = "Giữ {$label} từ ảnh tham khảo #{$refId}";
            }
        }

        return [$resolvedDna, $provenance, $keptSummary];
    }

    /** CHỨC NĂNG: Lấy ID ảnh tham chiếu từ dạng số, mảng hoặc `ref:<id>`. INPUT: Nguồn. OUTPUT: ID hoặc null. */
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

    /** CHỨC NĂNG: Gom các nội dung loại trừ. INPUT: Dữ liệu thô. OUTPUT: Chuỗi không trùng. */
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
