<?php

namespace Modules\VisualStyle\Services\Matching;

use Illuminate\Support\Str;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Services\Embedding\VisualContentScrubber;
use Normalizer;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ chấm điểm 3 kênh (`vector`, `keyword`, `color`),
 * hợp nhất RRF trong từng ngăn (`k = 60`), khử trùng `duplicate_family_key`,
 * cộng điểm ưu tiên gu (`taste_boost`) và gột sạch thông tin khách cũ
 * cho Kho Chất liệu (`VisualIngredientScorer`).
 * =====================================================================
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Ảnh và tín hiệu → điểm, thứ hạng và từ khóa khớp.
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nạp `VisualBriefSignalParser` và `VisualContentScrubber`.
 * - extractQueryTokens(): tách từ khóa truy vấn & tín hiệu DNA (giữ stopword chuẩn).
 * - resolveTargetPaletteLab(): rút bảng màu mục tiêu từ brief đã phân tích.
 * - scoreKeyword(): khớp theo ranh giới từ, chỉ ngăn bảng màu được tra thêm nhãn màu tiếng Việt.
 * - rankSectionCandidates(): hợp nhất điểm RRF theo ngăn, cộng `taste_boost`, khử trùng họ ảnh.
 * - formatCandidateItem() / buildChannelRanks() / resolveTasteBoost() / collectExclusionTerms() /
 *   buildHaystacks() / collectDnaLeafValues() / normalizeWordSequence() / normalizeUnicode().
 * =====================================================================
 */
class VisualIngredientScorer
{
    /** @var list<string> Danh sách từ dừng tiếng Việt cho truy vấn tìm chất liệu. */
    private const STOP_WORDS = [
        'như', 'của', 'cho', 'với', 'làm', 'mẫu', 'ảnh', 'tem', 'nhãn', 'đổi', 'sang',
        'thêm', 'kiểu', 'theo', 'khổ', 'này', 'cần', 'giúp', 'mình', 'em', 'anh', 'chị',
    ];

    /** @var list<string> Bốn nhóm DNA thành phần dùng để trích giá trị văn bản cho kênh từ khóa. */
    private const SEARCHABLE_DNA_SECTIONS = ['typography', 'composition', 'environment', 'decoration'];

    /** @var list<string> Các khóa DNA không đưa giá trị vào văn bản khớp từ khóa. */
    private const IGNORED_DNA_VALUE_KEYS = ['excluded_motifs', 'content_exclusions', 'palette_hex'];
    private readonly VisualContentScrubber $scrubber;

    /** CHỨC NĂNG: Khởi tạo bộ chấm điểm chất liệu với parser tín hiệu và bộ lọc PII. */
    public function __construct(
        private readonly VisualBriefSignalParser $parser,
        ?VisualContentScrubber $scrubber = null,
    ) {
        $this->scrubber = $scrubber ?? new VisualContentScrubber();
    }

    /** @param array<string, mixed> $parsedBrief @return list<string> Tách từ khóa từ truy vấn & `dna_signals`. */
    public function extractQueryTokens(string $queryText, array $parsedBrief = []): array
    {
        $low = mb_strtolower($this->normalizeUnicode($queryText), 'UTF-8');
        $words = preg_split('/[^\p{L}\p{N}_]+/u', $low) ?: [];
        $tokens = [];

        foreach ($words as $w) {
            $w = trim($w);
            if (mb_strlen($w, 'UTF-8') >= 3 && ! in_array($w, self::STOP_WORDS, true) && ! is_numeric($w)) {
                $tokens[] = $w;
            }
        }

        foreach ((array) ($parsedBrief['dna_signals'] ?? []) as $group) {
            if (! is_array($group)) {
                continue;
            }
            foreach ($group as $val) {
                foreach ((is_array($val) ? $val : [$val]) as $item) {
                    if (is_string($item) && trim($item) !== '') {
                        $tokens[] = mb_strtolower(trim($this->normalizeUnicode($item)), 'UTF-8');
                    }
                }
            }
        }

        return array_values(array_unique($tokens));
    }

    /** @param array<string, mixed> $parsedBrief @return list<mixed> Rút bảng màu mục tiêu từ brief. */
    public function resolveTargetPaletteLab(array $parsedBrief): array
    {
        if (is_array($parsedBrief['target_palette_lab'] ?? null) && $parsedBrief['target_palette_lab'] !== []) {
            return array_values($parsedBrief['target_palette_lab']);
        }
        if (is_array($parsedBrief['target_colors_hex'] ?? null) && $parsedBrief['target_colors_hex'] !== []) {
            return array_values($parsedBrief['target_colors_hex']);
        }

        return [];
    }

    /** @param list<string> $queryTokens @return array{score: float, matched_keywords: list<string>} Chấm khớp từ khóa theo ranh giới từ (có dấu & không dấu, bỏ khóa JSON). */
    public function scoreKeyword(VisualReference $ref, VisualReferenceAnalysis $analysis, array $queryTokens, bool $accentedQuery = false): array
    {
        if ($queryTokens === []) {
            return ['score' => 0.0, 'matched_keywords' => []];
        }

        $rawDna = is_array($analysis->raw_dna_json) ? $analysis->raw_dna_json : [];
        $excludedTerms = $this->collectExclusionTerms($rawDna, $analysis);
        // Brief có dấu thì so đúng dấu ("chữ" không khớp "chủ"); phần chữ gốc không dấu vẫn được so không dấu.
        $accentedQuery = $accentedQuery || preg_match('/[^\x00-\x7F]/', implode(' ', $queryTokens)) === 1;
        [$exactHaystack, $foldedHaystack] = $this->buildHaystacks($ref, $rawDna, $excludedTerms, $accentedQuery);

        $hits = 0;
        $matchedTokens = [];
        foreach ($queryTokens as $tok) {
            $exactTok = $this->normalizeWordSequence($tok, false);
            $foldedTok = $this->normalizeWordSequence($tok);
            if (($exactTok !== '' && str_contains($exactHaystack, " {$exactTok} ")) || ($foldedTok !== '' && str_contains($foldedHaystack, " {$foldedTok} "))) {
                $hits++;
                $matchedTokens[] = $tok;
            }
        }
        if ($hits === 0) {
            return ['score' => 0.0, 'matched_keywords' => []];
        }

        return [
            'score'            => round(min(1.0, $hits / max(2, min(5, count($queryTokens)))), 4),
            'matched_keywords' => array_slice(array_values(array_unique($matchedTokens)), 0, 5),
        ];
    }

    /**
     * CHỨC NĂNG: Chấm điểm 3 kênh, xếp hạng RRF trong một ngăn, cộng `taste_boost` và khử trùng họ ảnh.
     * INPUT : $category, $dnaSection, $references, $analysesByRefId, $vectorScores, $queryTokens,
     *         $targetPaletteLab, $vectorActive, $tasteBoostByRefId, $limit, $accentedQuery (câu gốc có dấu).
     * OUTPUT: list<array<string, mixed>>. SIDE EFFECT: không.
     *
     * @param  array<int, VisualReference>  $references
     * @param  array<int, VisualReferenceAnalysis>  $analysesByRefId
     * @param  array<int, float>  $vectorScores
     * @param  list<string>  $queryTokens
     * @param  list<mixed>  $targetPaletteLab
     * @param  array<int|string, mixed>  $tasteBoostByRefId
     * @return list<array<string, mixed>>
     */
    public function rankSectionCandidates(
        string $category,
        string $dnaSection,
        array $references,
        array $analysesByRefId,
        array $vectorScores,
        array $queryTokens,
        array $targetPaletteLab,
        bool $vectorActive,
        array $tasteBoostByRefId,
        int $limit,
        bool $accentedQuery = false,
    ): array {
        if ($references === [] || $limit <= 0) {
            return [];
        }

        $rrfK = max(1, (int) config('visualstyle.matching.ingredients.rrf_k', 60));
        $minVec = (float) config('visualstyle.matching.ingredients.min_vector_score', 0.55);
        $minKw = (float) config('visualstyle.matching.ingredients.min_keyword_score', 0.25);
        $maxBoost = max(0.0, (float) config('visualstyle.matching.ingredients.max_taste_boost', 0.15));
        $weights = (array) config('visualstyle.matching.ingredients.weights', ['vector' => 3.0, 'keyword' => 2.0, 'color' => 1.0]);

        $kwActive = $queryTokens !== [];
        $colorActive = $targetPaletteLab !== [];
        $activeChannels = array_values(array_filter([
            $vectorActive ? 'vector' : null,
            $kwActive ? 'keyword' : null,
            $colorActive ? 'color' : null,
        ]));
        if ($activeChannels === []) {
            return [];
        }

        $qualified = [];
        $eligibleScores = ['vector' => [], 'keyword' => [], 'color' => []];

        foreach ($references as $ref) {
            $rid = (int) $ref->id;
            $analysis = $analysesByRefId[$rid] ?? null;
            if (
                $ref->status === VisualReference::STATUS_REVOKED
                || $ref->usage_scope !== VisualReferenceUsageScope::LibraryShared->value
                || (string) $ref->ingredient_category !== $category
                || ! $analysis instanceof VisualReferenceAnalysis
                || $analysis->is_stale
                || ! is_array($analysis->raw_dna_json)
                || $analysis->raw_dna_json === []
            ) {
                continue;
            }

            $vecScore = $vectorActive ? round(max(0.0, min(1.0, (float) ($vectorScores[$rid] ?? 0.0))), 4) : 0.0;
            $kwRes = $kwActive ? $this->scoreKeyword($ref, $analysis, $queryTokens, $accentedQuery) : ['score' => 0.0, 'matched_keywords' => []];
            $passesVec = $vectorActive && $vecScore >= $minVec;
            $passesKw = $kwActive && $kwRes['score'] >= $minKw;
            if (! $passesVec && ! $passesKw) {
                continue;
            }

            $colorScore = ($colorActive && is_array($ref->python_metrics_json['palette'] ?? null) && $ref->python_metrics_json['palette'] !== [])
                ? round($this->parser->paletteSimilarity($targetPaletteLab, $ref->python_metrics_json['palette']), 4)
                : 0.0;

            if ($passesVec) {
                $eligibleScores['vector'][$rid] = $vecScore;
            }
            if ($passesKw) {
                $eligibleScores['keyword'][$rid] = $kwRes['score'];
            }
            if ($colorActive && $colorScore > 0.0) {
                $eligibleScores['color'][$rid] = $colorScore;
            }

            $qualified[$rid] = [
                'ref'              => $ref,
                'analysis'         => $analysis,
                'matched_keywords' => $kwRes['matched_keywords'],
                'channel_scores'   => ['vector' => $vecScore, 'keyword' => $kwRes['score'], 'color' => $colorScore],
            ];
        }
        if ($qualified === []) {
            return [];
        }

        $maxPossibleRrf = 0.0;
        $ranks = [];
        foreach ($activeChannels as $ch) {
            $w = (float) ($weights[$ch] ?? 0.0);
            if ($w > 0.0) {
                $maxPossibleRrf += $w / ($rrfK + 1);
                $ranks[$ch] = $this->buildChannelRanks($eligibleScores[$ch] ?? []);
            }
        }
        if ($maxPossibleRrf <= 0.0) {
            return [];
        }

        $catLabel = VisualIngredientCategory::tryFrom($category)?->label() ?? $category;
        $scoredItems = [];
        foreach ($qualified as $rid => $entry) {
            $rrf = 0.0;
            foreach ($activeChannels as $ch) {
                $w = (float) ($weights[$ch] ?? 0.0);
                if ($w > 0.0 && isset($ranks[$ch][$rid])) {
                    $rrf += $w / ($rrfK + $ranks[$ch][$rid]);
                }
            }
            if ($rrf <= 0.0) {
                continue;
            }

            $tasteBoost = $this->resolveTasteBoost($rid, $tasteBoostByRefId, $maxBoost);
            $rankScore = round(min(1.0, $rrf / $maxPossibleRrf) + $tasteBoost, 4);
            // Xếp hạng theo điểm chưa kẹp trần, nếu không gu khách sẽ mất tác dụng khi nhiều mẫu cùng đạt 1.0.
            $scoredItems[] = ['_rank_score' => $rankScore]
                + $this->formatCandidateItem($entry, $category, $catLabel, $dnaSection, min(1.0, $rankScore), $tasteBoost);
        }

        usort($scoredItems, static fn (array $a, array $b): int => ($b['_rank_score'] <=> $a['_rank_score']) ?: ($b['reference_id'] <=> $a['reference_id']));

        $deduped = [];
        $seenFamilies = [];
        foreach ($scoredItems as $item) {
            $familyKey = (string) $item['_family_key'];
            unset($item['_family_key'], $item['_rank_score']);
            if ($familyKey !== '') {
                if (isset($seenFamilies[$familyKey])) {
                    continue;
                }
                $seenFamilies[$familyKey] = true;
            }
            $deduped[] = $item;
            if (count($deduped) >= $limit) {
                break;
            }
        }

        return $deduped;
    }

    /** @param array<string, mixed> $entry @return array<string, mixed> Đóng gói phần tử ứng viên & gột sạch `title`, `search_description`, `section_preview`. */
    private function formatCandidateItem(array $entry, string $category, string $categoryLabel, string $dnaSection, float $finalScore, float $tasteBoost): array
    {
        /** @var VisualReference $ref */
        $ref = $entry['ref'];
        /** @var VisualReferenceAnalysis $analysis */
        $analysis = $entry['analysis'];
        $rid = (int) $ref->id;
        $rawDna = is_array($analysis->raw_dna_json) ? $analysis->raw_dna_json : [];
        $excludedTerms = $this->collectExclusionTerms($rawDna, $analysis);

        $cleanTitle = $this->scrubber->scrub((string) ($ref->title ?? ''), $excludedTerms);
        $cleanDesc = $this->scrubber->scrub((string) ($ref->search_description ?? ''), $excludedTerms);
        $preview = is_array($rawDna[$dnaSection] ?? null) ? $rawDna[$dnaSection] : [];
        array_walk_recursive($preview, function (mixed &$value) use ($excludedTerms): void {
            $value = is_string($value) ? $this->scrubber->scrub($value, $excludedTerms) : $value;
        });

        return [
            '_family_key'             => trim((string) ($ref->duplicate_family_key ?? '')),
            'reference_id'            => $rid,
            'dna_source_token'        => "ref:{$rid}",
            'ingredient_category'     => $category,
            'category_label'          => $categoryLabel,
            'recommended_dna_section' => $dnaSection,
            'title'                   => $cleanTitle !== '' ? $cleanTitle : ("Chất liệu #{$rid}"),
            'search_description'      => $cleanDesc,
            'score'                   => $finalScore,
            'taste_boost'             => $tasteBoost,
            'channel_scores'          => $entry['channel_scores'],
            'matched_keywords'        => $entry['matched_keywords'],
            'section_preview'         => $preview,
        ];
    }

    /** @param array<int, float> $scoresByRefId @return array<int, int> Xếp hạng cạnh tranh trong 1 kênh (cùng điểm cùng hạng). */
    private function buildChannelRanks(array $scoresByRefId): array
    {
        if ($scoresByRefId === []) {
            return [];
        }
        $ids = array_keys($scoresByRefId);
        usort($ids, static fn (int $a, int $b): int => ($scoresByRefId[$b] <=> $scoresByRefId[$a]) ?: ($b <=> $a));

        $ranks = [];
        $prevScore = null;
        $currentRank = 1;
        foreach ($ids as $index => $rid) {
            if ($prevScore === null || abs($scoresByRefId[$rid] - $prevScore) > 1e-9) {
                $currentRank = $index + 1;
                $prevScore = $scoresByRefId[$rid];
            }
            $ranks[$rid] = $currentRank;
        }

        return $ranks;
    }

    /** @param array<int|string, mixed> $tasteBoostByRefId Đọc và kẹp `taste_boost` trong `[0, $maxBoost]`, bỏ qua giá trị không phải số. */
    private function resolveTasteBoost(int $refId, array $tasteBoostByRefId, float $maxBoost): float
    {
        $raw = $tasteBoostByRefId[$refId] ?? null;
        if ($raw === null || is_bool($raw) || (! is_int($raw) && ! is_float($raw) && ! is_numeric($raw))) {
            return 0.0;
        }
        $val = (float) $raw;
        if (is_nan($val) || $val <= 0.0) {
            return 0.0;
        }

        return $val === INF ? round($maxBoost, 4) : round(min($maxBoost, $val), 4);
    }

    /** @param array<string, mixed> $rawDna @return list<string> Gom cụm loại trừ từ `raw_dna_json` và `content_exclusions_json`. */
    private function collectExclusionTerms(array $rawDna, VisualReferenceAnalysis $analysis): array
    {
        $sources = [$rawDna['content_exclusions'] ?? null];
        if (is_array($analysis->content_exclusions_json)) {
            $sources[] = array_is_list($analysis->content_exclusions_json)
                ? ['brand_names' => $analysis->content_exclusions_json]
                : $analysis->content_exclusions_json;
        }

        return $this->scrubber->collectTerms(...$sources);
    }

    /** @param array<string, mixed> $rawDna @param list<string> $excludedTerms @return array{0: string, 1: string} Chuỗi tìm kiếm sạch PII: [giữ dấu, bỏ dấu]; `$foldPlainOnly` = chỉ bỏ dấu cho phần vốn viết không dấu. */
    private function buildHaystacks(VisualReference $ref, array $rawDna, array $excludedTerms, bool $foldPlainOnly): array
    {
        $parts = [
            $this->scrubber->scrub((string) ($ref->title ?? ''), $excludedTerms),
            $this->scrubber->scrub((string) ($ref->search_description ?? ''), $excludedTerms),
            $this->scrubber->scrub((string) ($rawDna['style_summary'] ?? ''), $excludedTerms),
        ];
        foreach ((is_array($ref->tags_json) ? $ref->tags_json : []) as $tag) {
            if (is_scalar($tag)) {
                $parts[] = $this->scrubber->scrub((string) $tag, $excludedTerms);
            }
        }
        if ($ref->ingredient_category === VisualIngredientCategory::ColorPalette->value) {
            $parts[] = $this->scrubber->scrub(VisualPaletteKeywords::labels($rawDna), $excludedTerms);
        }
        foreach (self::SEARCHABLE_DNA_SECTIONS as $section) {
            if (isset($rawDna[$section])) {
                foreach ($this->collectDnaLeafValues($rawDna[$section]) as $leafVal) {
                    $parts[] = $this->scrubber->scrub($leafVal, $excludedTerms);
                }
            }
        }

        $foldParts = $foldPlainOnly
            ? array_filter($parts, static fn (string $p): bool => preg_match('/[^\x00-\x7F]/', $p) !== 1)
            : $parts;

        return [
            ' ' . $this->normalizeWordSequence(implode(' ', $parts), false) . ' ',
            ' ' . $this->normalizeWordSequence(implode(' ', $foldParts)) . ' ',
        ];
    }

    /** @return list<string> Trích đệ quy chỉ giá trị chuỗi lá từ DNA (bỏ tên khóa JSON, số, boolean, HEX). */
    private function collectDnaLeafValues(mixed $node, ?string $currentKey = null): array
    {
        if ($currentKey !== null && in_array($currentKey, self::IGNORED_DNA_VALUE_KEYS, true)) {
            return [];
        }
        if (is_string($node)) {
            $trimmed = trim($node);

            return ($trimmed === '' || str_starts_with($trimmed, '#')) ? [] : [str_replace('_', ' ', $trimmed)];
        }
        if (is_array($node)) {
            $values = [];
            foreach ($node as $key => $child) {
                foreach ($this->collectDnaLeafValues($child, is_string($key) ? $key : null) as $val) {
                    $values[] = $val;
                }
            }

            return $values;
        }

        return [];
    }

    /** CHỨC NĂNG: Chuẩn hóa chuỗi về chữ thường (bỏ dấu khi `$fold`), tách `_` và gom khoảng trắng. */
    private function normalizeWordSequence(string $text, bool $fold = true): string
    {
        $lower = mb_strtolower(str_replace('_', ' ', $this->normalizeUnicode($text)), 'UTF-8');
        $words = $fold ? Str::ascii($lower) : $lower;

        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $words) ?? $words);
    }

    /** CHỨC NĂNG: Đưa chuỗi Unicode về chuẩn tổ hợp NFC nếu môi trường có `Normalizer`. */
    private function normalizeUnicode(string $value): string
    {
        if ($value === '' || ! class_exists(Normalizer::class)) {
            return $value;
        }
        $normalized = Normalizer::normalize($value, Normalizer::FORM_C);

        return is_string($normalized) ? $normalized : $value;
    }
}
