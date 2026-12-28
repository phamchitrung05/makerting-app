<?php

namespace Modules\Customer\Services;

use Illuminate\Support\Str;
use Modules\Core\Contracts\CustomerFuzzyMatcherContract;
use Modules\Customer\Models\Customer;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ khớp mờ tên & SĐT khách hàng tiếng Việt đa tầng
 * (`CustomerFuzzyMatcherService`) — implement `CustomerFuzzyMatcherContract`.
 * =====================================================================
 *
 * Giải quyết bài toán khớp tên khách hàng tiếng Việt thực tế mà SQL `LIKE`
 * bỏ sót (vd: `BAPHOUSE` vs `BẮP HOUSE - FB HƯƠNG GIANG`, `Ganh Che` vs
 * `Gánh Chè`, `Bap Housse` lỗi chính tả, viết liền không dấu, đảo thứ tự từ):
 * 1. Chuẩn hóa 2 lớp: bỏ dấu tiếng Việt (`fold`) & bỏ toàn bộ khoảng trắng/ký tự (`compact`).
 * 2. Tách phân đoạn theo `-`, `/`, `|`, `(...)` để nhận diện chính xác tên quán chính.
 * 3. Chấm điểm kết hợp (`0.0..1.0`): khớp SĐT → khớp compact exact → khớp compact contains
 *    → khớp token mờ (Levenshtein) → trigram Jaccard & tỉ lệ Levenshtein.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - findBestMatches(): tìm Top N khách hàng gần giống nhất.
 * - findPossibleDuplicates(): phát hiện ứng viên trùng khi chuẩn bị tạo khách mới.
 * - scoreCandidate(): chấm điểm 1 khách hàng ứng viên so với truy vấn.
 * - normalizeFold() / normalizeCompact() / normalizePhone() / extractSegments(): chuẩn hóa chuỗi.
 * =====================================================================
 */
class CustomerFuzzyMatcherService implements CustomerFuzzyMatcherContract
{
    private const MAX_SCAN_ROWS = 15000;

    /** Các từ đệm hay xuất hiện trong tên khách CRM nhưng ít giá trị phân biệt. */
    private const FILLER_TOKENS = [
        'fb', 'facebook', 'zl', 'zalo', 'khach', 'kh', 'anh', 'chi', 'em', 'co', 'chu', 'shop', 'quan', 'tiem',
    ];

    public function findBestMatches(
        string $keyword,
        ?string $phone = null,
        int $limit = 5,
        float $minScore = 0.55,
        ?bool $activeOnly = true,
    ): array {
        $cleanKeyword = trim($keyword);
        $cleanPhone = $this->normalizePhone($phone);

        // Nếu keyword thực chất là SĐT (hoặc chứa >= 6 chữ số), trích thêm để khớp SĐT.
        if ($cleanPhone === '' && preg_match('/\d{6,}/', preg_replace('/[\s.\-()+]/', '', $cleanKeyword) ?? '') === 1) {
            $cleanPhone = $this->normalizePhone($cleanKeyword);
        }

        $qFold = $this->normalizeFold($cleanKeyword);
        $qCompact = $this->normalizeCompact($qFold);
        $qTokens = $this->meaningfulTokens($qFold);

        if ($qCompact === '' && $cleanPhone === '') {
            return [];
        }

        // Tránh khớp nhiễu với chuỗi quá ngắn (1-2 ký tự) khi không có SĐT.
        if (strlen($qCompact) < 3 && $cleanPhone === '') {
            return [];
        }

        $query = Customer::query()
            ->select(['id', 'name', 'brand_name', 'phone', 'address', 'is_active'])
            ->orderByDesc('id')
            ->limit(self::MAX_SCAN_ROWS);

        if ($activeOnly !== null) {
            $query->where('is_active', $activeOnly);
        }

        $customers = $query->get();
        $scored = [];

        foreach ($customers as $customer) {
            $eval = $this->scoreCandidate($customer, $qFold, $qCompact, $qTokens, $cleanPhone);
            if ($eval === null || $eval['score'] < $minScore) {
                continue;
            }

            $scored[] = [
                'customer_id'   => (int) $customer->id,
                'name'          => (string) $customer->name,
                'brand_name'    => $customer->brand_name !== null ? (string) $customer->brand_name : null,
                'phone'         => $customer->phone !== null ? (string) $customer->phone : null,
                'address'       => $customer->address !== null ? (string) $customer->address : null,
                'is_active'     => (bool) $customer->is_active,
                'score'         => round($eval['score'], 4),
                'score_percent' => (int) round($eval['score'] * 100),
                'match_reason'  => $eval['reason'],
            ];
        }

        usort($scored, static function (array $a, array $b): int {
            $cmp = $b['score'] <=> $a['score'];
            if ($cmp !== 0) {
                return $cmp;
            }
            if ($a['is_active'] !== $b['is_active']) {
                return $b['is_active'] <=> $a['is_active'];
            }

            return $b['customer_id'] <=> $a['customer_id'];
        });

        return array_slice($scored, 0, max(1, $limit));
    }

    public function findPossibleDuplicates(
        ?string $name,
        ?string $phone = null,
        int $limit = 5,
        float $minScore = 0.75,
    ): array {
        $rawName = trim((string) ($name ?? ''));
        $rawPhone = trim((string) ($phone ?? ''));

        if ($rawName === '' && $rawPhone === '') {
            return [];
        }

        return $this->findBestMatches(
            keyword: $rawName,
            phone: $rawPhone !== '' ? $rawPhone : null,
            limit: $limit,
            minScore: $minScore,
            activeOnly: null,
        );
    }

    /**
     * Chấm điểm khớp giữa truy vấn và 1 bản ghi `Customer`.
     *
     * @param  list<string>  $qTokens
     * @return array{score: float, reason: string}|null
     */
    protected function scoreCandidate(
        Customer $customer,
        string $qFold,
        string $qCompact,
        array $qTokens,
        string $qPhone,
    ): ?array {
        $bestScore = 0.0;
        $bestReason = '';

        // 1. Khớp số điện thoại chuẩn hóa (tín hiệu mạnh nhất).
        $cPhone = $this->normalizePhone($customer->phone);
        if ($qPhone !== '' && $cPhone !== '') {
            if (strlen($qPhone) >= 9 && $qPhone === $cPhone) {
                return [
                    'score'  => 1.0,
                    'reason' => 'Khớp chính xác số điện thoại',
                ];
            }
            if (strlen($qPhone) >= 6 && (str_ends_with($cPhone, $qPhone) || str_contains($cPhone, $qPhone))) {
                $bestScore = 0.92;
                $bestReason = 'Khớp số điện thoại';
            }
        }

        if ($qCompact === '' || strlen($qCompact) < 3) {
            return $bestScore > 0 ? ['score' => $bestScore, 'reason' => $bestReason] : null;
        }

        $fields = array_filter([
            (string) ($customer->name ?? ''),
            (string) ($customer->brand_name ?? ''),
        ], static fn (string $v): bool => trim($v) !== '');

        if ($fields === []) {
            return $bestScore > 0 ? ['score' => $bestScore, 'reason' => $bestReason] : null;
        }

        // Xây dựng tập chuỗi đối chiếu: toàn bộ tên, brand_name và từng phân đoạn tách theo "-", "/", "(...)"
        $segments = [];
        foreach ($fields as $fieldVal) {
            $segments[] = $fieldVal;
            foreach ($this->extractSegments($fieldVal) as $seg) {
                $segments[] = $seg;
            }
        }
        $segments = array_values(array_unique($segments));

        foreach ($segments as $rawSeg) {
            $sFold = $this->normalizeFold($rawSeg);
            $sCompact = $this->normalizeCompact($sFold);
            if ($sCompact === '') {
                continue;
            }

            // 2. Khớp chính xác chuỗi không dấu viết liền (vd: "baphouse" === "baphouse" từ "BẮP HOUSE").
            if ($qCompact === $sCompact) {
                $score = 0.98;
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $bestReason = sprintf('Khớp chính xác tên không dấu/viết liền với "%s"', trim($rawSeg));
                }
                continue;
            }

            // 3. Khớp chứa không dấu viết liền (vd: "baphouse" ⊂ "baphousefbhuonggiang").
            $minLen = min(strlen($qCompact), strlen($sCompact));
            $maxLen = max(strlen($qCompact), strlen($sCompact));
            if ($minLen >= 4 && (str_contains($sCompact, $qCompact) || str_contains($qCompact, $sCompact))) {
                $coverage = $minLen / max(1, $maxLen);
                // Nếu query nằm trọn trong tên đầy đủ (vd "baphouse" trong "BẮP HOUSE - FB HƯƠNG GIANG") -> vẫn cho điểm cao 0.85..0.95
                $score = str_contains($sCompact, $qCompact)
                    ? (0.85 + 0.10 * $coverage)
                    : (0.78 + 0.14 * $coverage);

                if ($score > $bestScore) {
                    $bestScore = $score;
                    $bestReason = sprintf('Khớp chuỗi không dấu viết liền với "%s"', trim($rawSeg));
                }
            }

            // 4. Khớp độ tương đồng ký tự (trigram Jaccard + Levenshtein) cho lỗi gõ sai chính tả.
            if ($minLen >= 4 && ($maxLen / max(1, $minLen)) <= 2.4) {
                $levRatio = $this->levenshteinRatio($qCompact, $sCompact);
                $triRatio = $this->trigramSimilarity($qCompact, $sCompact);
                $charScore = max($levRatio, ($levRatio * 0.65) + ($triRatio * 0.35));

                if ($charScore >= 0.68 && $charScore > $bestScore) {
                    $bestScore = min(0.93, $charScore);
                    $bestReason = sprintf('Khớp gần đúng chính tả với "%s"', trim($rawSeg));
                }
            }
        }

        // 5. Khớp tập từ có nghĩa (hỗ trợ đảo thứ tự từ hoặc gõ sai 1 ký tự từng từ).
        if ($qTokens !== []) {
            $combinedFold = $this->normalizeFold(implode(' ', $fields));
            $cTokens = $this->meaningfulTokens($combinedFold);

            if ($cTokens !== []) {
                $tokenScore = $this->tokenOverlapScore($qTokens, $cTokens);
                if ($tokenScore > $bestScore) {
                    $bestScore = min(0.92, $tokenScore);
                    $bestReason = 'Khớp theo từ khóa tên/thương hiệu';
                }
            }
        }

        return $bestScore > 0
            ? ['score' => $bestScore, 'reason' => $bestReason]
            : null;
    }

    /**
     * Chuẩn hóa không dấu tiếng Việt, chữ thường, giữ khoảng trắng đơn.
     */
    public function normalizeFold(string $text): string
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return '';
        }

        $ascii = Str::ascii(mb_strtolower($trimmed, 'UTF-8'));
        $cleaned = preg_replace('/[^a-z0-9]+/i', ' ', $ascii) ?? '';

        return trim((string) preg_replace('/\s+/', ' ', $cleaned));
    }

    /**
     * Loại bỏ toàn bộ khoảng trắng và ký tự đặc biệt để bắt tên viết liền (`BAPHOUSE` == `BẮP HOUSE`).
     */
    public function normalizeCompact(string $foldedText): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', strtolower($foldedText));
    }

    /**
     * Chuẩn hóa SĐT Việt Nam chỉ giữ chữ số (`+84...` / `84...` -> `0...`).
     */
    public function normalizePhone(?string $phone): string
    {
        $digits = (string) preg_replace('/\D+/', '', (string) ($phone ?? ''));
        if ($digits === '') {
            return '';
        }

        if (str_starts_with($digits, '84') && strlen($digits) >= 10) {
            return '0' . substr($digits, 2);
        }

        return $digits;
    }

    /**
     * Tách các phân đoạn tên CRM theo dấu phân cách phổ biến (`-`, `/`, `|`, `()`).
     *
     * @return list<string>
     */
    protected function extractSegments(string $text): array
    {
        $parts = preg_split('/[\-–—\/|()]+/u', $text) ?: [];
        $out = [];
        foreach ($parts as $part) {
            $clean = trim($part);
            if ($clean === '') {
                continue;
            }
            $out[] = $clean;
            // Loại bỏ tiền tố hay gặp ở phân đoạn phụ (vd "FB HƯƠNG GIANG" -> "HƯƠNG GIANG")
            $stripped = trim((string) preg_replace('/^(fb|facebook|zl|zalo|khach|shop|quan|tiem)\s+/iu', '', $clean));
            if ($stripped !== '' && $stripped !== $clean) {
                $out[] = $stripped;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * @return list<string>
     */
    protected function meaningfulTokens(string $foldedText): array
    {
        if ($foldedText === '') {
            return [];
        }

        $tokens = array_values(array_filter(
            explode(' ', $foldedText),
            static fn (string $t): bool => strlen($t) >= 2 && ! in_array($t, self::FILLER_TOKENS, true),
        ));

        if ($tokens !== []) {
            return array_values(array_unique($tokens));
        }

        // Fallback nếu toàn bộ là từ đệm (vd "Shop A")
        return array_values(array_unique(array_filter(explode(' ', $foldedText), static fn (string $t): bool => $t !== '')));
    }

    /**
     * @param  list<string>  $qTokens
     * @param  list<string>  $cTokens
     */
    protected function tokenOverlapScore(array $qTokens, array $cTokens): float
    {
        $matchedWeight = 0.0;
        $total = count($qTokens);
        if ($total === 0) {
            return 0.0;
        }

        foreach ($qTokens as $qt) {
            $bestTokenMatch = 0.0;
            foreach ($cTokens as $ct) {
                if ($qt === $ct) {
                    $bestTokenMatch = 1.0;
                    break;
                }
                if (strlen($qt) >= 4 && strlen($ct) >= 4) {
                    $dist = levenshtein($qt, $ct);
                    $maxDist = strlen($qt) >= 7 ? 2 : 1;
                    if ($dist <= $maxDist) {
                        $bestTokenMatch = max($bestTokenMatch, 0.85);
                    }
                }
            }
            $matchedWeight += $bestTokenMatch;
        }

        $recall = $matchedWeight / $total;
        if ($recall < 0.65) {
            return 0.0;
        }

        // Nếu chỉ có 1 từ truy vấn ngắn (vd "bap") khớp 1 từ trong tên dài -> giữ điểm vừa phải để tránh false positive
        if ($total === 1 && count($cTokens) >= 3) {
            return round(0.72 * $recall, 4);
        }

        return round(0.60 + 0.32 * $recall, 4);
    }

    protected function levenshteinRatio(string $a, string $b): float
    {
        if ($a === $b) {
            return 1.0;
        }
        $maxLen = max(strlen($a), strlen($b));
        if ($maxLen === 0 || strlen($a) > 255 || strlen($b) > 255) {
            return 0.0;
        }

        return max(0.0, 1.0 - (levenshtein($a, $b) / $maxLen));
    }

    protected function trigramSimilarity(string $a, string $b): float
    {
        $ga = $this->trigrams($a);
        $gb = $this->trigrams($b);
        if ($ga === [] || $gb === []) {
            return 0.0;
        }

        $inter = count(array_intersect($ga, $gb));
        $union = count(array_unique(array_merge($ga, $gb)));

        return $union > 0 ? ($inter / $union) : 0.0;
    }

    /**
     * @return list<string>
     */
    protected function trigrams(string $text): array
    {
        $padded = '  ' . $text . ' ';
        $len = strlen($padded);
        if ($len < 3) {
            return [];
        }

        $grams = [];
        for ($i = 0; $i <= $len - 3; $i++) {
            $grams[] = substr($padded, $i, 3);
        }

        return array_values(array_unique($grams));
    }
}
