<?php

namespace Modules\VisualStyle\Services\Embedding;

use Modules\VisualStyle\DTOs\StyleEmbeddingDocumentDto;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceRole;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleEmbedding;
use Modules\VisualStyle\Models\VisualStyleReference;
use Modules\VisualStyle\Services\Ingredients\VisualIngredientDescriptionBuilder;
use Modules\VisualStyle\Services\VisualStyleDnaAdapter;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ dựng văn bản sạch 8 DNA phục vụ lập chỉ mục vector
 * (`VisualStyleEmbeddingTextBuilder`).
 * =====================================================================
 *
 * Nguyên tắc bắt buộc (Task 2.1):
 * - Chỉ ghép mô tả phong cách 8 DNA, kỹ thuật vẽ, kiểu chữ, bảng màu,
 *   nhãn loại thiết kế (`design_type`) và tags taxonomy.
 * - **Loại trừ 100% `content_exclusions`** (`brand_names`, `product_names`,
 *   `contact_info`, `characters_or_mascots`, `sample_text`) và tự gột sạch
 *   mọi từ khóa loại trừ + SĐT / email / URL vô tình lọt vào `style_summary`
 *   hoặc `description`, tránh rò rỉ thương hiệu mẫu khi tìm Style.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - buildForStyle(): dựng `StyleEmbeddingDocumentDto` cho 1 `VisualStyle`.
 * - buildForReference(): lập chỉ mục ảnh, kể cả dáng khung khi mô tả đã sửa tay.
 * - __construct() / primarySectionsForCategory(): nhận bộ lọc và xác định nhóm chính.
 * - scrubWithExclusions(): ủy quyền gột sạch văn bản sang `VisualContentScrubber`.
 * - formatDnaSections() / renderFieldValue() / extractPaletteMeta(): helper nội bộ.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Style hoặc ảnh tham khảo và các nguồn cần loại trừ.
 * - OUTPUT: Văn bản tìm kiếm sạch và dữ liệu lập chỉ mục.
 * =====================================================================
 */
class VisualStyleEmbeddingTextBuilder
{
    /** @var list<string> 5 ngăn rời dùng chung cho mọi loại ấn phẩm khi chưa gắn Style. */
    private const STANDALONE_INGREDIENT_CATEGORIES = [
        VisualIngredientCategory::Typography->value,
        VisualIngredientCategory::LayoutFrame->value,
        VisualIngredientCategory::BackgroundTexture->value,
        VisualIngredientCategory::ColorPalette->value,
        VisualIngredientCategory::DecorationMotif->value,
    ];

    private readonly VisualContentScrubber $scrubber;

    /**
     * CHỨC NĂNG: Khởi tạo builder văn bản chỉ mục vector với bộ lọc dùng chung.
     * INPUT : ?VisualContentScrubber $scrubber. OUTPUT: void. SIDE EFFECT: không.
     */
    public function __construct(?VisualContentScrubber $scrubber = null)
    {
        $this->scrubber = $scrubber ?? new VisualContentScrubber();
    }

    /**
     * CHỨC NĂNG: Gột sạch văn bản theo một hoặc nhiều nguồn `content_exclusions` (ủy quyền sang `VisualContentScrubber`).
     * INPUT : string $text, mixed ...$exclusionSources. OUTPUT: string. SIDE EFFECT: không.
     */
    public function scrubWithExclusions(string $text, mixed ...$exclusionSources): string
    {
        return $this->scrubber->scrubWithExclusions($text, ...$exclusionSources);
    }

    /**
     * CHỨC NĂNG: Dựng tài liệu văn bản sạch 8 DNA + metadata màu/họ ảnh cho 1 `VisualStyle`.
     * INPUT : VisualStyle $style. OUTPUT: StyleEmbeddingDocumentDto. SIDE EFFECT: chỉ đọc DB/quan hệ.
     */
    public function buildForStyle(VisualStyle $style): StyleEmbeddingDocumentDto
    {
        $style->loadMissing([
            'tags',
            'categories',
            'styleReferences' => static fn ($q) => $q
                ->where('review_state', VisualStyleReference::REVIEW_APPROVED)
                ->where('is_negative_example', false)
                ->with(['reference.latestAnalysis']),
        ]);

        $designType = (string) ($style->design_type ?: VisualDesignType::ProductPhoto->value);
        $canonical = VisualStyleDnaAdapter::toCanonicalV2(
            rawDna: is_array($style->dna_json) ? $style->dna_json : [],
            schemaVersion: (string) ($style->schema_version ?: '1.0'),
            designType: $designType,
        );
        $filtered = VisualStyleDnaAdapter::forDesignType($canonical, $designType);

        // Gom toàn bộ cụm loại trừ từ DNA của Style + tất cả ảnh tham chiếu tích cực đã gắn
        $exclusionSources = [$canonical['content_exclusions'] ?? []];
        $paletteLab = [];
        $paletteHex = [];
        $familyKeys = [];
        $eligibleRefIds = [];

        foreach ($style->styleReferences as $link) {
            $ref = $link->reference;
            if ($ref === null || $ref->status === VisualReference::STATUS_REVOKED) {
                continue;
            }
            if ($ref->usage_scope !== VisualReferenceUsageScope::LibraryShared->value) {
                continue;
            }
            if ($link->role === VisualReferenceRole::NegativeExample->value) {
                continue;
            }

            $eligibleRefIds[] = (int) $ref->id;
            $familyKeys[] = $ref->duplicate_family_key ?: ('ref_' . $ref->id);

            $analysis = $ref->latestAnalysis;
            if ($analysis instanceof VisualReferenceAnalysis && ! $analysis->is_stale) {
                $exclusionSources[] = $analysis->content_exclusions_json ?? [];
            }

            [$refHex, $refLab] = $this->extractPaletteMeta($ref->python_metrics_json);
            $paletteHex = array_merge($paletteHex, $refHex);
            $paletteLab = array_merge($paletteLab, $refLab);
        }

        $excludedTerms = $this->scrubber->collectTerms(...$exclusionSources);
        $dnaPaletteHex = is_array($filtered['color_mood']['palette_hex'] ?? null)
            ? array_values(array_filter(array_map('strval', $filtered['color_mood']['palette_hex'])))
            : [];
        $paletteHex = array_values(array_unique(array_merge($dnaPaletteHex, $paletteHex)));

        $lines = [];
        $preset = VisualStyleDnaAdapter::resolvePreset($designType);
        $lines[] = 'design_type: ' . $designType . ' (' . (string) ($preset['label'] ?? $designType) . ')';

        $cleanName = $this->scrubber->scrub((string) $style->name, $excludedTerms);
        if ($cleanName !== '') {
            $lines[] = 'style_name: ' . $cleanName;
        }

        $cleanDesc = $this->scrubber->scrub((string) ($style->description ?? ''), $excludedTerms);
        if ($cleanDesc !== '') {
            $lines[] = 'description: ' . $cleanDesc;
        }

        $cleanSummary = $this->scrubber->scrub((string) ($filtered['style_summary'] ?? ''), $excludedTerms);
        if ($cleanSummary !== '') {
            $lines[] = 'style_summary: ' . $cleanSummary;
        }

        $cleanConstraints = $this->scrubber->scrub((string) ($filtered['style_constraints'] ?? ''), $excludedTerms);
        if ($cleanConstraints !== '') {
            $lines[] = 'style_constraints: ' . $cleanConstraints;
        }

        foreach ($this->formatDnaSections($filtered, $excludedTerms) as $sectionLine) {
            $lines[] = $sectionLine;
        }

        $tagNames = array_values(array_unique(array_filter(array_merge(
            $style->tags->pluck('name')->map('strval')->all(),
            $style->categories->pluck('name')->map('strval')->all(),
            is_array($filtered['tag_suggestions'] ?? null) ? array_map('strval', $filtered['tag_suggestions']) : [],
        ))));
        $cleanTags = array_values(array_filter(array_map(
            fn (string $t): string => $this->scrubber->scrub($t, $excludedTerms),
            $tagNames,
        )));
        if ($cleanTags !== []) {
            $lines[] = 'tags: ' . implode(', ', $cleanTags);
        }

        $indexedText = trim(implode("\n", $lines));
        $versionNumber = (int) ($style->active_version_number ?: $style->version ?: 1);

        return new StyleEmbeddingDocumentDto(
            entityType: VisualStyleEmbedding::TYPE_STYLE_DNA,
            entityId: (int) $style->id,
            visualStyleId: (int) $style->id,
            visualReferenceId: null,
            styleVersionNumber: $versionNumber,
            designType: $designType,
            indexedText: $indexedText,
            contentHash: hash('sha256', "style:{$designType}:{$indexedText}"),
            metadata: [
                'style_id'              => (int) $style->id,
                'style_version'         => $versionNumber,
                'design_type'           => $designType,
                'palette_hex'           => array_slice($paletteHex, 0, 8),
                'palette_lab'           => array_slice($paletteLab, 0, 8),
                'tags'                  => array_slice($cleanTags, 0, 20),
                'duplicate_family_keys' => array_values(array_unique($familyKeys)),
                'eligible_reference_ids'=> $eligibleRefIds,
            ],
            excludedTermsCount: count($excludedTerms),
        );
    }

    /**
     * CHỨC NĂNG: Dựng tài liệu văn bản sạch 8 DNA cho 1 `VisualReference` hợp lệ (`library_shared`).
     *            Chất liệu rời (5 ngăn rời, không gắn Style, không truyền `$designType`) giữ `designType = null`,
     *            không gọi `forDesignType()`, không in `design_type:` và luôn giữ nhóm DNA chính của ngăn.
     * INPUT : VisualReference $reference, ?int $primaryStyleId, ?string $designType.
     * OUTPUT: StyleEmbeddingDocumentDto. SIDE EFFECT: chỉ đọc DB/quan hệ.
     */
    public function buildForReference(
        VisualReference $reference,
        ?int $primaryStyleId = null,
        ?string $designType = null,
    ): StyleEmbeddingDocumentDto {
        $reference->loadMissing(['latestAnalysis', 'styleLinks.style']);
        $analysis = $reference->latestAnalysis;

        $categoryEnum = VisualIngredientCategory::tryFrom((string) ($reference->ingredient_category ?? ''))
            ?? VisualIngredientCategory::FullDesign;
        $categoryCode = $categoryEnum->value;
        $categoryLabel = $categoryEnum->label();
        $isIngredientCategory = in_array($categoryCode, self::STANDALONE_INGREDIENT_CATEGORIES, true);

        $resolvedStyleId = $primaryStyleId;
        $resolvedDesignType = ($designType !== null && trim($designType) !== '') ? trim($designType) : null;
        if ($resolvedStyleId === null || $resolvedDesignType === null) {
            $firstLink = $reference->styleLinks
                ->first(static fn (VisualStyleReference $l): bool => ! $l->is_negative_example && $l->style !== null);
            if ($firstLink !== null && $firstLink->style !== null) {
                $resolvedStyleId ??= (int) $firstLink->visual_style_id;
                $resolvedDesignType ??= (string) ($firstLink->style->design_type ?: VisualDesignType::ProductPhoto->value);
            }
        }

        $isStandaloneIngredient = $isIngredientCategory && $resolvedStyleId === null && $resolvedDesignType === null;
        if (! $isStandaloneIngredient) {
            $resolvedDesignType = $resolvedDesignType ?: VisualDesignType::ProductPhoto->value;
        }

        $hasFreshAnalysis = $analysis instanceof VisualReferenceAnalysis && ! $analysis->is_stale;
        $rawDna = ($hasFreshAnalysis && is_array($analysis->raw_dna_json)) ? $analysis->raw_dna_json : [];
        if ($hasFreshAnalysis && is_array($analysis->section_states_json) && $analysis->section_states_json !== [] && ! is_array($rawDna['section_states'] ?? null)) {
            $rawDna['section_states'] = $analysis->section_states_json;
        }

        $canonical = VisualStyleDnaAdapter::toCanonicalV2($rawDna, '2.0', $resolvedDesignType);
        $dnaForIndex = $isStandaloneIngredient ? $canonical : VisualStyleDnaAdapter::forDesignType($canonical, $resolvedDesignType);
        $excludedTerms = $this->scrubber->collectTerms($canonical['content_exclusions'] ?? [], $analysis?->content_exclusions_json ?? []);

        $lines = [];
        if (! $isStandaloneIngredient && $resolvedDesignType !== null) {
            $preset = VisualStyleDnaAdapter::resolvePreset($resolvedDesignType);
            $lines[] = 'design_type: ' . $resolvedDesignType . ' (' . (string) ($preset['label'] ?? $resolvedDesignType) . ')';
        }
        $cleanCategory = $this->scrubber->scrub("{$categoryCode} ({$categoryLabel})", $excludedTerms);
        if ($cleanCategory !== '') {
            $lines[] = 'ingredient_category: ' . $cleanCategory;
        }
        $cleanTitle = $this->scrubber->scrub((string) ($reference->title ?? ''), $excludedTerms);
        if ($cleanTitle !== '') {
            $lines[] = 'title: ' . $cleanTitle;
        }
        $cleanSearchDescription = $this->scrubber->scrub((string) ($reference->search_description ?? ''), $excludedTerms);
        if ($cleanSearchDescription !== '') {
            $lines[] = 'search_description: ' . $cleanSearchDescription;
        }
        $ratio = VisualIngredientDescriptionBuilder::frameRatioLabel($categoryCode, $hasFreshAnalysis ? $analysis->ingredient_dna_json : null);
        if ($ratio !== '' && ! str_contains($cleanSearchDescription, $ratio)) {
            $lines[] = $this->scrubber->scrub($ratio, $excludedTerms);
        }
        $cleanSummary = $this->scrubber->scrub((string) ($dnaForIndex['style_summary'] ?? ''), $excludedTerms);
        if ($cleanSummary !== '') {
            $lines[] = 'style_summary: ' . $cleanSummary;
        }
        foreach ($this->formatDnaSections($dnaForIndex, $excludedTerms, $this->primarySectionsForCategory($categoryEnum)) as $sectionLine) {
            $lines[] = $sectionLine;
        }

        $cleanTags = array_values(array_unique(array_filter(array_map(
            fn ($tag): string => is_scalar($tag) ? $this->scrubber->scrub((string) $tag, $excludedTerms) : '',
            is_array($reference->tags_json) ? $reference->tags_json : [],
        ), static fn (string $t): bool => $t !== '')));
        if ($cleanTags !== []) {
            $lines[] = 'tags: ' . implode(', ', $cleanTags);
        }

        [$paletteHex, $paletteLab] = $this->extractPaletteMeta($reference->python_metrics_json);
        $indexedText = trim(implode("\n", $lines));
        $designTypeHashPart = $resolvedDesignType ?? 'null';

        return new StyleEmbeddingDocumentDto(
            entityType: VisualStyleEmbedding::TYPE_REFERENCE_DNA,
            entityId: (int) $reference->id,
            visualStyleId: $resolvedStyleId,
            visualReferenceId: (int) $reference->id,
            styleVersionNumber: null,
            designType: $resolvedDesignType,
            indexedText: $indexedText,
            contentHash: hash('sha256', "ref:{$reference->revision}:{$categoryCode}:{$designTypeHashPart}:{$indexedText}"),
            metadata: [
                'visual_reference_id'  => (int) $reference->id,
                'visual_style_id'      => $resolvedStyleId,
                'reference_revision'   => (int) $reference->revision,
                'design_type'          => $resolvedDesignType,
                'ingredient_category'  => $categoryCode,
                'title'                => $cleanTitle !== '' ? $cleanTitle : null,
                'duplicate_family_key' => $reference->duplicate_family_key ?: ('ref_' . $reference->id),
                'palette_hex'          => array_slice($paletteHex, 0, 8),
                'palette_lab'          => array_slice($paletteLab, 0, 8),
            ],
            excludedTermsCount: count($excludedTerms),
        );
    }

    /**
     * CHỨC NĂNG: Trả danh sách nhóm DNA chính của ngăn chất liệu cần luôn giữ khi có dữ liệu
     *            (kể cả khi `section_states` đánh dấu `not_applicable`).
     * INPUT : VisualIngredientCategory $category. OUTPUT: list<string>. SIDE EFFECT: không.
     *
     * @return list<string>
     */
    private function primarySectionsForCategory(VisualIngredientCategory $category): array
    {
        return match ($category) {
            VisualIngredientCategory::Typography        => ['typography'],
            VisualIngredientCategory::LayoutFrame       => ['composition'],
            VisualIngredientCategory::BackgroundTexture => ['environment', 'color_mood', 'camera'],
            VisualIngredientCategory::ColorPalette      => ['color_mood'],
            VisualIngredientCategory::DecorationMotif   => ['decoration'],
            VisualIngredientCategory::FullDesign        => [],
        };
    }

    /**
     * CHỨC NĂNG: Trích xuất 8 nhóm DNA thành các dòng gọn, có cấu trúc để Embedding hiểu rõ phong cách.
     * INPUT : array<string, mixed> $dna, list<string> $excludedTerms, list<string> $forcedSections.
     * OUTPUT: list<string>. SIDE EFFECT: không.
     *
     * @param  array<string, mixed>  $dna
     * @param  list<string>  $excludedTerms
     * @param  list<string>  $forcedSections
     * @return list<string>
     */
    private function formatDnaSections(array $dna, array $excludedTerms, array $forcedSections = []): array
    {
        $states = is_array($dna['section_states'] ?? null) ? $dna['section_states'] : [];
        $lines = [];

        foreach (VisualStyleDnaAdapter::allSections() as $section) {
            $isForced = in_array($section, $forcedSections, true);
            if (! $isForced && ($states[$section] ?? null) === VisualStyleDnaAdapter::STATE_NOT_APPLICABLE) {
                continue;
            }
            $group = is_array($dna[$section] ?? null) ? $dna[$section] : [];
            if ($group === []) {
                continue;
            }

            $parts = [];
            foreach ($group as $field => $value) {
                if ($section === 'decoration' && $field === 'excluded_motifs') {
                    continue;
                }
                $rendered = $this->renderFieldValue($value, $excludedTerms);
                if ($rendered !== '') {
                    $parts[] = "{$field}={$rendered}";
                }
            }

            if ($parts !== []) {
                $lines[] = "{$section}: " . implode('; ', $parts);
            }
        }

        return $lines;
    }

    /**
     * CHỨC NĂNG: Biến đổi giá trị scalar/array thành chuỗi sạch đã loại trừ `content_exclusions`.
     * INPUT : mixed $value, list<string> $excludedTerms. OUTPUT: string. SIDE EFFECT: không.
     *
     * @param  list<string>  $excludedTerms
     */
    private function renderFieldValue(mixed $value, array $excludedTerms): string
    {
        if ($value === null || $value === '' || $value === []) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_numeric($value)) {
            return (string) $value;
        }
        if (is_string($value)) {
            return $this->scrubber->scrub($value, $excludedTerms);
        }
        if (is_array($value)) {
            $flat = [];
            foreach ($value as $k => $v) {
                $sub = $this->renderFieldValue($v, $excludedTerms);
                if ($sub !== '') {
                    $flat[] = is_string($k) ? "{$k}:{$sub}" : $sub;
                }
            }

            return implode(', ', $flat);
        }

        return '';
    }

    /**
     * CHỨC NĂNG: Trích danh sách mã màu HEX và tọa độ CIE Lab từ `python_metrics_json` phục vụ RRF ở Task 2.2.
     * INPUT : mixed $metrics. OUTPUT: array{0: list<string>, 1: list<array<string, mixed>>}. SIDE EFFECT: không.
     *
     * @return array{0: list<string>, 1: list<array<string, mixed>>}
     */
    private function extractPaletteMeta(mixed $metrics): array
    {
        if (! is_array($metrics)) {
            return [[], []];
        }

        $palette = is_array($metrics['palette'] ?? null) ? $metrics['palette'] : [];
        $hexList = [];
        $labList = [];

        foreach ($palette as $swatch) {
            if (! is_array($swatch)) {
                continue;
            }
            if (! empty($swatch['hex'])) {
                $hexList[] = strtoupper((string) $swatch['hex']);
            }
            if (is_array($swatch['lab'] ?? null) && count($swatch['lab']) >= 3) {
                $labList[] = [
                    'hex'   => isset($swatch['hex']) ? strtoupper((string) $swatch['hex']) : null,
                    'lab'   => array_map('floatval', array_slice($swatch['lab'], 0, 3)),
                    'ratio' => (float) ($swatch['ratio'] ?? $swatch['percent'] ?? 0.0),
                ];
            }
        }

        return [$hexList, $labList];
    }
}
