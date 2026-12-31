<?php

namespace Modules\VisualStyle\Services\Ingredients;

use Modules\VisualStyle\Services\Embedding\VisualContentScrubber;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Làm sạch chữ và thẻ của chất liệu trước khi đưa vào mô tả
 * tìm kiếm: bỏ nội dung mẫu của khách, mã màu HEX và dấu câu thừa.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - excludedTerms(): gom cụm từ loại trừ từ DNA và các nguồn bổ sung.
 * - tags(): lọc sạch `tag_suggestions`, bỏ trùng và giới hạn số lượng.
 * - clean(): làm sạch một đoạn chữ.
 * - isHexColor(): kiểm tra chuỗi có phải mã màu HEX.
 * =====================================================================
 */
class VisualIngredientTextCleaner
{
    private const MAX_TAG_CHARS = 60;
    private const MAX_TAGS_COUNT = 10;

    /** CHỨC NĂNG: Nhận bộ lọc nội dung dùng chung. */
    public function __construct(
        private readonly VisualContentScrubber $scrubber,
    ) {}

    /** CHỨC NĂNG: Gom cụm từ loại trừ từ `$rawDna['content_exclusions']` và mọi định dạng `$excludedSources`. */
    public function excludedTerms(array $rawDna, array $excludedSources): array
    {
        $sources = [$rawDna['content_exclusions'] ?? null];
        if (array_intersect(VisualContentScrubber::EXCLUSION_KEYS, array_keys($excludedSources)) !== []) {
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

    /** CHỨC NĂNG: Lọc sạch `tag_suggestions` qua `VisualContentScrubber`, bỏ mã HEX và khử trùng. */
    public function tags(array $rawDna, array $excludedTerms): array
    {
        $rawTags = is_array($rawDna['tag_suggestions'] ?? null) ? $rawDna['tag_suggestions'] : [];
        $cleanTags = [];
        $seenLower = [];

        foreach ($rawTags as $tag) {
            if (! is_string($tag) || $this->isHexColor(trim($tag))) {
                continue;
            }
            $clean = $this->clean($tag, $excludedTerms);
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

    /** CHỨC NĂNG: Xóa token mã màu HEX, chạy `VisualContentScrubber` và dọn dấu câu thừa. */
    public function clean(string $text, array $excludedTerms): string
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
    public function isHexColor(string $value): bool
    {
        return preg_match('/^#(?:[0-9A-Fa-f]{3,4}|[0-9A-Fa-f]{6}|[0-9A-Fa-f]{8})$/', $value) === 1;
    }
}
