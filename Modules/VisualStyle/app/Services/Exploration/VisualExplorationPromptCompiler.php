<?php

namespace Modules\VisualStyle\Services\Exploration;

use Modules\VisualStyle\Services\Embedding\VisualContentScrubber;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ biên dịch `prompt_payload` của bản phối DNA sang
 * cặp `prompt` và `negative_prompt` thuần văn bản an toàn cho model tạo ảnh
 * (`VisualExplorationPromptCompiler`, thuần tính toán, không DB).
 * =====================================================================
 *
 * - Chỉ các khóa chữ in trong `customer_brief` mới vào `EXACT TEXT TO RENDER`
 *   (trong ngoặc kép); bỏ hẳn `last_edit_note`; các khóa scalar khác vào
 *   `DESIGN DETAILS (for guidance, do not print)`.
 * - Dùng `do_not_copy_from_samples` qua `VisualContentScrubber` để gột sạch
 *   giá trị DNA, `print_profile` và `subject_rules`; không đưa tên khách cũ,
 *   tên/ID Style, `allowed_reference_ids` hay `warnings` vào output.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nhận `VisualContentScrubber`.
 * - compile(): biên dịch `prompt` (≤ 6000 ký tự) và `negative_prompt`.
 * - extractExclusionTerms() / buildCustomerBriefBlocks() / buildVisualStyleLines() /
 *   buildPrintBlock() / buildNegativePrompt() / assemblePromptWithinLimit() /
 *   fitVisualStyleBlock() / flattenAssociativePairs() / collectScrubbedListItems() /
 *   sanitizeDnaText() / truncateText().
 * =====================================================================
 */
class VisualExplorationPromptCompiler
{
    private const MAX_SECTION_LENGTH = 900;

    private const MAX_PROMPT_LENGTH = 6000;

    /** @var list<string> Danh sách khóa trong `customer_brief` được phép in thành chữ lên ấn phẩm. */
    private const PRINTABLE_BRIEF_KEYS = [
        'brand_name', 'product_name', 'title', 'slogan', 'tagline',
        'phone', 'hotline', 'address', 'website', 'email', 'facebook', 'zalo', 'extra_texts',
    ];

    /** @var list<string> Các cụm phủ định mặc định luôn đi kèm trong `negative_prompt`. */
    private const DEFAULT_NEGATIVE_TERMS = [
        'watermark', 'misspelled text', 'extra unrelated text', 'logos of other brands',
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo bộ biên dịch prompt với bộ lọc gột sạch nội dung mẫu.
     * =====================================================================
     * INPUT : VisualContentScrubber $scrubber.
     * OUTPUT: Instance `VisualExplorationPromptCompiler`. SIDE EFFECT: không.
     * =====================================================================
     */
    public function __construct(
        private readonly VisualContentScrubber $scrubber,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Biên dịch `promptPayload` + `briefText` + `aspectRatio` sang
     *            `prompt` (≤ 6000 ký tự) và `negative_prompt` sạch tên khách cũ.
     * =====================================================================
     * INPUT : array<string, mixed> $promptPayload, string $briefText, string $aspectRatio.
     * OUTPUT: array{prompt: string, negative_prompt: ?string}. SIDE EFFECT: không.
     * =====================================================================
     *
     * @param  array<string, mixed>  $promptPayload
     * @return array{prompt: string, negative_prompt: ?string}
     */
    public function compile(array $promptPayload, string $briefText, string $aspectRatio): array
    {
        $terms = $this->extractExclusionTerms($promptPayload['do_not_copy_from_samples'] ?? []);
        $designType = is_scalar($promptPayload['design_type'] ?? null)
            ? (trim((string) $promptPayload['design_type']) ?: 'product_photo')
            : 'product_photo';
        $ratio = trim($aspectRatio) !== '' ? trim($aspectRatio) : '1:1';
        $humanType = str_replace('_', ' ', $designType);

        $formatBlock = $designType !== 'product_photo'
            ? sprintf('DESIGN TYPE: %s — flat 2D print artwork only, print-ready graphic layout, NOT a mockup and NOT a photograph. Aspect ratio: %s.', $humanType, $ratio)
            : sprintf('DESIGN TYPE: %s. Aspect ratio: %s.', $humanType, $ratio);
        $customerRequestBlock = "CUSTOMER REQUEST (highest priority):\n" . trim($briefText);
        [$exactTextBlock, $designDetailsBlock] = $this->buildCustomerBriefBlocks($promptPayload['customer_brief'] ?? []);
        $dnaLines = $this->buildVisualStyleLines($promptPayload['dna'] ?? [], $terms);
        $printBlock = $this->buildPrintBlock($promptPayload['print_profile'] ?? [], $terms);

        $subjectRules = is_array($promptPayload['subject_rules'] ?? null) ? $promptPayload['subject_rules'] : [];
        $mustKeepItems = $this->collectScrubbedListItems($subjectRules['preserve'] ?? [], $terms);
        $mustKeepBlock = $mustKeepItems !== [] ? "MUST KEEP:\n" . implode('; ', $mustKeepItems) : null;

        return [
            'prompt' => $this->assemblePromptWithinLimit(
                requiredBlocks: [$formatBlock, $customerRequestBlock, $exactTextBlock, $designDetailsBlock],
                dnaLines: $dnaLines,
                printBlock: $printBlock,
                mustKeepBlock: $mustKeepBlock,
            ),
            'negative_prompt' => $this->buildNegativePrompt($subjectRules['forbidden'] ?? [], $terms),
        ];
    }

    /** CHỨC NĂNG: Gom từ loại trừ từ `do_not_copy_from_samples` (list phẳng và 5 khóa). */
    private function extractExclusionTerms(mixed $doNotCopy): array
    {
        if (! is_array($doNotCopy) || $doNotCopy === []) {
            return [];
        }

        $terms = $this->scrubber->collectTerms($doNotCopy);
        array_walk_recursive($doNotCopy, static function (mixed $value) use (&$terms): void {
            if (! is_scalar($value) || is_bool($value)) {
                return;
            }
            $clean = trim((string) $value);
            if ($clean !== '') {
                $terms[] = $clean;
                if (str_contains($clean, '_')) {
                    $terms[] = trim(str_replace('_', ' ', $clean));
                }
            }
        });

        $unique = [];
        foreach ($terms as $term) {
            if ($term !== '') {
                $unique[mb_strtolower($term, 'UTF-8')] ??= $term;
            }
        }

        return array_values($unique);
    }

    /** CHỨC NĂNG: Tách `customer_brief` thành chữ in (`EXACT TEXT TO RENDER`) và hướng dẫn (`DESIGN DETAILS`), bỏ `last_edit_note`. */
    private function buildCustomerBriefBlocks(mixed $customerBrief): array
    {
        if (! is_array($customerBrief) || $customerBrief === []) {
            return [null, null];
        }

        $exactLines = [];
        $detailLines = [];
        foreach ($customerBrief as $rawKey => $value) {
            if (! is_string($rawKey)) {
                continue;
            }
            $key = strtolower(trim($rawKey));
            if ($key === '' || $key === 'last_edit_note') {
                continue;
            }
            if ($key === 'extra_texts') {
                foreach (is_array($value) ? $value : [$value] as $item) {
                    if (is_scalar($item) && ! is_bool($item) && trim((string) $item) !== '') {
                        $exactLines[] = sprintf('- extra text: "%s"', trim((string) $item));
                    }
                }
                continue;
            }
            if (! is_scalar($value) || is_bool($value) || trim((string) $value) === '') {
                continue;
            }
            $label = str_replace('_', ' ', $key);
            $text = trim((string) $value);
            if (in_array($key, self::PRINTABLE_BRIEF_KEYS, true)) {
                $exactLines[] = sprintf('- %s: "%s"', $label, $text);
            } else {
                $detailLines[] = sprintf('- %s: %s', $label, $text);
            }
        }

        return [
            $exactLines !== [] ? "EXACT TEXT TO RENDER (preserve exact Vietnamese diacritics and characters):\n" . implode("\n", $exactLines) : null,
            $detailLines !== [] ? "DESIGN DETAILS (for guidance, do not print):\n" . implode("\n", $detailLines) : null,
        ];
    }

    /** CHỨC NĂNG: Chuyển từng nhóm DNA sang 1 dòng `Section: key: val; ...`, scrub giá trị và cắt ≤ 900 ký tự. */
    private function buildVisualStyleLines(mixed $dna, array $exclusionTerms): array
    {
        if (! is_array($dna) || $dna === []) {
            return [];
        }

        $lines = [];
        foreach ($dna as $sectionKey => $sectionData) {
            if (! is_string($sectionKey) || trim($sectionKey) === '') {
                continue;
            }
            $pairs = $this->flattenAssociativePairs($sectionData, '', $exclusionTerms);
            if ($pairs === []) {
                continue;
            }
            $title = ucwords(trim(str_replace('_', ' ', $sectionKey)));
            $lines[] = $this->truncateText(sprintf('%s: %s', $title, implode('; ', $pairs)), self::MAX_SECTION_LENGTH);
        }

        return $lines;
    }

    /** CHỨC NĂNG: Dựng khối `PRINT` từ `print_profile` (chuẩn hóa khóa `_mm`). */
    private function buildPrintBlock(mixed $printProfile, array $exclusionTerms): ?string
    {
        if (! is_array($printProfile) || $printProfile === []) {
            return null;
        }

        $items = [];
        foreach ($printProfile as $key => $value) {
            if ($value === null || $value === false || $value === '' || $value === []) {
                continue;
            }
            if (is_string($key) && str_ends_with($key, '_mm') && is_numeric($value)) {
                $items[] = sprintf('%s: %s mm', trim(str_replace('_', ' ', substr($key, 0, -3))), (string) $value);
                continue;
            }
            $prefix = is_string($key) ? trim(str_replace('_', ' ', $key)) : '';
            array_push($items, ...$this->flattenAssociativePairs($value, $prefix, $exclusionTerms));
        }

        return $items !== [] ? "PRINT:\n" . implode('; ', $items) : null;
    }

    /** CHỨC NĂNG: Hợp nhất `subject_rules.forbidden` (đã scrub) + cụm chung, nối dấu phẩy, bỏ trùng. */
    private function buildNegativePrompt(mixed $forbiddenRules, array $exclusionTerms): ?string
    {
        $unique = [];
        foreach (array_merge($this->collectScrubbedListItems($forbiddenRules, $exclusionTerms), self::DEFAULT_NEGATIVE_TERMS) as $item) {
            $clean = trim($item);
            if ($clean !== '') {
                $unique[mb_strtolower($clean, 'UTF-8')] ??= $clean;
            }
        }

        return $unique !== [] ? implode(', ', array_values($unique)) : null;
    }

    /** CHỨC NĂNG: Ghép các khối ≤ 6000 ký tự; giữ nguyên các khối bắt buộc, thu gọn DNA trước rồi tới `PRINT`/`MUST KEEP`. */
    private function assemblePromptWithinLimit(
        array $requiredBlocks,
        array $dnaLines,
        ?string $printBlock,
        ?string $mustKeepBlock,
    ): string {
        $join = static fn (array $blocks): string => implode("\n\n", array_values(array_filter(
            $blocks,
            static fn (?string $b): bool => $b !== null && trim($b) !== '',
        )));

        $dnaBlock = $dnaLines !== [] ? "VISUAL STYLE:\n" . implode("\n", $dnaLines) : null;
        $full = $join([...$requiredBlocks, $dnaBlock, $printBlock, $mustKeepBlock]);
        if (mb_strlen($full, 'UTF-8') <= self::MAX_PROMPT_LENGTH) {
            return $full;
        }

        $withoutDna = $join([...$requiredBlocks, $printBlock, $mustKeepBlock]);
        if (mb_strlen($withoutDna, 'UTF-8') <= self::MAX_PROMPT_LENGTH) {
            $fittedDna = $this->fitVisualStyleBlock($dnaLines, self::MAX_PROMPT_LENGTH - mb_strlen($withoutDna, 'UTF-8') - 2);

            return $join([...$requiredBlocks, $fittedDna, $printBlock, $mustKeepBlock]);
        }

        $remaining = self::MAX_PROMPT_LENGTH - mb_strlen($join($requiredBlocks), 'UTF-8');
        $fittedPrint = ($printBlock !== null && $remaining > 12)
            ? $this->truncateText($printBlock, $remaining - 2)
            : null;
        if ($fittedPrint !== null) {
            $remaining -= mb_strlen($fittedPrint, 'UTF-8') + 2;
        }
        $fittedMustKeep = ($mustKeepBlock !== null && $remaining > 12)
            ? $this->truncateText($mustKeepBlock, $remaining - 2)
            : null;

        return $join([...$requiredBlocks, $fittedPrint, $fittedMustKeep]);
    }

    /** CHỨC NĂNG: Cắt gọn khối `VISUAL STYLE` khớp vừa ngân sách ký tự còn lại. */
    private function fitVisualStyleBlock(array $dnaLines, int $budget): ?string
    {
        $header = "VISUAL STYLE:\n";
        $headerLen = mb_strlen($header, 'UTF-8');
        if ($dnaLines === [] || $budget <= $headerLen + 3) {
            return null;
        }

        $remaining = $budget - $headerLen;
        $kept = [];
        foreach ($dnaLines as $line) {
            $sep = $kept === [] ? 0 : 1;
            $len = mb_strlen($line, 'UTF-8');
            if ($len + $sep <= $remaining) {
                $kept[] = $line;
                $remaining -= ($len + $sep);
                continue;
            }
            if ($remaining - $sep >= 12) {
                $kept[] = $this->truncateText($line, $remaining - $sep);
            }
            break;
        }

        return $kept !== [] ? $header . implode("\n", $kept) : null;
    }

    /** CHỨC NĂNG: Làm phẳng đệ quy mảng DNA thành `key: value`, bỏ null/rỗng/false và chỉ scrub giá trị. */
    private function flattenAssociativePairs(mixed $data, string $prefix, array $exclusionTerms): array
    {
        if ($data === null || $data === false || $data === '' || $data === []) {
            return [];
        }
        if ($data === true) {
            return $prefix !== '' ? [$prefix . ': yes'] : [];
        }
        if (is_scalar($data)) {
            $cleanValue = $this->sanitizeDnaText((string) $data, $exclusionTerms);

            return $cleanValue === '' ? [] : [$prefix !== '' ? sprintf('%s: %s', $prefix, $cleanValue) : $cleanValue];
        }
        if (! is_array($data)) {
            return [];
        }

        if (array_is_list($data)) {
            $scalars = [];
            $nested = [];
            foreach ($data as $item) {
                if (is_array($item)) {
                    array_push($nested, ...$this->flattenAssociativePairs($item, $prefix, $exclusionTerms));
                } elseif (is_scalar($item) && ! is_bool($item)) {
                    $clean = $this->sanitizeDnaText((string) $item, $exclusionTerms);
                    if ($clean !== '') {
                        $scalars[] = $clean;
                    }
                }
            }
            $out = [];
            if ($scalars !== []) {
                $joined = implode(', ', array_values(array_unique($scalars)));
                $out[] = $prefix !== '' ? sprintf('%s: %s', $prefix, $joined) : $joined;
            }

            return array_merge($out, $nested);
        }

        $pairs = [];
        foreach ($data as $key => $value) {
            $label = is_string($key) ? trim(str_replace('_', ' ', $key)) : '';
            $nextPrefix = $prefix !== '' && $label !== '' ? $prefix . ' ' . $label : ($label !== '' ? $label : $prefix);
            array_push($pairs, ...$this->flattenAssociativePairs($value, $nextPrefix, $exclusionTerms));
        }

        return $pairs;
    }

    /** CHỨC NĂNG: Trích xuất và scrub danh sách chuỗi phẳng từ `subject_rules`. */
    private function collectScrubbedListItems(mixed $items, array $exclusionTerms): array
    {
        if (is_scalar($items) && ! is_bool($items)) {
            $items = [(string) $items];
        }
        if (! is_array($items) || $items === []) {
            return [];
        }

        $unique = [];
        array_walk_recursive($items, function (mixed $item) use (&$unique, $exclusionTerms): void {
            if (! is_scalar($item) || is_bool($item)) {
                return;
            }
            $clean = $this->sanitizeDnaText((string) $item, $exclusionTerms);
            if ($clean !== '') {
                $unique[mb_strtolower($clean, 'UTF-8')] ??= $clean;
            }
        });

        return array_values($unique);
    }

    /** CHỨC NĂNG: Đổi `_` sang dấu cách (giữ nguyên hex) và gột sạch thông tin khách cũ. */
    private function sanitizeDnaText(string $text, array $exclusionTerms): string
    {
        $normalized = trim(str_replace('_', ' ', $text));

        return $normalized !== '' ? $this->scrubber->scrub($normalized, $exclusionTerms) : '';
    }

    /** CHỨC NĂNG: Cắt chuỗi UTF-8 không vượt quá `$maxLength` ký tự. */
    private function truncateText(string $text, int $maxLength): string
    {
        if ($maxLength <= 0) {
            return '';
        }
        if (mb_strlen($text, 'UTF-8') <= $maxLength) {
            return $text;
        }

        return $maxLength <= 3
            ? mb_substr($text, 0, $maxLength, 'UTF-8')
            : rtrim(mb_substr($text, 0, $maxLength - 3, 'UTF-8')) . '...';
    }
}
