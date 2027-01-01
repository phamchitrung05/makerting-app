<?php

namespace Modules\VisualStyle\Services\Matching;

use Illuminate\Support\Str;
use Modules\VisualStyle\DTOs\VisualColorIntentDto;
use Modules\VisualStyle\Services\Imaging\VisualColorMetrics;
use Modules\VisualStyle\Services\VisualStyleDnaAdapter;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ phân tích tín hiệu Brief tiếng Việt, phát hiện
 * ghi đè từ khách (để tự vô hiệu tiêu chí ảnh mẫu đã bị ghi đè), bắt
 * mâu thuẫn yêu cầu (`needs_clarification`) & quy đổi bảng màu CIE Lab.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nhận bộ đọc cụm màu.
 * - parse(): phân tích toàn diện `query_text`, `overrides`, `print_profile` -> mảng tín hiệu chuẩn.
 * - hexToLab(): quy đổi mã màu HEX sang tọa độ CIE Lab (D65) phục vụ kênh `color_lab`.
 * - paletteSimilarity(): đo độ gần giữa 2 bảng màu Lab theo khoảng cách ΔE đối xứng (`0..1`).
 * - extractTokens(): tách từ khóa sạch tiếng Việt có dấu & không dấu bỏ stopword.
 * - normalizeLabPalette() / hasPhrase() / inferDesignType(): chuẩn hóa và nhận diện.
 * - detectKeptSections() / detectDimensionsMm(): đọc nhóm giữ lại và kích thước.
 * - detectConflicts() / detectOverrides() / detectDnaSignals(): helper phân tích chuyên biệt.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Brief và ghi đè.
 * - OUTPUT: Tín hiệu ghép mẫu, ý màu và xung đột.
 * =====================================================================
 */
class VisualBriefSignalParser
{
    /** @var array<string, list<string>> Từ khóa nhận diện nhanh loại thiết kế từ tin nhắn. */
    private const DESIGN_TYPE_KEYWORDS = [
        'print_label'      => ['tem', 'nhan', 'decal', 'sticker', 'nhan dan', 'tem dan'],
        'logo'             => ['logo', 'thuong hieu', 'bieu tuong', 'monogram'],
        'cup_screen_print' => ['in lua', 'in ly', 'ly nhua', 'ly giay', 'coc nhua'],
        'illustration'     => ['minh hoa', 've tay', 'chibi', 'mascot', 'nhan vat'],
        'packaging_menu'   => ['bao bi', 'menu', 'thuc don', 'hop giay', 'tui giay', 'tui zip'],
        'product_photo'    => ['chup san pham', 'anh san pham', 'mockup', 'studio photo'],
    ];

    /** @var array<string, array<string, list<string>>> Bản đồ tín hiệu 8 DNA (section => token => từ khóa ASCII). */
    private const DNA_SIGNAL_MAP = [
        'typography' => [
            'handwritten' => ['viet tay', 'handwritten', 'thu phap', 'calligraphy', 'chu tay', 'script'],
            'serif'       => ['serif', 'co chan', 'co dien', 'vintage', 'sang trong'],
            'sans'        => ['sans', 'khong chan', 'hien dai', 'toi gian', 'minimal', 'modern'],
            'bold'        => ['in dam', 'chu dam', 'chu lon', 'to ro', 'noi bat'],
        ],
        'illustration' => [
            'watercolor'  => ['mau nuoc', 'watercolor', 'loang mau', 've mau nuoc'],
            'line_art'    => ['net manh', 'line art', 'net ve', '1 mau', 'mot mau', 'don sac', 'sketch', 'ky hoa'],
            'chibi'       => ['chibi', 'de thuong', 'cute', 'hoat hinh', 'kawaii'],
            'flat_vector' => ['flat', 'vector', 'phang', 'do hoa phang'],
            'vintage'     => ['vintage', 'thu cong', 'retro', 'moc mac', 'craft'],
        ],
        'decoration' => [
            'minimal'     => ['toi gian', 'minimal', 'don gian', 'khong hoa tiet', 'sach se', 'thoang'],
            'botanical'   => ['hoa la', 'la cay', 'thao moc', 'botanical', 'thien nhien'],
            'traditional' => ['tet', 'truyen thong', 'hoa mai', 'hoa dao', 'dong ho'],
            'ornate'      => ['cau ky', 'nhieu hoa tiet', 'ruc ro', 'hoa van day'],
        ],
        'color_mood' => [
            'warm'        => ['am ap', 'warm'],
            'cool'        => ['mat me', 'cool'],
            'pastel'      => ['pastel', 'nhe nhang', 'diu mat'],
            'monochrome'  => ['1 mau', 'mot mau', 'don sac', 'den trang', 'monochrome'],
            'vibrant'     => ['ruc ro', 'nhieu mau', 'gradient', 'sac so', 'tuoi sang'],
        ],
    ];

    /** CHỨC NĂNG: Nhận bộ đọc màu. INPUT: Bộ phân tích cụm từ. OUTPUT: Bộ đọc brief. */
    public function __construct(private readonly VisualColorPhraseParser $colors = new VisualColorPhraseParser()) {}

    /** @var list<string> */
    private const STOPWORDS = [
        'cho', 'toi', 'minh', 'em', 'anh', 'chi', 'shop', 'nhu', 'nay', 'kia', 'cua', 'voi',
        'va', 'la', 'co', 'duoc', 'mot', 'nhung', 'cac', 'lam', 'giup', 'muon', 'can', 'anh',
        'mau', 'theo', 'kieu', 'sang', 'hon', 'nhe', 'nha', 've', 'tu', 'den', 'phong', 'cach',
        'thiet', 'ke', 'loai', 'hinh',
    ];

    /**
     * CHỨC NĂNG: Phân tích toàn diện tin nhắn brief + overrides + print_profile.
     * INPUT : ?string $queryText, ?string $explicitDesignType, array<string, mixed> $explicitOverrides, array<string, mixed> $printProfile.
     * OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @param  array<string, mixed>  $explicitOverrides
     * @param  array<string, mixed>  $printProfile
     * @return array<string, mixed>
     */
    public function parse(
        ?string $queryText,
        ?string $explicitDesignType = null,
        array $explicitOverrides = [],
        array $printProfile = [],
    ): array {
        $raw = trim((string) ($queryText ?? ''));
        $lower = mb_strtolower($raw, 'UTF-8');
        $ascii = Str::ascii($lower);

        $inferredDesignType = $explicitDesignType ?: $this->inferDesignType($ascii);
        $staff = array_key_exists('color_intent', $explicitOverrides);
        $intent = $staff
            ? VisualColorIntentDto::fromArray((array) $explicitOverrides['color_intent'], 'staff')
            : $this->colors->parse($raw);
        $metrics = new VisualColorMetrics();
        $dnaSignals = $this->detectDnaSignals($ascii, $staff);
        if ($intent->roles) {
            $temperature = $metrics->temperature($intent->roles);
            if ($temperature !== 'neutral' && ! in_array($temperature, $dnaSignals['color_mood'] ?? [], true)) {
                $dnaSignals['color_mood'][] = $temperature;
            }
        }
        $overrides = $this->detectOverrides($raw, $ascii, $explicitOverrides, $intent);
        $keptSections = $this->detectKeptSections($ascii);
        $palette = array_map($metrics->normalizeHex(...), (array) ($explicitOverrides['palette_hex'] ?? []));
        $targetColorsHex = array_values(array_unique([
            ...array_diff(array_filter($palette), array_column($intent->avoid, 'hex')),
            ...array_column($intent->roles, 'hex'),
        ]));
        $dimensionsMm = $this->detectDimensionsMm($ascii, $printProfile);
        [$conflicts, $questions] = $this->detectConflicts($ascii, $explicitOverrides, $printProfile, $intent);

        return [
            'raw_text'                => $raw,
            'tokens'                  => $this->extractTokens($raw),
            'inferred_design_type'    => $inferredDesignType,
            'dna_signals'             => $dnaSignals,
            'kept_sections'           => $keptSections,
            'overrides'               => $overrides,
            'color_intent'            => $intent->toArray(),
            'target_colors_hex'       => $targetColorsHex,
            'target_palette_lab'      => array_values(array_filter(array_map(
                fn (string $hex): ?array => ($lab = $this->hexToLab($hex)) ? ['hex' => $hex, 'lab' => $lab, 'ratio' => 1.0] : null,
                $targetColorsHex,
            ))),
            'dimensions_mm'           => $dimensionsMm,
            'conflicts'               => $conflicts,
            'clarification_questions' => $questions,
        ];
    }

    /**
     * CHỨC NĂNG: Tách tập từ khóa sạch có dấu & không dấu cho so khớp mô tả.
     * INPUT : string $text. OUTPUT: list<string>. SIDE EFFECT: không.
     *
     * @return list<string>
     */
    public function extractTokens(string $text): array
    {
        $ascii = Str::ascii(mb_strtolower(trim($text), 'UTF-8'));
        $clean = preg_replace('/[^a-z0-9\s]+/i', ' ', $ascii) ?? $ascii;
        $parts = preg_split('/\s+/', trim($clean)) ?: [];

        $tokens = [];
        foreach ($parts as $part) {
            if (strlen($part) < 2 || in_array($part, self::STOPWORDS, true)) {
                continue;
            }
            $tokens[] = $part;
        }

        return array_values(array_unique($tokens));
    }

    /**
     * CHỨC NĂNG: Quy đổi mã màu HEX (`#RRGGBB`) sang tọa độ CIE Lab (D65) chuẩn.
     * INPUT : string $hex. OUTPUT: ?list<float> ([L, a, b]). SIDE EFFECT: không.
     *
     * @return list<float>|null
     */
    public function hexToLab(string $hex): ?array
    {
        $clean = ltrim(trim($hex), '#');
        if (strlen($clean) === 3) {
            $clean = $clean[0] . $clean[0] . $clean[1] . $clean[1] . $clean[2] . $clean[2];
        }
        if (strlen($clean) !== 6 || ! ctype_xdigit($clean)) {
            return null;
        }

        $r = hexdec(substr($clean, 0, 2)) / 255.0;
        $g = hexdec(substr($clean, 2, 2)) / 255.0;
        $b = hexdec(substr($clean, 4, 2)) / 255.0;

        $lin = static fn (float $c): float => $c > 0.04045 ? (($c + 0.055) / 1.055) ** 2.4 : ($c / 12.92);
        $rl = $lin($r);
        $gl = $lin($g);
        $bl = $lin($b);

        $x = ($rl * 0.4124564 + $gl * 0.3575761 + $bl * 0.1804375) / 0.95047;
        $y = ($rl * 0.2126729 + $gl * 0.7151522 + $bl * 0.0721750) / 1.00000;
        $z = ($rl * 0.0193339 + $gl * 0.1191920 + $bl * 0.9503041) / 1.08883;

        $f = static fn (float $t): float => $t > 0.008856 ? ($t ** (1.0 / 3.0)) : (7.787 * $t + 16.0 / 116.0);
        $fx = $f($x);
        $fy = $f($y);
        $fz = $f($z);

        return [
            round(116.0 * $fy - 16.0, 3),
            round(500.0 * ($fx - $fy), 3),
            round(200.0 * ($fy - $fz), 3),
        ];
    }

    /**
     * CHỨC NĂNG: Tính độ tương đồng giữa 2 bảng màu CIE Lab trong thang `0..1` (dựa trên trung bình ΔE tối thiểu).
     * INPUT : list<array<string, mixed>> $paletteA, list<array<string, mixed>> $paletteB.
     * OUTPUT: float (0..1). SIDE EFFECT: không.
     *
     * @param  list<array<string, mixed>>  $paletteA
     * @param  list<array<string, mixed>>  $paletteB
     */
    public function paletteSimilarity(array $paletteA, array $paletteB): float
    {
        $labsA = $this->normalizeLabPalette($paletteA);
        $labsB = $this->normalizeLabPalette($paletteB);
        if ($labsA === [] || $labsB === []) {
            return 0.0;
        }

        $avgMinDist = static function (array $src, array $dst): float {
            $totalW = 0.0;
            $weightedDist = 0.0;
            foreach ($src as $a) {
                $minD = INF;
                foreach ($dst as $b) {
                    $dL = $a['lab'][0] - $b['lab'][0];
                    $da = $a['lab'][1] - $b['lab'][1];
                    $db = $a['lab'][2] - $b['lab'][2];
                    $d = sqrt($dL * $dL + $da * $da + $db * $db);
                    if ($d < $minD) {
                        $minD = $d;
                    }
                }
                $w = max(0.05, (float) $a['ratio']);
                $totalW += $w;
                $weightedDist += $minD * $w;
            }

            return $totalW > 0.0 ? ($weightedDist / $totalW) : 100.0;
        };

        $symDeltaE = ($avgMinDist($labsA, $labsB) + $avgMinDist($labsB, $labsA)) * 0.5;

        // ΔE = 0 -> 1.0; ΔE = 25 -> ~0.60; ΔE >= 80 -> ~0.0
        return round(max(0.0, min(1.0, exp(-$symDeltaE / 42.0))), 4);
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa bảng Lab. INPUT: Mã hoặc dữ liệu đo. OUTPUT: Tọa độ và trọng số.
     * @param  list<array<string, mixed>>  $palette
     * @return list<array{lab: list<float>, ratio: float}>
     */
    private function normalizeLabPalette(array $palette): array
    {
        $out = [];
        foreach ($palette as $item) {
            if (is_array($item) && is_array($item['lab'] ?? null) && count($item['lab']) >= 3) {
                $out[] = [
                    'lab'   => array_map('floatval', array_slice($item['lab'], 0, 3)),
                    'ratio' => (float) ($item['ratio'] ?? $item['percent'] ?? 0.2),
                ];
            } elseif (is_string($item)) {
                $lab = $this->hexToLab($item);
                if ($lab !== null) {
                    $out[] = ['lab' => $lab, 'ratio' => 0.2];
                }
            }
        }

        return $out;
    }

    /** CHỨC NĂNG: Kiểm tra câu có chứa trọn cụm từ không. INPUT: Câu, cụm. OUTPUT: bool. */
    private function hasPhrase(string $ascii, string $phrase): bool
    {
        return preg_match('/(?<![a-z0-9])' . preg_quote($phrase, '/') . '(?![a-z0-9])/i', $ascii) === 1;
    }

    /** CHỨC NĂNG: Đoán loại ấn phẩm từ từ khóa trong yêu cầu. INPUT: Câu ASCII. OUTPUT: Loại hoặc null. */
    private function inferDesignType(string $ascii): ?string
    {
        foreach (self::DESIGN_TYPE_KEYWORDS as $type => $keywords) {
            foreach ($keywords as $kw) {
                if ($this->hasPhrase($ascii, $kw)) {
                    return $type;
                }
            }
        }

        return null;
    }

    /** CHỨC NĂNG: Dò đặc điểm DNA. INPUT: Câu, cờ bỏ màu. OUTPUT: Tín hiệu theo nhóm. */
    private function detectDnaSignals(string $ascii, bool $skipColor): array
    {
        $found = [];
        foreach (self::DNA_SIGNAL_MAP as $section => $tokenMap) {
            if ($skipColor && $section === 'color_mood') {
                continue;
            }
            $matched = [];
            foreach ($tokenMap as $canonical => $keywords) {
                foreach ($keywords as $kw) {
                    if ($this->hasPhrase($ascii, $kw)) {
                        $matched[] = $canonical;
                        break;
                    }
                }
            }
            if ($matched !== []) {
                $found[$section] = array_values(array_unique($matched));
            }
        }

        return $found;
    }

    /**
     * CHỨC NĂNG: Dò ghi đè. INPUT: Brief và ý màu. OUTPUT: Các cờ và nội dung thay thế.
     * @param  array<string, mixed>  $explicitOverrides
     * @return array<string, mixed>
     */
    private function detectOverrides(string $raw, string $ascii, array $explicitOverrides, VisualColorIntentDto $intent): array
    {
        $colorOverride = isset($explicitOverrides['color_mood'])
            || isset($explicitOverrides['background']) || isset($explicitOverrides['background_color'])
            || ! $intent->isEmpty()
            || ($intent->source !== 'staff' && (
                preg_match('/(?:đổi|chuyển)\s+sang\s+(?:màu|tông|nền)\b/iu', $raw) === 1
                || preg_match('/\b(doi\s+(?:mau|nen|tong)|tong\s+mau)\b/i', $ascii) === 1
            ));

        $removeCharacter = (bool) ($explicitOverrides['remove_character'] ?? false)
            || preg_match('/\b(bo|khong|ko|xoa)\s+(?:nhan\s+vat|mascot|linh\s+vat|con\s+vat|be\s+\w+)\b/i', $ascii) === 1;

        $subjectSwap = isset($explicitOverrides['subject']) ? trim((string) $explicitOverrides['subject']) : null;
        if ($subjectSwap === null && preg_match('/(?:đổi\s+sang|thay\s+bằng|chuyển\s+sang)\s+(?!(?:màu|tông|nền|xanh(?=\s*[,.;\n]|$))\b)([^,.;\n]+)/iu', $raw, $m) === 1) {
            $subjectSwap = trim($m[1]);
        }

        $brandEmphasis = isset($explicitOverrides['brand_text']) ? trim((string) $explicitOverrides['brand_text']) : null;
        if ($brandEmphasis === null && preg_match('/(?:tên|chữ)\s+([^\s,.;]+(?:\s+[^\s,.;]+)?)\s+(?:lớn\s+hơn|to\s+hơn|nổi\s+bật)/iu', $raw, $m) === 1) {
            $brandEmphasis = trim($m[1]);
        }

        return [
            'color_overridden'  => $colorOverride,
            'remove_character'  => $removeCharacter,
            'subject_swap'      => $subjectSwap,
            'brand_emphasis'    => $brandEmphasis,
            'explicit_keys'     => array_keys($explicitOverrides),
        ];
    }

    /** CHỨC NĂNG: Dò nhóm giữ lại. INPUT: Câu ASCII. OUTPUT: Danh sách nhóm. */
    private function detectKeptSections(string $ascii): array
    {
        $kept = [];
        if (str_contains($ascii, 'kieu chu') || str_contains($ascii, 'font') || str_contains($ascii, 'typography')) {
            $kept[] = 'typography';
        }
        if (str_contains($ascii, 'net ve') || str_contains($ascii, 'minh hoa') || str_contains($ascii, 'phong cach ve')) {
            $kept[] = 'illustration';
        }
        if (str_contains($ascii, 'bo cuc') || str_contains($ascii, 'layout')) {
            $kept[] = 'composition';
        }
        if (str_contains($ascii, 'hoa tiet') || str_contains($ascii, 'khung vien')) {
            $kept[] = 'decoration';
        }

        return $kept;
    }

    /**
     * CHỨC NĂNG: Đọc kích thước. INPUT: Brief và hồ sơ in. OUTPUT: Kích thước mm hoặc null.
     * @param  array<string, mixed>  $printProfile
     * @return array{width_mm: float, height_mm: float}|null
     */
    private function detectDimensionsMm(string $ascii, array $printProfile): ?array
    {
        if (is_numeric($printProfile['width_mm'] ?? null) && is_numeric($printProfile['height_mm'] ?? null)) {
            return ['width_mm' => (float) $printProfile['width_mm'], 'height_mm' => (float) $printProfile['height_mm']];
        }
        if (preg_match('/(\d+(?:[.,]\d+)?)\s*[x\*]\s*(\d+(?:[.,]\d+)?)\s*(cm|mm)\b/i', $ascii, $m) === 1) {
            $w = (float) str_replace(',', '.', $m[1]);
            $h = (float) str_replace(',', '.', $m[2]);
            $factor = strtolower($m[3]) === 'cm' ? 10.0 : 1.0;

            return ['width_mm' => round($w * $factor, 2), 'height_mm' => round($h * $factor, 2)];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $explicitOverrides
     * CHỨC NĂNG: Kiểm tra mâu thuẫn. INPUT: Brief, ghi đè và hồ sơ in. OUTPUT: Xung đột và câu hỏi chặn.
     * @param  array<string, mixed>  $printProfile
     * @return array{0: list<array<string, mixed>>, 1: list<string>}
     */
    private function detectConflicts(string $ascii, array $explicitOverrides, array $printProfile, VisualColorIntentDto $intent): array
    {
        $conflicts = [];
        $questions = [];

        $wantsMinimal = preg_match('/\b(toi\s+gian|khong\s+hoa\s+tiet|it\s+chi\s+tiet)\b/i', $ascii) === 1;
        $wantsOrnate = preg_match('/\b(nhieu\s+hoa\s+tiet|cau\s+ky|hoa\s+van\s+day|ruc\s+ro\s+hoa\s+tiet)\b/i', $ascii) === 1;
        if ($wantsMinimal && $wantsOrnate) {
            $conflicts[] = ['code' => 'ornament_density_conflict', 'message' => 'Yêu cầu vừa tối giản/không họa tiết vừa nhiều họa tiết cầu kỳ.'];
            $questions[] = 'Anh/chị muốn ưu tiên phong cách tối giản thoáng mắt hay nhiều họa tiết trang trí nổi bật hơn ạ?';
        }

        $wantsMono = preg_match('/\b(1\s*mau|mot\s+mau|don\s+sac)\b/i', $ascii) === 1
            || (is_numeric($printProfile['max_colors'] ?? null) && (int) $printProfile['max_colors'] === 1);
        $wantsMulti = preg_match('/\b(nhieu\s+mau|gradient|chuyen\s+sac|sac\s+so|full\s+mau)\b/i', $ascii) === 1;
        if ($wantsMono && $wantsMulti) {
            $conflicts[] = ['code' => 'color_count_conflict', 'message' => 'Xung đột giữa in 1 màu đơn sắc và phối nhiều màu/gradient.'];
            $questions[] = 'Đơn này mình chốt in 1 màu đơn sắc (tiết kiệm/in lụa) hay in nhiều màu chuyển sắc ạ?';
        }

        $wantsDarkBg = preg_match('/\b(nen\s+den|nen\s+toi)\b/i', $ascii) === 1;
        $wantsLightBg = preg_match('/\b(nen\s+trang|nen\s+be|nen\s+sang|nen\s+kem)\b/i', $ascii) === 1;
        if ($intent->source !== 'staff' && ! $intent->avoid && $wantsDarkBg && $wantsLightBg) {
            $conflicts[] = ['code' => 'background_luminance_conflict', 'message' => 'Yêu cầu đồng thời cả nền tối/đen và nền sáng/trắng/be.'];
            $questions[] = 'Anh/chị muốn chốt nền sáng (trắng/be) hay nền tối (đen) cho bản thiết kế chính ạ?';
        }

        if (is_array($explicitOverrides['decoration'] ?? null)) {
            $motifConflicts = VisualStyleDnaAdapter::detectDecorationConflicts($explicitOverrides['decoration']);
            if ($motifConflicts !== []) {
                $conflicts[] = ['code' => 'decoration_motif_conflict', 'message' => 'Họa tiết vừa bắt buộc vừa loại trừ: ' . implode(', ', $motifConflicts)];
                $questions[] = 'Các họa tiết (' . implode(', ', $motifConflicts) . ') anh/chị muốn giữ lại hay loại bỏ hẳn ạ?';
            }
        }

        return [$conflicts, $questions];
    }
}
