<?php

namespace Modules\VisualStyle\Services\Embedding;

use Modules\VisualStyle\DTOs\StyleEmbeddingDocumentDto;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualReferenceRole;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleEmbedding;
use Modules\VisualStyle\Models\VisualStyleReference;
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
 * - buildForReference(): dựng `StyleEmbeddingDocumentDto` cho 1 `VisualReference`.
 * - collectExcludedTerms() / scrubText() / formatDnaSections() / extractPaletteMeta(): helper nội bộ.
 * =====================================================================
 */
class VisualStyleEmbeddingTextBuilder
{
    /** @var list<string> Các khóa con thuộc `content_exclusions` cần loại sạch khỏi chỉ mục. */
    private const EXCLUSION_KEYS = [
        'brand_names',
        'product_names',
        'contact_info',
        'characters_or_mascots',
        'sample_text',
    ];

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
        $excludedTerms = $this->collectExcludedTerms($canonical['content_exclusions'] ?? []);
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
                $excludedTerms = array_merge(
                    $excludedTerms,
                    $this->collectExcludedTerms($analysis->content_exclusions_json ?? []),
                );
            }

            [$refHex, $refLab] = $this->extractPaletteMeta($ref->python_metrics_json);
            $paletteHex = array_merge($paletteHex, $refHex);
            $paletteLab = array_merge($paletteLab, $refLab);
        }

        $excludedTerms = $this->dedupeTerms($excludedTerms);
        $dnaPaletteHex = is_array($filtered['color_mood']['palette_hex'] ?? null)
            ? array_values(array_filter(array_map('strval', $filtered['color_mood']['palette_hex'])))
            : [];
        $paletteHex = array_values(array_unique(array_merge($dnaPaletteHex, $paletteHex)));

        $lines = [];
        $preset = VisualStyleDnaAdapter::resolvePreset($designType);
        $lines[] = 'design_type: ' . $designType . ' (' . (string) ($preset['label'] ?? $designType) . ')';

        $cleanName = $this->scrubText((string) $style->name, $excludedTerms);
        if ($cleanName !== '') {
            $lines[] = 'style_name: ' . $cleanName;
        }

        $cleanDesc = $this->scrubText((string) ($style->description ?? ''), $excludedTerms);
        if ($cleanDesc !== '') {
            $lines[] = 'description: ' . $cleanDesc;
        }

        $cleanSummary = $this->scrubText((string) ($filtered['style_summary'] ?? ''), $excludedTerms);
        if ($cleanSummary !== '') {
            $lines[] = 'style_summary: ' . $cleanSummary;
        }

        $cleanConstraints = $this->scrubText((string) ($filtered['style_constraints'] ?? ''), $excludedTerms);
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
            fn (string $t): string => $this->scrubText($t, $excludedTerms),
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

        $resolvedStyleId = $primaryStyleId;
        $resolvedDesignType = $designType;
        if ($resolvedStyleId === null || $resolvedDesignType === null) {
            $firstLink = $reference->styleLinks
                ->first(static fn (VisualStyleReference $l): bool => ! $l->is_negative_example && $l->style !== null);
            if ($firstLink !== null && $firstLink->style !== null) {
                $resolvedStyleId ??= (int) $firstLink->visual_style_id;
                $resolvedDesignType ??= (string) ($firstLink->style->design_type ?: VisualDesignType::ProductPhoto->value);
            }
        }
        $resolvedDesignType = $resolvedDesignType ?: VisualDesignType::ProductPhoto->value;

        $rawDna = ($analysis instanceof VisualReferenceAnalysis && ! $analysis->is_stale && is_array($analysis->raw_dna_json))
            ? $analysis->raw_dna_json
            : [];
        $canonical = VisualStyleDnaAdapter::toCanonicalV2($rawDna, '2.0', $resolvedDesignType);
        $filtered = VisualStyleDnaAdapter::forDesignType($canonical, $resolvedDesignType);

        $excludedTerms = $this->dedupeTerms(array_merge(
            $this->collectExcludedTerms($canonical['content_exclusions'] ?? []),
            $this->collectExcludedTerms($analysis?->content_exclusions_json ?? []),
        ));

        $lines = [];
        $preset = VisualStyleDnaAdapter::resolvePreset($resolvedDesignType);
        $lines[] = 'design_type: ' . $resolvedDesignType . ' (' . (string) ($preset['label'] ?? $resolvedDesignType) . ')';

        $cleanSummary = $this->scrubText((string) ($filtered['style_summary'] ?? ''), $excludedTerms);
        if ($cleanSummary !== '') {
            $lines[] = 'style_summary: ' . $cleanSummary;
        }

        foreach ($this->formatDnaSections($filtered, $excludedTerms) as $sectionLine) {
            $lines[] = $sectionLine;
        }

        [$paletteHex, $paletteLab] = $this->extractPaletteMeta($reference->python_metrics_json);
        $indexedText = trim(implode("\n", $lines));

        return new StyleEmbeddingDocumentDto(
            entityType: VisualStyleEmbedding::TYPE_REFERENCE_DNA,
            entityId: (int) $reference->id,
            visualStyleId: $resolvedStyleId,
            visualReferenceId: (int) $reference->id,
            styleVersionNumber: null,
            designType: $resolvedDesignType,
            indexedText: $indexedText,
            contentHash: hash('sha256', "ref:{$reference->revision}:{$resolvedDesignType}:{$indexedText}"),
            metadata: [
                'visual_reference_id'  => (int) $reference->id,
                'visual_style_id'      => $resolvedStyleId,
                'reference_revision'   => (int) $reference->revision,
                'design_type'          => $resolvedDesignType,
                'duplicate_family_key' => $reference->duplicate_family_key ?: ('ref_' . $reference->id),
                'palette_hex'          => array_slice($paletteHex, 0, 8),
                'palette_lab'          => array_slice($paletteLab, 0, 8),
            ],
            excludedTermsCount: count($excludedTerms),
        );
    }

    /**
     * CHỨC NĂNG: Gom danh sách cụm từ thuộc `content_exclusions` (thương hiệu, SĐT, chủ thể, chữ mẫu).
     * INPUT : mixed $rawExclusions. OUTPUT: list<string>. SIDE EFFECT: không.
     *
     * @return list<string>
     */
    private function collectExcludedTerms(mixed $rawExclusions): array
    {
        if (! is_array($rawExclusions)) {
            return [];
        }

        $terms = [];
        foreach (self::EXCLUSION_KEYS as $key) {
            $bucket = $rawExclusions[$key] ?? null;
            if (is_array($bucket)) {
                foreach ($bucket as $item) {
                    $clean = trim((string) $item);
                    if (mb_strlen($clean, 'UTF-8') >= 2) {
                        $terms[] = $clean;
                    }
                }
            } elseif (is_string($bucket) && mb_strlen(trim($bucket), 'UTF-8') >= 2) {
                $terms[] = trim($bucket);
            }
        }

        return $terms;
    }

    /**
     * CHỨC NĂNG: Khử trùng và sắp xếp danh sách cụm từ loại trừ từ dài tới ngắn để tránh sót tiền tố.
     * INPUT : list<string> $terms. OUTPUT: list<string>. SIDE EFFECT: không.
     *
     * @param  list<string>  $terms
     * @return list<string>
     */
    private function dedupeTerms(array $terms): array
    {
        $map = [];
        foreach ($terms as $t) {
            $clean = trim($t);
            if (mb_strlen($clean, 'UTF-8') < 2) {
                continue;
            }
            $map[mb_strtolower($clean, 'UTF-8')] = $clean;
        }

        $unique = array_values($map);
        usort($unique, static fn (string $a, string $b): int => mb_strlen($b, 'UTF-8') <=> mb_strlen($a, 'UTF-8'));

        return $unique;
    }

    /**
     * CHỨC NĂNG: Gột sạch toàn bộ cụm từ nằm trong `content_exclusions` + SĐT/Email/URL khỏi văn bản chỉ mục.
     * INPUT : string $text, list<string> $excludedTerms. OUTPUT: string. SIDE EFFECT: không.
     *
     * @param  list<string>  $excludedTerms
     */
    private function scrubText(string $text, array $excludedTerms): string
    {
        $clean = trim($text);
        if ($clean === '') {
            return '';
        }

        // Xóa SĐT Việt Nam/quốc tế, email và URL trước
        $clean = preg_replace('/https?:\/\/\S+|www\.\S+/iu', ' ', $clean) ?? $clean;
        $clean = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu', ' ', $clean) ?? $clean;
        $clean = preg_replace('/(?:\+?84|0)(?:[\s.\-]?\d){8,10}\b/u', ' ', $clean) ?? $clean;

        foreach ($excludedTerms as $term) {
            $escaped = preg_quote($term, '/');
            $clean = preg_replace('/(?<!\p{L}\p{N})' . $escaped . '(?!\p{L}\p{N})/iu', ' ', $clean) ?? $clean;
        }

        $clean = preg_replace('/\s+/u', ' ', $clean) ?? $clean;

        return trim($clean, " \t\n\r\0\x0B,;|/-");
    }

    /**
     * CHỨC NĂNG: Trích xuất 8 nhóm DNA thành các dòng gọn, có cấu trúc để Embedding hiểu rõ phong cách.
     * INPUT : array<string, mixed> $dna, list<string> $excludedTerms. OUTPUT: list<string>. SIDE EFFECT: không.
     *
     * @param  array<string, mixed>  $dna
     * @param  list<string>  $excludedTerms
     * @return list<string>
     */
    private function formatDnaSections(array $dna, array $excludedTerms): array
    {
        $states = is_array($dna['section_states'] ?? null) ? $dna['section_states'] : [];
        $lines = [];

        foreach (VisualStyleDnaAdapter::allSections() as $section) {
            if (($states[$section] ?? null) === VisualStyleDnaAdapter::STATE_NOT_APPLICABLE) {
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
            return $this->scrubText($value, $excludedTerms);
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
