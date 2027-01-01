<?php

namespace Modules\VisualStyle\Services\Ingredients;

use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Services\Dna\VisualIngredientDnaBridge;
use Modules\VisualStyle\Services\Dna\VisualStyleDnaV2SchemaService;
use Modules\VisualStyle\Services\Embedding\VisualContentScrubber;
use Modules\VisualStyle\Services\VisualStyleDnaAdapter;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ dựng mô tả tìm kiếm tiếng Việt sạch và lọc thẻ gợi ý
 * từ 8 DNA V2 (`VisualIngredientDescriptionBuilder`), thuần PHP không DB;
 * ưu tiên đặc điểm nổi bật nhóm `typography` và cắt gọn theo từng ý nguyên vẹn.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nhận bộ làm sạch văn bản.
 * - frameRatioLabel(): lấy dáng khung mẫu dành riêng cho tìm kiếm.
 * - build(): dựng mô tả của một chất liệu.
 * - cleanTags(): lọc sạch thẻ gợi ý.
 * - sectionsForCategory(), buildSectionClause(), renderCatalogFieldValue(): dựng từng ý từ nhóm DNA.
 * - ensureSentenceEnding(), truncateAtWordBoundary(): kết câu và giới hạn độ dài.
 * Phần làm sạch chữ nằm ở `VisualIngredientTextCleaner`.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Ngăn, DNA và các cụm cần loại trừ.
 * - OUTPUT: Mô tả và thẻ tìm kiếm tiếng Việt.
 * =====================================================================
 */
class VisualIngredientDescriptionBuilder
{
    public const MAX_DESCRIPTION_CHARS = 600;

    /** @var array<string, string> Tiêu đề tiếng Việt ngắn gọn cho từng nhóm DNA chính. */
    private const SECTION_TITLES = [
        'typography'  => 'Kiểu chữ',
        'composition' => 'Bố cục',
        'environment' => 'Nền & không gian',
        'camera'      => 'Bề mặt',
        'color_mood'  => 'Bảng màu & sắc thái',
        'decoration'  => 'Họa tiết & trang trí',
    ];

    /** @var array<string, list<string>> Thứ tự ưu tiên trường nổi bật theo nhóm DNA. */
    private const FIELD_PRIORITY = [
        'typography' => [
            'pictorial_elements', 'letter_effects', 'attached_ornaments', 'line_arrangement', 'lettering_mood',
            'decorative_strokes', 'font_group', 'size_hierarchy',
        ],
    ];

    /** @var list<string> Kiểu trường trong catalog không đưa vào mô tả văn bản. */
    private const SKIPPED_FIELD_TYPES = ['boolean', 'hex', 'object', 'color_roles', 'typography_roles'];

    /** @var list<string> Các trường bị bỏ qua khi sinh mô tả tìm kiếm. */
    private const SKIPPED_FIELD_NAMES = [
        'excluded_motifs', 'palette_hex', 'color_roles', 'roles', 'aspect_variants', 'text_zone_ratio', 'disable_all',
    ];

    private readonly VisualIngredientTextCleaner $cleaner;

    /** CHỨC NĂNG: Khởi tạo bộ dựng mô tả với `VisualContentScrubber` dùng chung. */
    public function __construct(?VisualContentScrubber $scrubber = null)
    {
        $this->cleaner = new VisualIngredientTextCleaner($scrubber ?? new VisualContentScrubber());
    }

    /** CHỨC NĂNG: Tra nhãn khung. INPUT: Ngăn và DNA riêng. OUTPUT: Nhãn hợp lệ hoặc chuỗi rỗng khi sai ngăn. */
    public static function frameRatioLabel(string $category, mixed $ingredientDna): string
    {
        if ($category !== VisualIngredientCategory::LayoutFrame->value || ($ingredientDna['category'] ?? null) !== $category) {
            return '';
        }

        $ratio = $ingredientDna['fields']['frame_ratio'] ?? null;
        $labels = config('visualstyle.ingredient_dna.layout_frame.fields.frame_ratio.value_labels', []);

        return is_string($ratio) ? ($labels[$ratio] ?? '') : '';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Dựng mô tả tiếng Việt sạch <= 600 ký tự từ 8 DNA theo ngăn;
     *            bỏ nguyên ý vượt hạn mức, chỉ cắt ranh giới từ nếu riêng
     *            `style_summary` đã dài hơn 600 ký tự.
     * =====================================================================
     * INPUT : string $ingredientCategory, array<string, mixed> $rawDna, array<int|string, mixed> $excludedSources.
     * OUTPUT: string (rỗng nếu dữ liệu trống sau khi lọc). SIDE EFFECT: không.
     * =====================================================================
     *
     * @param  array<string, mixed>  $rawDna
     * @param  array<int|string, mixed>  $excludedSources
     */
    public function build(string $ingredientCategory, array $rawDna, array $excludedSources = []): string
    {
        if ($rawDna === []) {
            return '';
        }

        $excludedTerms = $this->cleaner->excludedTerms($rawDna, $excludedSources);
        $rawSummary = is_string($rawDna['style_summary'] ?? null) ? $rawDna['style_summary'] : '';
        $cleanSummary = $this->cleaner->clean($rawSummary, $excludedTerms);
        $summarySentence = $cleanSummary !== '' ? $this->ensureSentenceEnding($cleanSummary) : '';

        if ($summarySentence !== '' && mb_strlen($summarySentence, 'UTF-8') > self::MAX_DESCRIPTION_CHARS) {
            return $this->truncateAtWordBoundary($summarySentence, self::MAX_DESCRIPTION_CHARS);
        }

        $sentences = $summarySentence !== '' ? [$summarySentence] : [];
        $targetSections = $this->sectionsForCategory($ingredientCategory);
        if ($targetSections !== []) {
            $catalog = VisualStyleDnaV2SchemaService::fieldCatalogV2();
            $clauses = [];
            $limitReached = false;
            foreach ($targetSections as $section) {
                // Với DNA chung cũ, chỉ mô tả phần khung hoặc kỹ thuật vẽ thuộc ngăn.
                $rule = VisualIngredientDnaBridge::CONTRIBUTION_RULES[$ingredientCategory][$section] ?? null;
                if (($rule['mode'] ?? null) === 'only' && is_array($rawDna[$section] ?? null)) {
                    $rawDna[$section] = array_intersect_key($rawDna[$section], array_flip($rule['fields']));
                }
                $joined = $clauses !== [] ? (implode('; ', $clauses) . '; ') : '';
                $prefix = $summarySentence !== '' ? ($summarySentence . ' ' . $joined) : $joined;
                $clause = $this->buildSectionClause($section, $rawDna, $catalog, $excludedTerms, $prefix, $limitReached);
                if ($clause !== '') {
                    $clauses[] = $clause;
                }
                if ($limitReached) {
                    break;
                }
            }
            if ($clauses !== []) {
                $sentences[] = $this->ensureSentenceEnding(implode('; ', $clauses));
            }
        }

        if ($sentences === []) {
            return '';
        }

        $finalClean = $this->cleaner->clean(implode(' ', $sentences), $excludedTerms);

        return $finalClean !== '' ? $this->ensureSentenceEnding($finalClean) : '';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lọc sạch `tag_suggestions` trong DNA, bỏ HEX, cụm loại trừ và khử trùng.
     * =====================================================================
     * INPUT : array<string, mixed> $rawDna, array<int|string, mixed> $excludedSources.
     * OUTPUT: list<string> (tối đa 10 thẻ, mỗi thẻ <= 60 ký tự). SIDE EFFECT: không.
     * =====================================================================
     *
     * @param  array<string, mixed>  $rawDna
     * @param  array<int|string, mixed>  $excludedSources
     * @return list<string>
     */
    public function cleanTags(array $rawDna, array $excludedSources = []): array
    {
        return $rawDna === [] ? [] : $this->cleaner->tags($rawDna, $this->cleaner->excludedTerms($rawDna, $excludedSources));
    }

    /** CHỨC NĂNG: Chọn nhóm mô tả. INPUT: Mã ngăn. OUTPUT: Danh sách nhóm theo thứ tự ưu tiên. */
    private function sectionsForCategory(string $ingredientCategory): array
    {
        return match ($ingredientCategory) {
            VisualIngredientCategory::Typography->value        => ['typography'],
            VisualIngredientCategory::LayoutFrame->value       => ['composition', 'environment'],
            VisualIngredientCategory::BackgroundTexture->value => ['camera', 'environment', 'color_mood'],
            VisualIngredientCategory::ColorPalette->value      => ['color_mood'],
            VisualIngredientCategory::DecorationMotif->value   => ['decoration', 'illustration'],
            default                                            => [],
        };
    }

    /**
     * CHỨC NĂNG: Dựng từng ý trong hạn mức 600 ký tự, nhóm camera chỉ lấy hai trường bề mặt.
     * INPUT : Nhóm DNA, danh mục, từ loại trừ và phần đã viết. OUTPUT: Mệnh đề và cờ chạm giới hạn.
     */
    private function buildSectionClause(string $section, array $rawDna, array $catalog, array $excludedTerms, string $existingPrefix = '', bool &$limitReached = false): string
    {
        $states = is_array($rawDna['section_states'] ?? null) ? $rawDna['section_states'] : [];
        $group = is_array($rawDna[$section] ?? null) ? $rawDna[$section] : [];
        if ($section === 'camera') {
            $group = array_intersect_key($group, array_flip(['surface_texture', 'texture_intensity']));
        }
        if (($states[$section] ?? null) === VisualStyleDnaAdapter::STATE_NOT_APPLICABLE || $group === []) {
            return '';
        }

        $catalogFields = is_array($catalog[$section]['fields'] ?? null) ? $catalog[$section]['fields'] : [];
        $orderedFields = array_values(array_unique(array_merge(self::FIELD_PRIORITY[$section] ?? [], array_keys($catalogFields), array_keys($group))));
        $sectionTitle = self::SECTION_TITLES[$section] ?? trim((string) ($catalog[$section]['label'] ?? ''));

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
            $cleanLabel = $fieldLabel !== '' ? $this->cleaner->clean($fieldLabel, $excludedTerms) : '';
            $candidateParts = [...$parts, $cleanLabel !== '' ? "{$cleanLabel} {$renderedValue}" : $renderedValue];
            $candidateClause = $sectionTitle !== '' ? ($sectionTitle . ': ' . implode(', ', $candidateParts)) : implode(', ', $candidateParts);

            if (mb_strlen($this->ensureSentenceEnding($existingPrefix . $candidateClause), 'UTF-8') > self::MAX_DESCRIPTION_CHARS) {
                $limitReached = true;
                break;
            }
            $parts = $candidateParts;
        }

        return $parts === [] ? '' : ($sectionTitle !== '' ? ($sectionTitle . ': ' . implode(', ', $parts)) : implode(', ', $parts));
    }

    /** CHỨC NĂNG: Đổi giá trị 1 trường DNA sang nhãn tiếng Việt sạch (bỏ boolean, HEX, đối tượng). */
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

        $renderScalar = function (string $raw) use ($valueLabels, $excludedTerms): string {
            $trimmed = trim($raw);
            if ($trimmed === '' || $this->cleaner->isHexColor($trimmed)) {
                return '';
            }
            $mapped = isset($valueLabels[$trimmed]) && is_string($valueLabels[$trimmed]) ? $valueLabels[$trimmed] : $trimmed;

            return $this->cleaner->clean($mapped, $excludedTerms);
        };

        if (is_string($value)) {
            return $renderScalar($value);
        }
        if (is_array($value) && array_is_list($value)) {
            $items = [];
            foreach ($value as $item) {
                $cleanItem = is_string($item) ? $renderScalar($item) : '';
                if ($cleanItem !== '' && ! in_array($cleanItem, $items, true)) {
                    $items[] = $cleanItem;
                }
            }

            return implode(', ', $items);
        }

        return '';
    }

    /** CHỨC NĂNG: Đảm bảo câu tiếng Việt kết thúc bằng dấu kết câu chuẩn. */
    private function ensureSentenceEnding(string $sentence): string
    {
        $trimmed = trim($sentence, " \t\n\r\0\x0B,;:-");

        return $trimmed === '' ? '' : (preg_match('/[.!?…]$/u', $trimmed) === 1 ? $trimmed : ($trimmed . '.'));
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
