<?php

namespace Modules\VisualStyle\Services\Embedding;

use Normalizer;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ lọc gột sạch thông tin định danh khách cũ dùng chung
 * (`VisualContentScrubber`) cho lập chỉ mục vector, nạp mẫu khách chốt
 * và mô tả tìm kiếm chất liệu.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - collectTerms(): gom cụm từ loại trừ từ 5 khóa `content_exclusions`,
 *   chuẩn hóa Unicode NFC, bỏ cụm < 2 ký tự, khử trùng không phân biệt
 *   hoa thường và sắp xếp cụm dài trước cụm ngắn.
 * - scrub(): xóa URL, email, SĐT và các cụm từ loại trừ theo ranh giới
 *   từ Unicode chính xác (`(?<![\p{L}\p{N}])...(?![\p{L}\p{N}])`).
 * - scrubWithExclusions(): gom cụm loại trừ từ nhiều nguồn rồi gột sạch
 *   văn bản trong một lần gọi.
 * - normalizeTerms() / normalizeUnicode(): chuẩn hóa nội bộ.
 * =====================================================================
 */
class VisualContentScrubber
{
    /** @var list<string> 5 khóa thuộc `content_exclusions` cần loại bỏ hoàn toàn. */
    public const EXCLUSION_KEYS = [
        'brand_names',
        'product_names',
        'contact_info',
        'characters_or_mascots',
        'sample_text',
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Gom danh sách cụm từ loại trừ từ một hoặc nhiều nguồn `content_exclusions`.
     * =====================================================================
     * INPUT : mixed ...$exclusionSources (mảng/null chứa các khóa loại trừ).
     * OUTPUT: list<string> đã chuẩn hóa NFC, bỏ < 2 ký tự, khử trùng, xếp dài trước ngắn sau.
     * SIDE EFFECT: không.
     * =====================================================================
     *
     * @return list<string>
     */
    public function collectTerms(mixed ...$exclusionSources): array
    {
        $rawTerms = [];

        foreach ($exclusionSources as $source) {
            if (! is_array($source)) {
                continue;
            }

            foreach (self::EXCLUSION_KEYS as $key) {
                $bucket = $source[$key] ?? null;
                if (is_array($bucket)) {
                    foreach ($bucket as $item) {
                        if (is_scalar($item)) {
                            $rawTerms[] = (string) $item;
                        }
                    }
                } elseif (is_string($bucket)) {
                    $rawTerms[] = $bucket;
                }
            }
        }

        return $this->normalizeTerms($rawTerms);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Gột sạch URL, email, SĐT và các cụm từ loại trừ khỏi văn bản.
     * =====================================================================
     * INPUT : string $text, list<string> $terms.
     * OUTPUT: string đã chuẩn hóa NFC và xóa sạch thông tin nhạy cảm/loại trừ.
     * SIDE EFFECT: không.
     * =====================================================================
     *
     * @param  list<string>  $terms
     */
    public function scrub(string $text, array $terms): string
    {
        $clean = trim($this->normalizeUnicode($text));
        if ($clean === '') {
            return '';
        }

        // Xóa URL, email và SĐT Việt Nam/quốc tế trước khi áp dụng danh sách cụm loại trừ.
        $clean = preg_replace('/https?:\/\/\S+|www\.\S+/iu', ' ', $clean) ?? $clean;
        $clean = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu', ' ', $clean) ?? $clean;
        $clean = preg_replace('/(?:\+?84|0)(?:[\s.\-]?\d){8,10}\b/u', ' ', $clean) ?? $clean;

        foreach ($this->normalizeTerms($terms) as $term) {
            $escaped = preg_quote($term, '/');
            $clean = preg_replace('/(?<![\p{L}\p{N}])' . $escaped . '(?![\p{L}\p{N}])/iu', ' ', $clean) ?? $clean;
        }

        $clean = preg_replace('/\s+/u', ' ', $clean) ?? $clean;

        return trim($clean, " \t\n\r\0\x0B,;|/-");
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Gom cụm từ loại trừ từ nhiều nguồn rồi gột sạch văn bản đầu vào.
     * =====================================================================
     * INPUT : string $text, mixed ...$exclusionSources.
     * OUTPUT: string văn bản sạch.
     * SIDE EFFECT: không.
     * =====================================================================
     */
    public function scrubWithExclusions(string $text, mixed ...$exclusionSources): string
    {
        return $this->scrub($text, $this->collectTerms(...$exclusionSources));
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa NFC, lọc cụm < 2 ký tự, khử trùng không phân biệt
     *            hoa thường và sắp xếp dài trước ngắn sau.
     * =====================================================================
     * INPUT : array<int, mixed> $terms.
     * OUTPUT: list<string>.
     * SIDE EFFECT: không.
     * =====================================================================
     *
     * @param  array<int, mixed>  $terms
     * @return list<string>
     */
    private function normalizeTerms(array $terms): array
    {
        $map = [];
        foreach ($terms as $term) {
            if (! is_scalar($term)) {
                continue;
            }
            $clean = trim($this->normalizeUnicode((string) $term));
            if (mb_strlen($clean, 'UTF-8') < 2) {
                continue;
            }
            $map[mb_strtolower($clean, 'UTF-8')] ??= $clean;
        }

        $unique = array_values($map);
        usort($unique, static fn (string $a, string $b): int => mb_strlen($b, 'UTF-8') <=> mb_strlen($a, 'UTF-8'));

        return $unique;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa chuỗi Unicode về dạng tổ hợp chuẩn NFC nếu có `Normalizer`.
     * =====================================================================
     * INPUT : string $value.
     * OUTPUT: string dạng NFC (hoặc nguyên bản nếu không có ext-intl).
     * SIDE EFFECT: không.
     * =====================================================================
     */
    private function normalizeUnicode(string $value): string
    {
        if ($value === '' || ! class_exists(Normalizer::class)) {
            return $value;
        }

        $normalized = Normalizer::normalize($value, Normalizer::FORM_C);

        return is_string($normalized) ? $normalized : $value;
    }
}
