<?php

namespace Modules\VisualStyle\Services\Ingredients;

use InvalidArgumentException;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Models\VisualReference;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ chuẩn hóa tiêu chí tìm kiếm tiếng Việt theo từng
 * ngăn chất liệu sang cụm truy vấn đồ họa phẳng 2D (`DesignIngredientQueryBuilder`).
 * =====================================================================
 *
 * Bảo đảm khi tìm trên Pinterest / Behance / Dribbble sẽ ưu tiên chất liệu
 * thiết kế phẳng (chữ, bố cục khung, vân nền, họa tiết hoa lá) và tự động
 * loại trừ ảnh chụp 3D/mockup chai lọ (`-mockup -bottle -3d -"hand holding"`).
 */
class DesignIngredientQueryBuilder
{
    /** @var list<string> Các từ khóa loại trừ mặc định để giữ kết quả ở dạng đồ họa phẳng 2D. */
    public const DEFAULT_EXCLUDE_TERMS = [
        'mockup',
        'bottle',
        '3d',
        'hand holding',
    ];

    /** @var array<string, string> Hậu tố chuyên biệt theo từng ngăn chất liệu. */
    private const CATEGORY_QUALIFIERS = [
        'typography'         => 'typography lettering font specimen flat',
        'layout_frame'       => 'flat badge label frame border layout template',
        'background_texture' => 'flat seamless background texture',
        'color_palette'      => 'color palette swatches color scheme flat',
        'decoration_motif'   => 'flat vector doodle illustration motif isolated',
        'full_design'        => 'flat 2d label sticker graphic design',
    ];

    /** @var array<string, string> Mở rộng từ khóa tiếng Việt thông dụng sang thuật ngữ thiết kế quốc tế. */
    private const VIETNAMESE_DESIGN_EXPANSIONS = [
        'hoa lá'       => 'floral botanical leaves',
        'hoa nhí'      => 'ditsy floral tiny flowers',
        'dễ thương'    => 'cute pastel kawaii',
        'hoài cổ'      => 'retro vintage nostalgic',
        'cổ điển'      => 'vintage retro classic',
        'truyền thống' => 'traditional heritage classic',
        'đông dương'   => 'indochine vintage heritage',
        'bao cấp'      => 'vietnam retro poster nostalgic',
        'hiện đại'     => 'modern contemporary clean',
        'viết tay'     => 'handwritten script',
        'vẽ tay'       => 'hand drawn sketch',
        'thư pháp'     => 'calligraphy brush',
        'tối giản'     => 'minimalist clean',
        'sang trọng'   => 'luxury elegant gold',
        'sang chảnh'   => 'luxury chic elegant',
        'mộc mạc'      => 'rustic organic craft',
        'giấy kraft'   => 'kraft paper texture',
        'màu nước'     => 'watercolor wash',
        'nét mảnh'     => 'fine line art',
        'tết'          => 'lunar new year festive blossom',
        'trung thu'    => 'mid autumn festival',
        'noel'         => 'christmas holiday festive',
        'giáng sinh'   => 'christmas holiday festive',
        'valentine'    => 'valentine love romantic',
        'trà sữa'      => 'milk tea cafe',
        'trà trái cây' => 'fruit tea tropical fresh',
        'cà phê'       => 'coffee cafe',
        'matcha'       => 'matcha green tea japanese',
        'mỹ phẩm'      => 'cosmetic skincare minimal',
        'bánh kẹo'     => 'bakery pastry sweet',
        'ăn vặt'       => 'snack food doodle',
    ];

    /**
     * CHỨC NĂNG: Dựng gói tham số truy vấn ảnh phẳng chuẩn từ từ khóa tiếng Việt + ngăn chất liệu.
     *
     * @param  list<string>  $extraExcludeTerms
     * @return array{
     *   raw_query: string,
     *   query: string,
     *   category: string,
     *   site_filter: ?string,
     *   exclude_terms: list<string>
     * }
     */
    public function build(
        string $rawQuery,
        VisualIngredientCategory|string $category = VisualIngredientCategory::DecorationMotif,
        ?string $siteFilter = 'pinterest.com',
        array $extraExcludeTerms = [],
    ): array {
        $trimmed = trim($rawQuery);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Từ khóa tìm kiếm chất liệu không được để trống.');
        }

        $categoryEnum = $category instanceof VisualIngredientCategory
            ? $category
            : (VisualIngredientCategory::tryFrom($category) ?? VisualIngredientCategory::DecorationMotif);

        $expandedHints = $this->resolveVietnameseExpansions($trimmed);
        $qualifier = self::CATEGORY_QUALIFIERS[$categoryEnum->value] ?? self::CATEGORY_QUALIFIERS['decoration_motif'];

        $parts = [$trimmed];
        if ($expandedHints !== '') {
            $parts[] = $expandedHints;
        }
        $parts[] = $qualifier;

        $normalizedSite = $this->normalizeSiteFilter($siteFilter);
        $excludes = array_values(array_unique(array_filter(array_map(
            static fn ($t): string => ltrim(trim((string) $t), '-'),
            array_merge(self::DEFAULT_EXCLUDE_TERMS, $extraExcludeTerms),
        ))));

        return [
            'raw_query'     => $trimmed,
            'query'         => trim(preg_replace('/\s+/u', ' ', implode(' ', $parts)) ?? $trimmed),
            'category'      => $categoryEnum->value,
            'site_filter'   => $normalizedSite,
            'exclude_terms' => $excludes,
        ];
    }

    /**
     * CHỨC NĂNG: Tạo chuỗi gợi ý tìm kiếm sạch (0 rò rỉ thương hiệu khách cũ) từ 1 `VisualReference`
     * để làm `queryHint` cho Google Lens hoặc làm truy vấn dự phòng khi ảnh nằm ở máy cục bộ.
     */
    public function buildHintFromReference(VisualReference $reference): string
    {
        $reference->loadMissing('latestAnalysis');
        $categoryEnum = VisualIngredientCategory::tryFrom((string) ($reference->ingredient_category ?: 'full_design'))
            ?? VisualIngredientCategory::FullDesign;

        $tokens = [];
        if (is_string($reference->title) && trim($reference->title) !== '') {
            $tokens[] = trim($reference->title);
        }
        if (is_array($reference->tags_json)) {
            foreach (array_slice($reference->tags_json, 0, 5) as $tag) {
                if (is_string($tag) && trim($tag) !== '') {
                    $tokens[] = trim($tag);
                }
            }
        }

        $rawDna = is_array($reference->latestAnalysis?->raw_dna_json) ? $reference->latestAnalysis->raw_dna_json : [];
        if ($rawDna !== []) {
            foreach ([
                $rawDna['typography']['font_group'] ?? null,
                $rawDna['illustration']['technique'] ?? null,
                $rawDna['environment']['frame_style'] ?? null,
                $rawDna['environment']['background_type'] ?? null,
                $rawDna['color_mood']['mood_group'] ?? null,
            ] as $trait) {
                if (is_string($trait) && trim($trait) !== '' && $trait !== 'none') {
                    $tokens[] = str_replace('_', ' ', trim($trait));
                }
            }
            if (is_array($rawDna['decoration']['motif_groups'] ?? null)) {
                foreach (array_slice($rawDna['decoration']['motif_groups'], 0, 3) as $motif) {
                    if (is_string($motif) && trim($motif) !== '') {
                        $tokens[] = str_replace('_', ' ', trim($motif));
                    }
                }
            }
        }

        $joined = trim(implode(' ', array_unique($tokens)));
        // Xóa SĐT/URL nếu tiêu đề file cũ có chứa SĐT
        $joined = preg_replace('/(?:\+?84|0)(?:[\s.\-]?\d){8,10}\b/u', ' ', $joined) ?? $joined;
        $joined = trim(preg_replace('/\s+/u', ' ', $joined) ?? '');

        if ($joined !== '') {
            return mb_substr($joined, 0, 140);
        }

        return self::CATEGORY_QUALIFIERS[$categoryEnum->value] ?? 'flat graphic design element';
    }

    /**
     * CHỨC NĂNG: Rút gọn tiêu đề bài đăng web (Behance/Pinterest/Facebook) thành từ khóa sạch 5–8 từ
     * để làm truy vấn dự phòng khi Google Lens bị chặn tải ảnh nguồn hoặc trả về rỗng.
     */
    public function sanitizeLensFallbackQuery(string $rawHint): string
    {
        $clean = trim($rawHint);
        if ($clean === '') {
            return '';
        }

        // Bỏ phần hậu tố tiêu đề trang web kiểu ":: Photos, videos... :: Behance", "| Pinterest", "- Dribbble"
        $clean = preg_replace('/\s*(?:::|\||—|–)\s*.*$/u', '', $clean) ?? $clean;
        $clean = preg_replace('/\b(?:behance|pinterest|dribbble|facebook|instagram|projects?|photos?|videos?|branding)\b/iu', ' ', $clean) ?? $clean;
        $clean = preg_replace('/https?:\/\/\S+/iu', ' ', $clean) ?? $clean;
        $clean = preg_replace('/(?:\+?84|0)(?:[\s.\-]?\d){8,10}\b/u', ' ', $clean) ?? $clean;
        $clean = trim(preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $clean) ?? '');
        $clean = trim(preg_replace('/\s+/u', ' ', $clean) ?? '');

        $words = preg_split('/\s+/u', $clean) ?: [];

        return mb_substr(implode(' ', array_slice($words, 0, 8)), 0, 90);
    }

    /** CHỨC NĂNG: Bổ sung từ khóa tiếng Anh tương ứng với cụm tiếng Việt trong yêu cầu. */
    private function resolveVietnameseExpansions(string $query): string
    {
        $low = mb_strtolower($query, 'UTF-8');
        $matched = [];

        foreach (self::VIETNAMESE_DESIGN_EXPANSIONS as $viPhrase => $enTerms) {
            if (str_contains($low, $viPhrase)) {
                $matched[] = $enTerms;
            }
        }

        return implode(' ', array_slice($matched, 0, 4));
    }

    /** CHỨC NĂNG: Chuẩn hóa tên miền dùng để lọc kết quả. */
    private function normalizeSiteFilter(?string $siteFilter): ?string
    {
        if ($siteFilter === null) {
            return null;
        }
        $clean = strtolower(trim($siteFilter));
        if ($clean === '' || $clean === 'all' || $clean === '*') {
            return null;
        }
        $clean = preg_replace('#^https?://#i', '', $clean) ?? $clean;
        $clean = trim($clean, " \t\n\r\0\x0B/");

        return $clean !== '' ? $clean : null;
    }
}
