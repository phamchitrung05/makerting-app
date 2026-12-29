<?php

namespace Modules\VisualStyle\Services\Matching;

use Illuminate\Support\Facades\Schema;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Models\VisualReference;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Gợi ý các chất liệu thành phần đã giải mã 8 DNA trong
 * Kho Chất liệu (`matched_ingredients`) khi Agent Thiết kế gọi `visual_style.search`.
 * =====================================================================
 *
 * Giúp `visual_style.art_director` tự động mượn thêm Kiểu chữ (`typography`),
 * Khung bố cục (`composition`), Chất liệu nền (`environment`) hoặc Họa tiết
 * hoa lá (`decoration`) từ Kho Pinterest / Kho nội bộ đưa vào `dna_sources`
 * của `visual_style.resolve_mix`.
 */
class VisualIngredientMatcherService
{
    /** @var array<string, string> Ánh xạ ngăn chất liệu thành phần -> nhóm DNA trong `dna_sources`. */
    private const CATEGORY_TO_DNA_SECTION = [
        'typography'         => 'typography',
        'layout_frame'       => 'composition',
        'background_texture' => 'environment',
        'decoration_motif'   => 'decoration',
    ];

    /**
     * @param  array<string, mixed>  $parsedBrief
     * @return list<array<string, mixed>>
     */
    public function matchForBrief(?string $queryText, array $parsedBrief = [], int $limit = 4): array
    {
        $cleanQuery = trim((string) ($queryText ?? ''));
        if ($cleanQuery === '' || ! Schema::hasTable('visual_references') || ! Schema::hasColumn('visual_references', 'ingredient_category')) {
            return [];
        }

        $tokens = $this->extractQueryTokens($cleanQuery, $parsedBrief);
        if ($tokens === []) {
            return [];
        }

        $candidates = VisualReference::query()
            ->where('status', '!=', VisualReference::STATUS_REVOKED)
            ->where('usage_scope', VisualReferenceUsageScope::LibraryShared->value)
            ->whereIn('ingredient_category', array_keys(self::CATEGORY_TO_DNA_SECTION))
            ->whereHas('latestAnalysis')
            ->with('latestAnalysis')
            ->latest('id')
            ->limit(120)
            ->get();

        if ($candidates->isEmpty()) {
            return [];
        }

        $scored = [];
        foreach ($candidates as $ref) {
            $analysis = $ref->latestAnalysis;
            if ($analysis === null || $analysis->is_stale || ! is_array($analysis->raw_dna_json)) {
                continue;
            }

            $haystack = $this->buildSearchableHaystack($ref, $analysis->raw_dna_json);
            $hits = 0;
            $matchedTokens = [];
            foreach ($tokens as $tok) {
                if (str_contains($haystack, $tok)) {
                    $hits++;
                    $matchedTokens[] = $tok;
                }
            }

            if ($hits === 0) {
                continue;
            }

            $score = round(min(1.0, $hits / max(2, min(5, count($tokens)))), 3);
            if ($score < 0.25) {
                continue;
            }

            $cat = (string) $ref->ingredient_category;
            $section = self::CATEGORY_TO_DNA_SECTION[$cat] ?? 'decoration';

            $scored[] = [
                'reference_id'            => (int) $ref->id,
                'dna_source_token'        => "ref:{$ref->id}",
                'ingredient_category'     => $cat,
                'category_label'          => VisualIngredientCategory::tryFrom($cat)?->label() ?? $cat,
                'recommended_dna_section' => $section,
                'title'                   => $ref->title ?: ("Chất liệu #{$ref->id}"),
                'score'                   => $score,
                'matched_keywords'        => array_slice(array_values(array_unique($matchedTokens)), 0, 5),
                'section_preview'         => is_array($analysis->raw_dna_json[$section] ?? null)
                    ? $analysis->raw_dna_json[$section]
                    : [],
            ];
        }

        usort($scored, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        // Mỗi nhóm DNA lấy tối đa 1 chất liệu điểm cao nhất để Agent dễ ghép `dna_sources`
        $bestPerSection = [];
        foreach ($scored as $item) {
            $sec = $item['recommended_dna_section'];
            if (! isset($bestPerSection[$sec])) {
                $bestPerSection[$sec] = $item;
            }
            if (count($bestPerSection) >= max(1, $limit)) {
                break;
            }
        }

        return array_values($bestPerSection);
    }

    /**
     * @param  array<string, mixed>  $parsedBrief
     * @return list<string>
     */
    private function extractQueryTokens(string $queryText, array $parsedBrief): array
    {
        $stopWords = [
            'như', 'của', 'cho', 'với', 'làm', 'mẫu', 'ảnh', 'tem', 'nhãn', 'đổi', 'sang',
            'thêm', 'kiểu', 'theo', 'khổ', 'này', 'cần', 'giúp', 'mình', 'em', 'anh', 'chị',
        ];

        $low = mb_strtolower($queryText, 'UTF-8');
        $words = preg_split('/[^\p{L}\p{N}_]+/u', $low) ?: [];
        $tokens = [];

        foreach ($words as $w) {
            $w = trim($w);
            if (mb_strlen($w, 'UTF-8') >= 3 && ! in_array($w, $stopWords, true) && ! is_numeric($w)) {
                $tokens[] = $w;
            }
        }

        $signals = is_array($parsedBrief['dna_signals'] ?? null) ? $parsedBrief['dna_signals'] : [];
        foreach ($signals as $group) {
            if (! is_array($group)) {
                continue;
            }
            foreach ($group as $val) {
                if (is_string($val) && trim($val) !== '') {
                    $tokens[] = mb_strtolower(trim($val), 'UTF-8');
                } elseif (is_array($val)) {
                    foreach ($val as $sub) {
                        if (is_string($sub) && trim($sub) !== '') {
                            $tokens[] = mb_strtolower(trim($sub), 'UTF-8');
                        }
                    }
                }
            }
        }

        return array_values(array_unique($tokens));
    }

    /** @param array<string, mixed> $rawDna */
    private function buildSearchableHaystack(VisualReference $ref, array $rawDna): string
    {
        $parts = [
            (string) ($ref->title ?? ''),
            is_array($ref->tags_json) ? implode(' ', array_map('strval', $ref->tags_json)) : '',
            (string) ($rawDna['style_summary'] ?? ''),
            json_encode([
                $rawDna['typography'] ?? [],
                $rawDna['composition'] ?? [],
                $rawDna['environment'] ?? [],
                $rawDna['decoration'] ?? [],
            ], JSON_UNESCAPED_UNICODE) ?: '',
        ];

        return mb_strtolower(implode(' ', $parts), 'UTF-8');
    }
}
