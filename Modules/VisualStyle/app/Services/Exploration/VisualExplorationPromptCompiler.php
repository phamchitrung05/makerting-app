<?php

namespace Modules\VisualStyle\Services\Exploration;

use InvalidArgumentException;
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
 * - __construct(): nhận bộ scrubber và khởi tạo formatter thuần.
 * - compile(): biên dịch năm khối, giữ nguyên chữ in và khóa tỷ lệ hình học vật lý.
 * - buildGeometricRatioLockDirective(): khóa tỷ lệ khổ in khi lệch canvas quá 1.25 lần.
 * - extractExclusionTerms(): gom từ loại trừ.
 * - buildCustomerBriefBlocks(): tách chữ in và hướng dẫn.
 * - buildPrintBlock(): định dạng thông số in.
 * - buildNegativePrompt(): hợp nhất điều cấm.
 * - assemblePromptWithinLimit(): ưu tiên khối bắt buộc trong 6000 ký tự.
 * - collectScrubbedListItems(): lọc danh sách quy tắc chủ thể.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT: payload, yêu cầu, tỷ lệ. OUTPUT: prompt/negative_prompt; không DB/HTTP.
 * =====================================================================
 */
class VisualExplorationPromptCompiler
{
    private const MAX_SECTION_LENGTH = 650;

    private const MAX_PROMPT_LENGTH = 6000;

    /** @var list<string> Danh sách khóa trong `customer_brief` được phép in thành chữ lên ấn phẩm. */
    public const PRINTABLE_BRIEF_KEYS = [
        'brand_name', 'product_name', 'title', 'slogan', 'tagline',
        'phone', 'hotline', 'address', 'website', 'email', 'facebook', 'zalo', 'extra_texts',
    ];

    private readonly VisualPromptSectionFormatter $formatter;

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
    ) {
        $this->formatter = new VisualPromptSectionFormatter($scrubber);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Biên dịch `promptPayload` + `briefText` + `aspectRatio` sang
     *            `prompt` (≤ 6000 ký tự) và `negative_prompt` sạch tên khách cũ.
     *            Khóa tỷ lệ khổ in trong FORMAT & PRINT khi lệch canvas quá 1.25 lần.
     * =====================================================================
     * INPUT : array<string, mixed> $promptPayload, string $briefText, string $aspectRatio.
     * OUTPUT: array{prompt: string, negative_prompt: ?string}. SIDE EFFECT: không.
     * EXCEPTION: InvalidArgumentException nếu riêng các khối bắt buộc vượt 6000 ký tự.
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
        $ratioLock = $this->buildGeometricRatioLockDirective($promptPayload['print_profile'] ?? null, $aspectRatio, $designType);
        if ($ratioLock !== null) {
            $formatBlock .= "\n" . $ratioLock;
        }
        $customerRequestBlock = trim($briefText) !== '' ? "CUSTOMER REQUEST (highest priority):\n" . trim($briefText) : null;
        [$exactTextBlock, $designDetailsBlock] = $this->buildCustomerBriefBlocks($promptPayload['customer_brief'] ?? []);
        $dna = is_array($promptPayload['dna'] ?? null) ? $promptPayload['dna'] : [];
        $dnaLines = $this->formatter->buildArtStyleLines($dna, $terms, self::MAX_SECTION_LENGTH);
        $layoutBlock = $this->formatter->buildLayoutMapBlock($dna['composition'] ?? [], $terms);
        $colorBlock = $this->formatter->buildColorRolesBlock($dna['color_mood'] ?? [], $terms);
        $printBlock = $this->buildPrintBlock($promptPayload['print_profile'] ?? [], $terms);

        $subjectRules = is_array($promptPayload['subject_rules'] ?? null) ? $promptPayload['subject_rules'] : [];
        $mustKeepItems = $this->collectScrubbedListItems($subjectRules['preserve'] ?? [], $terms);
        $mustKeepBlock = $mustKeepItems !== [] ? "MUST KEEP:\n" . implode('; ', $mustKeepItems) : null;

        return [
            'prompt' => $this->assemblePromptWithinLimit(
                requiredBlocks: ["FORMAT & PRINT:\n" . $formatBlock, $customerRequestBlock, $exactTextBlock, $designDetailsBlock, $layoutBlock, $colorBlock],
                dnaLines: $dnaLines,
                printBlock: $printBlock,
                mustKeepBlock: $mustKeepBlock,
            ),
            'negative_prompt' => $this->buildNegativePrompt($subjectRules['forbidden'] ?? [], $terms),
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Giữ tỷ lệ hình học vật lý, chừa lề trắng theo chiều lệch so với canvas.
     * INPUT: Khổ in có width_mm/height_mm, tỷ lệ canvas W:H và loại thiết kế.
     * OUTPUT: Chỉ dẫn tiếng Anh khi lệch > 1.25; null nếu khớp, dữ liệu lỗi hoặc ảnh sản phẩm.
     * SIDE EFFECT: Không; không đổi kích thước canvas hay dữ liệu khổ in.
     * =====================================================================
     */
    private function buildGeometricRatioLockDirective(mixed $printProfile, string $aspectRatio, string $designType): ?string
    {
        if ($designType === 'product_photo' || ! is_array($printProfile)) {
            return null;
        }

        $canvasDimensions = explode(':', $aspectRatio);
        if (count($canvasDimensions) !== 2) {
            return null;
        }
        $widthMm = $printProfile['width_mm'] ?? null;
        $heightMm = $printProfile['height_mm'] ?? null;
        foreach ([$widthMm, $heightMm, ...$canvasDimensions] as $dimension) {
            if (! is_numeric($dimension) || ! is_finite((float) $dimension) || (float) $dimension <= 0) {
                return null;
            }
        }

        [$canvasW, $canvasH] = array_map('floatval', $canvasDimensions);
        $printRatio = (float) $widthMm / (float) $heightMm;
        $canvasRatio = $canvasW / $canvasH;
        if (! is_finite($printRatio) || ! is_finite($canvasRatio) || $printRatio <= 0 || $canvasRatio <= 0) {
            return null;
        }
        $distortion = max($printRatio / $canvasRatio, $canvasRatio / $printRatio);
        if ($distortion <= 1.25) {
            return null;
        }

        $size = sprintf('%s×%s mm', (string) (float) $widthMm, (string) (float) $heightMm);
        if ($printRatio < $canvasRatio) {
            return sprintf('GEOMETRIC RATIO LOCK: Preserve the exact physical geometry of the %s artwork (1:%.6g slender vertical proportion), centered on the canvas with wide clean white margins on left and right; do NOT stretch horizontally or widen to fill the frame.', $size, 1 / $printRatio);
        }

        return sprintf('GEOMETRIC RATIO LOCK: Preserve the exact physical geometry of the %s artwork (%.6g:1 wide horizontal proportion), centered on the canvas with wide clean white margins on top and bottom; do NOT stretch vertically to fill the frame.', $size, $printRatio);
    }

    /** CHỨC NĂNG: Gom từ loại trừ. INPUT: list phẳng hoặc 5 khóa. OUTPUT: danh sách từ duy nhất. */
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

    /** CHỨC NĂNG: Tách chữ in/hướng dẫn, bỏ last_edit_note. INPUT: brief. OUTPUT: hai khối nguyên văn. */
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

    /** CHỨC NĂNG: Dựng PRINT, chuẩn hóa mm. INPUT: profile, từ loại trừ. OUTPUT: khối in sạch hoặc null. */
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
            array_push($items, ...$this->formatter->flattenAssociativePairs($value, $prefix, $exclusionTerms));
        }

        return $items !== [] ? "PRINT:\n" . implode('; ', $items) : null;
    }

    /** CHỨC NĂNG: Hợp nhất điều cấm, bỏ trùng. INPUT: forbidden, từ loại trừ. OUTPUT: negative prompt sạch. */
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

    /**
     * CHỨC NĂNG: Giữ nguyên FORMAT/brief/bố cục/màu; cắt ART trước PRINT/MUST KEEP.
     * INPUT: các khối bắt buộc và tùy chọn. OUTPUT: prompt tối đa 6000 ký tự.
     * EXCEPTION: InvalidArgumentException nếu riêng nội dung bắt buộc đã quá dài;
     * không thể vừa giữ nguyên chữ khách vừa trả prompt dưới trần trong trường hợp đó.
     */
    private function assemblePromptWithinLimit(
        array $requiredBlocks,
        array $dnaLines,
        ?string $printBlock,
        ?string $mustKeepBlock,
    ): string {
        $join = static fn (array $blocks): string => implode("\n\n", array_filter(
            $blocks, static fn (?string $block): bool => $block !== null && trim($block) !== '',
        ));
        $remaining = self::MAX_PROMPT_LENGTH - mb_strlen($join($requiredBlocks), 'UTF-8');
        if ($remaining < 0) {
            throw new InvalidArgumentException('Nội dung bắt buộc vượt 6000 ký tự; hãy rút gọn yêu cầu và chữ in.');
        }
        // Cấp ngân sách cho PRINT/MUST KEEP trước, nhưng vẫn đặt PRINT cạnh FORMAT.
        $optional = [$printBlock, $mustKeepBlock, $dnaLines !== [] ? "ART STYLE & SURFACE:\n" . implode("\n", $dnaLines) : null];
        foreach ($optional as &$block) {
            $headerLength = $block !== null ? (int) strpos($block, "\n") : 0;
            $block = $block !== null && $remaining > $headerLength + 6
                ? $this->formatter->truncateText($block, $remaining - 2) : null;
            if ($block !== null) {
                $remaining -= mb_strlen($block, 'UTF-8') + 2;
            }
        }
        unset($block);
        [$printBlock, $mustKeepBlock, $artBlock] = $optional;
        $format = array_shift($requiredBlocks);

        return $join([$format, $printBlock, ...$requiredBlocks, $artBlock, $mustKeepBlock]);
    }

    /** CHỨC NĂNG: Lọc quy tắc chủ thể. INPUT: danh sách, từ loại trừ. OUTPUT: chuỗi sạch không trùng. */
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
            $clean = $this->formatter->sanitizeDnaText((string) $item, $exclusionTerms);
            if ($clean !== '') {
                $unique[mb_strtolower($clean, 'UTF-8')] ??= $clean;
            }
        });

        return array_values($unique);
    }
}
