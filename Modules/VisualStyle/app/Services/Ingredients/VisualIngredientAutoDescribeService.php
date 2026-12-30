<?php

namespace Modules\VisualStyle\Services\Ingredients;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Services\Dna\VisualStyleDnaV2SchemaService;
use Modules\VisualStyle\Services\Embedding\VisualContentScrubber;
use Modules\VisualStyle\Services\VisualStyleDnaAdapter;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tự sinh mô tả tìm kiếm tiếng Việt sạch và cập nhật thẻ
 * gợi ý cho chất liệu thiết kế sau khi giải mã 8 DNA V2 (`VisualIngredientAutoDescribeService`),
 * không tốn thêm lượt gọi LLM; tự cập nhật lại bản máy từng viết khi giải
 * mã lại và tuyệt đối giữ nguyên nội dung nhân viên đã sửa.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nạp `VisualContentScrubber` và `VisualIngredientAutoMetadataResolver`.
 * - buildDescription(): hàm thuần ghép 1–3 câu tiếng Việt (<= 600 ký tự,
 *   cắt ở ranh giới từ) từ `style_summary` và nhóm DNA chính của từng ngăn,
 *   dùng nhãn tiếng Việt trong `fieldCatalogV2()` và lọc qua `VisualContentScrubber`.
 * - fillMissing(): kiểm tra trên DB trong transaction có khóa dòng, điền
 *   cột trống hoặc thay bản máy từng viết qua resolver, đồng thời lưu
 *   `diagnostics_json['auto_metadata']` vào bản phân tích hiện tại.
 * - sectionsForCategory() / buildSectionClause() / renderCatalogFieldValue():
 *   ánh xạ ngăn → nhóm DNA và kết xuất nhãn tiếng Việt sạch.
 * - resolveExcludedTerms() / extractCleanTags() / scrubCleanText() /
 *   truncateAtWordBoundary(): helper lọc PII/thương hiệu và cắt độ dài.
 * =====================================================================
 */
class VisualIngredientAutoDescribeService
{
    public const MAX_DESCRIPTION_CHARS = 600;
    private const MAX_TAG_CHARS = 60;
    private const MAX_TAGS_COUNT = 10;

    /** @var array<string, string> Tiêu đề tiếng Việt ngắn gọn cho từng nhóm DNA chính. */
    private const SECTION_TITLES = [
        'typography'  => 'Kiểu chữ',
        'composition' => 'Bố cục',
        'environment' => 'Nền & không gian',
        'color_mood'  => 'Bảng màu & sắc thái',
        'decoration'  => 'Họa tiết & trang trí',
    ];

    /** @var list<string> Các kiểu dữ liệu trong catalog không đưa vào mô tả văn bản. */
    private const SKIPPED_FIELD_TYPES = ['boolean', 'hex', 'object', 'color_roles', 'typography_roles'];

    /** @var list<string> Các trường bị bỏ qua khi sinh mô tả tìm kiếm. */
    private const SKIPPED_FIELD_NAMES = [
        'excluded_motifs', 'palette_hex', 'color_roles', 'roles', 'aspect_variants', 'text_zone_ratio', 'disable_all',
    ];

    private readonly VisualContentScrubber $scrubber;
    private readonly VisualIngredientAutoMetadataResolver $metadataResolver;

    /**
     * CHỨC NĂNG: Khởi tạo dịch vụ tự sinh mô tả chất liệu với bộ lọc và resolver dùng chung.
     * INPUT : ?VisualContentScrubber $scrubber, ?VisualIngredientAutoMetadataResolver $metadataResolver. OUTPUT: void.
     */
    public function __construct(?VisualContentScrubber $scrubber = null, ?VisualIngredientAutoMetadataResolver $metadataResolver = null)
    {
        $this->scrubber = $scrubber ?? new VisualContentScrubber();
        $this->metadataResolver = $metadataResolver ?? new VisualIngredientAutoMetadataResolver();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Dựng mô tả tiếng Việt sạch 1–3 câu (<= 600 ký tự, cắt ở ranh
     *            giới từ) từ kết quả 8 DNA theo đúng ngăn chất liệu.
     * =====================================================================
     * INPUT : string $ingredientCategory, array<string, mixed> $rawDna, array<int|string, mixed> $excludedSources.
     * OUTPUT: string (rỗng nếu dữ liệu đầu vào trống sau khi lọc, không ném lỗi).
     * SIDE EFFECT: không (hàm thuần).
     * =====================================================================
     *
     * @param  array<string, mixed>  $rawDna
     * @param  array<int|string, mixed>  $excludedSources
     */
    public function buildDescription(string $ingredientCategory, array $rawDna, array $excludedSources = []): string
    {
        if ($rawDna === []) {
            return '';
        }

        $excludedTerms = $this->resolveExcludedTerms($rawDna, $excludedSources);
        $sentences = [];

        $rawSummary = is_string($rawDna['style_summary'] ?? null) ? $rawDna['style_summary'] : '';
        $cleanSummary = $this->scrubCleanText($rawSummary, $excludedTerms);
        if ($cleanSummary !== '') {
            $sentences[] = $this->ensureSentenceEnding($cleanSummary);
        }

        $targetSections = $this->sectionsForCategory($ingredientCategory);
        if ($targetSections !== []) {
            $catalog = VisualStyleDnaV2SchemaService::fieldCatalogV2();
            $clauses = [];
            foreach ($targetSections as $section) {
                $clause = $this->buildSectionClause($section, $rawDna, $catalog, $excludedTerms);
                if ($clause !== '') {
                    $clauses[] = $clause;
                }
            }
            if ($clauses !== []) {
                $sentences[] = $this->ensureSentenceEnding(implode('; ', $clauses));
            }
        }

        if ($sentences === []) {
            return '';
        }

        $finalClean = $this->scrubCleanText(implode(' ', $sentences), $excludedTerms);
        if ($finalClean === '') {
            return '';
        }

        return $this->truncateAtWordBoundary($this->ensureSentenceEnding($finalClean), self::MAX_DESCRIPTION_CHARS);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tự điền hoặc cập nhật `search_description` và `tags_json`
     *            cho `VisualReference` nếu cột đang trống hoặc đang giữ đúng
     *            bản máy viết trước đó; giữ nguyên nội dung nhân viên sửa và
     *            lưu dấu vết `auto_metadata` vào `diagnostics_json`.
     * =====================================================================
     * INPUT : VisualReference $reference, VisualReferenceAnalysis $analysis.
     * OUTPUT: VisualReference mới nhất từ DB.
     * SIDE EFFECT: ghi DB `visual_references` và `visual_reference_analyses.diagnostics_json`.
     * EXCEPTION/TRANSACTION: chạy trong `DB::transaction` kết hợp `lockForUpdate()`.
     * =====================================================================
     */
    public function fillMissing(VisualReference $reference, VisualReferenceAnalysis $analysis): VisualReference
    {
        if ($analysis->is_stale) {
            return $reference->fresh(['mediaAsset', 'latestAnalysis']) ?? $reference;
        }

        $rawDna = is_array($analysis->raw_dna_json) ? $analysis->raw_dna_json : [];
        $exclusionSources = [$rawDna['content_exclusions'] ?? null, $analysis->content_exclusions_json ?? null];
        $cleanTags = $this->extractCleanTags($rawDna, $this->resolveExcludedTerms($rawDna, $exclusionSources));
        $hasSearchDescColumn = Schema::hasColumn('visual_references', 'search_description');
        $rebuild = function (VisualReferenceAnalysis $previous, string $category): array {
            $prevDna = is_array($previous->raw_dna_json) ? $previous->raw_dna_json : [];
            $prevExclusions = [$prevDna['content_exclusions'] ?? null, $previous->content_exclusions_json ?? null];

            return [
                'description' => $this->buildDescription($category, $prevDna, $prevExclusions),
                'tags'        => $this->extractCleanTags($prevDna, $this->resolveExcludedTerms($prevDna, $prevExclusions)),
            ];
        };

        DB::transaction(function () use ($reference, $analysis, $rawDna, $exclusionSources, $cleanTags, $hasSearchDescColumn, $rebuild): void {
            $locked = VisualReference::query()->whereKey($reference->id)->lockForUpdate()->first();
            if ($locked === null) {
                return;
            }

            $category = (string) ($locked->ingredient_category ?: VisualIngredientCategory::FullDesign->value);
            $autoDesc = $hasSearchDescColumn ? $this->buildDescription($category, $rawDna, $exclusionSources) : '';
            $patch = $this->metadataResolver->resolvePatch($locked, $autoDesc, $cleanTags, $hasSearchDescColumn, $rebuild);
            if ($patch !== []) {
                $locked->update($patch);
            }

            $this->metadataResolver->rememberMachineVersion($analysis, $autoDesc, $cleanTags);
        });

        return $reference->fresh(['mediaAsset', 'latestAnalysis']) ?? $reference;
    }

    /**
     * CHỨC NĂNG: Ánh xạ ngăn chất liệu sang danh sách nhóm DNA chính cho Câu 2.
     * INPUT : string $ingredientCategory. OUTPUT: list<string>. SIDE EFFECT: không.
     *
     * @return list<string>
     */
    private function sectionsForCategory(string $ingredientCategory): array
    {
        return match ($ingredientCategory) {
            VisualIngredientCategory::Typography->value        => ['typography'],
            VisualIngredientCategory::LayoutFrame->value       => ['composition'],
            VisualIngredientCategory::BackgroundTexture->value => ['environment', 'color_mood'],
            VisualIngredientCategory::DecorationMotif->value   => ['decoration'],
            default                                            => [],
        };
    }

    /**
     * CHỨC NĂNG: Dựng mệnh đề tiếng Việt cho 1 nhóm DNA từ catalog V2.
     * INPUT : string $section, array $rawDna, array $catalog, list<string> $excludedTerms. OUTPUT: string.
     *
     * @param  array<string, mixed>  $rawDna
     * @param  array<string, mixed>  $catalog
     * @param  list<string>  $excludedTerms
     */
    private function buildSectionClause(string $section, array $rawDna, array $catalog, array $excludedTerms): string
    {
        $states = is_array($rawDna['section_states'] ?? null) ? $rawDna['section_states'] : [];
        if (($states[$section] ?? null) === VisualStyleDnaAdapter::STATE_NOT_APPLICABLE) {
            return '';
        }

        $group = is_array($rawDna[$section] ?? null) ? $rawDna[$section] : [];
        if ($group === []) {
            return '';
        }

        $catalogFields = is_array($catalog[$section]['fields'] ?? null) ? $catalog[$section]['fields'] : [];
        $orderedFields = array_values(array_unique(array_merge(array_keys($catalogFields), array_keys($group))));

        $parts = [];
        foreach ($orderedFields as $field) {
            if (! is_string($field) || ! array_key_exists($field, $group) || in_array($field, self::SKIPPED_FIELD_NAMES, true)) {
                continue;
            }

            $fieldMeta = is_array($catalogFields[$field] ?? null) ? $catalogFields[$field] : [];
            $fieldType = (string) ($fieldMeta['type'] ?? '');
            if ($fieldType !== '' && in_array($fieldType, self::SKIPPED_FIELD_TYPES, true)) {
                continue;
            }

            $renderedValue = $this->renderCatalogFieldValue($section, $field, $group[$field], $fieldMeta, $catalog, $excludedTerms);
            if ($renderedValue === '') {
                continue;
            }

            $fieldLabel = trim((string) ($fieldMeta['label'] ?? ''));
            $cleanLabel = $fieldLabel !== '' ? $this->scrubCleanText($fieldLabel, $excludedTerms) : '';
            $parts[] = $cleanLabel !== '' ? "{$cleanLabel} {$renderedValue}" : $renderedValue;
        }

        if ($parts === []) {
            return '';
        }

        $sectionTitle = self::SECTION_TITLES[$section] ?? trim((string) ($catalog[$section]['label'] ?? ''));

        return $sectionTitle !== '' ? ($sectionTitle . ': ' . implode(', ', $parts)) : implode(', ', $parts);
    }

    /**
     * CHỨC NĂNG: Đổi giá trị 1 trường DNA sang nhãn tiếng Việt sạch (bỏ qua boolean, HEX, đối tượng).
     * INPUT : string $section, string $field, mixed $value, array $fieldMeta, array $catalog, list<string> $excludedTerms.
     * OUTPUT: string. SIDE EFFECT: không.
     *
     * @param  array<string, mixed>  $fieldMeta
     * @param  array<string, mixed>  $catalog
     * @param  list<string>  $excludedTerms
     */
    private function renderCatalogFieldValue(string $section, string $field, mixed $value, array $fieldMeta, array $catalog, array $excludedTerms): string
    {
        if ($value === null || $value === '' || $value === [] || is_bool($value) || is_int($value) || is_float($value) || is_object($value)) {
            return '';
        }

        $valueLabels = is_array($fieldMeta['value_labels'] ?? null) ? $fieldMeta['value_labels'] : [];
        if ($valueLabels === [] && $section === 'composition' && $field === 'hierarchy') {
            $valueLabels = is_array($catalog['composition']['fields']['focal_role']['value_labels'] ?? null)
                ? $catalog['composition']['fields']['focal_role']['value_labels']
                : [];
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '' || $this->isHexColor($trimmed)) {
                return '';
            }
            $mapped = isset($valueLabels[$trimmed]) && is_string($valueLabels[$trimmed]) ? $valueLabels[$trimmed] : $trimmed;

            return $this->scrubCleanText($mapped, $excludedTerms);
        }

        if (is_array($value) && array_is_list($value)) {
            $items = [];
            foreach ($value as $item) {
                if (! is_string($item)) {
                    continue;
                }
                $trimmed = trim($item);
                if ($trimmed === '' || $this->isHexColor($trimmed)) {
                    continue;
                }
                $mapped = isset($valueLabels[$trimmed]) && is_string($valueLabels[$trimmed]) ? $valueLabels[$trimmed] : $trimmed;
                $cleanItem = $this->scrubCleanText($mapped, $excludedTerms);
                if ($cleanItem !== '' && ! in_array($cleanItem, $items, true)) {
                    $items[] = $cleanItem;
                }
            }

            return implode(', ', $items);
        }

        return '';
    }

    /**
     * CHỨC NĂNG: Gom cụm từ loại trừ từ `$rawDna['content_exclusions']` và mọi định dạng `$excludedSources`.
     * INPUT : array<string, mixed> $rawDna, array<int|string, mixed> $excludedSources. OUTPUT: list<string>.
     *
     * @param  array<string, mixed>  $rawDna
     * @param  array<int|string, mixed>  $excludedSources
     * @return list<string>
     */
    private function resolveExcludedTerms(array $rawDna, array $excludedSources): array
    {
        $sources = [$rawDna['content_exclusions'] ?? null];
        $hasDirectKey = false;
        foreach (VisualContentScrubber::EXCLUSION_KEYS as $key) {
            if (array_key_exists($key, $excludedSources)) {
                $hasDirectKey = true;
                break;
            }
        }

        if ($hasDirectKey) {
            $sources[] = $excludedSources;
        } else {
            $directStrings = [];
            foreach ($excludedSources as $entry) {
                if (is_array($entry)) {
                    $sources[] = $entry;
                } elseif (is_string($entry) && trim($entry) !== '') {
                    $directStrings[] = $entry;
                }
            }
            if ($directStrings !== []) {
                $sources[] = ['brand_names' => $directStrings];
            }
        }

        return $this->scrubber->collectTerms(...$sources);
    }

    /**
     * CHỨC NĂNG: Lọc sạch `tag_suggestions` qua `VisualContentScrubber`, bỏ mã HEX và khử trùng.
     * INPUT : array<string, mixed> $rawDna, list<string> $excludedTerms. OUTPUT: list<string>.
     *
     * @param  array<string, mixed>  $rawDna
     * @param  list<string>  $excludedTerms
     * @return list<string>
     */
    private function extractCleanTags(array $rawDna, array $excludedTerms): array
    {
        $rawTags = is_array($rawDna['tag_suggestions'] ?? null) ? $rawDna['tag_suggestions'] : [];
        $cleanTags = [];
        $seenLower = [];

        foreach ($rawTags as $tag) {
            if (! is_string($tag) || $this->isHexColor(trim($tag))) {
                continue;
            }
            $clean = $this->scrubCleanText($tag, $excludedTerms);
            if ($clean === '') {
                continue;
            }
            $clean = mb_substr($clean, 0, self::MAX_TAG_CHARS, 'UTF-8');
            $lower = mb_strtolower($clean, 'UTF-8');
            if (isset($seenLower[$lower])) {
                continue;
            }
            $seenLower[$lower] = true;
            $cleanTags[] = $clean;
            if (count($cleanTags) >= self::MAX_TAGS_COUNT) {
                break;
            }
        }

        return $cleanTags;
    }

    /**
     * CHỨC NĂNG: Xóa token mã màu HEX, chạy `VisualContentScrubber` và dọn dấu câu thừa.
     * INPUT : string $text, list<string> $excludedTerms. OUTPUT: string.
     *
     * @param  list<string>  $excludedTerms
     */
    private function scrubCleanText(string $text, array $excludedTerms): string
    {
        if (trim($text) === '') {
            return '';
        }

        $withoutHex = preg_replace('/(?<![\p{L}\p{N}])#(?:[0-9A-Fa-f]{8}|[0-9A-Fa-f]{6}|[0-9A-Fa-f]{3,4})\b/u', ' ', $text) ?? $text;
        $scrubbed = $this->scrubber->scrub($withoutHex, $excludedTerms);
        if ($scrubbed === '' || preg_match('/[\p{L}\p{N}]/u', $scrubbed) !== 1) {
            return '';
        }

        $tidy = preg_replace('/\s+([.,;!?…])/u', '$1', $scrubbed) ?? $scrubbed;
        $tidy = preg_replace('/([.,;]){2,}/u', '$1', $tidy) ?? $tidy;
        $tidy = preg_replace('/\s+/u', ' ', $tidy) ?? $tidy;

        return trim($tidy, " \t\n\r\0\x0B,;:|-/");
    }

    /** CHỨC NĂNG: Kiểm tra chuỗi có phải mã màu HEX (#RGB, #RGBA, #RRGGBB, #RRGGBBAA). */
    private function isHexColor(string $value): bool
    {
        return preg_match('/^#(?:[0-9A-Fa-f]{3,4}|[0-9A-Fa-f]{6}|[0-9A-Fa-f]{8})$/', $value) === 1;
    }

    /** CHỨC NĂNG: Đảm bảo câu tiếng Việt kết thúc bằng dấu kết câu chuẩn. */
    private function ensureSentenceEnding(string $sentence): string
    {
        $trimmed = trim($sentence, " \t\n\r\0\x0B,;:-");
        if ($trimmed === '') {
            return '';
        }

        return preg_match('/[.!?…]$/u', $trimmed) === 1 ? $trimmed : ($trimmed . '.');
    }

    /** CHỨC NĂNG: Cắt chuỗi Unicode không vượt quá `$maxChars` tại đúng ranh giới từ. */
    private function truncateAtWordBoundary(string $text, int $maxChars = self::MAX_DESCRIPTION_CHARS): string
    {
        if (mb_strlen($text, 'UTF-8') <= $maxChars) {
            return $text;
        }

        $nextChar = mb_substr($text, $maxChars, 1, 'UTF-8');
        $head = mb_substr($text, 0, $maxChars, 'UTF-8');
        if (preg_match('/^\s$/u', $nextChar) === 1) {
            return rtrim($head, " \t\n\r\0\x0B,;:-");
        }

        if (preg_match('/\s/u', $head) === 1) {
            $cleaned = rtrim(preg_replace('/\s+\S*$/u', '', $head) ?? $head, " \t\n\r\0\x0B,;:-");
            if ($cleaned !== '') {
                return $cleaned;
            }
        }

        return rtrim($head, " \t\n\r\0\x0B,;:-");
    }
}
