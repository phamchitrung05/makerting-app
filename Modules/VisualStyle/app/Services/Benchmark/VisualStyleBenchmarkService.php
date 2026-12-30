<?php

namespace Modules\VisualStyle\Services\Benchmark;

use Illuminate\Support\Collection;
use Modules\VisualStyle\DTOs\VisualStyleMatchRequestDto;
use Modules\VisualStyle\DTOs\VisualStyleMixRequestDto;
use Modules\VisualStyle\Enums\VisualMatchDecision;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingService;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingTextBuilder;
use Modules\VisualStyle\Services\Matching\VisualBriefSignalParser;
use Modules\VisualStyle\Services\Matching\VisualStyleMatchScorer;
use Modules\VisualStyle\Services\Matching\VisualStyleMatchService;
use Modules\VisualStyle\Services\Mixing\VisualStyleMixResolverService;
use Modules\VisualStyle\Services\VisualPromptPack;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chạy Đánh giá so sánh A / B / C & chấm KPI Giai đoạn 3
 * (Task 3.2) trên cùng kho 30 mẫu và bộ 30 brief kiểm thử độc lập.
 * =====================================================================
 *
 * - **A (5 DNA cũ):** chỉ giữ 5 phân vùng nhiếp ảnh v1, tắt vector & tắt màu CIE Lab.
 * - **B (8 DNA mới):** đủ 8 phân vùng V2, tắt vector & tắt màu CIE Lab Python.
 * - **C (8 DNA + Vector + CIE Lab Python):** chạy đúng `VisualStyleMatchService`
 *   & `VisualStyleMixResolverService` production + kiểm toán 0 vi phạm ràng buộc cứng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - runAbcBenchmark(): chạy các chế độ A/B/C và trả báo cáo KPI chi tiết.
 * - evaluateMode(): chấm toàn bộ 30 brief cho 1 chế độ cụ thể.
 * - matchLegacyOrDnaOnly(): chấm chế độ A (5 DNA) hoặc B (8 DNA không vector/Lab).
 * - stripToLegacyV1Dna(): bóc DNA về đúng 5 phân vùng v1 để so sánh công bằng với A.
 * =====================================================================
 */
class VisualStyleBenchmarkService
{
    public const PILOT_TOP3_TARGET = 80.0;

    /** CHỨC NĂNG: Nhận các dịch vụ phụ thuộc qua DI. */
    public function __construct(
        protected readonly VisualStylePilotDatasetService $datasetService,
        protected readonly VisualBriefSignalParser $parser,
        protected readonly VisualStyleMatchService $matchService,
        protected readonly VisualStyleMixResolverService $mixService,
        protected readonly VisualStyleEmbeddingService $embeddingService,
        protected readonly VisualStyleEmbeddingTextBuilder $textBuilder,
        protected readonly VisualStyleConstraintAuditor $auditor,
    ) {}

    /**
     * CHỨC NĂNG: Chạy đối chứng A / B / C trên toàn bộ 30 brief độc lập & tính KPI.
     *
     * @param  list<string>  $modes
     * @return array<string, mixed>
     */
    public function runAbcBenchmark(
        array $modes = ['A', 'B', 'C'],
        bool $seedCorpusFirst = true,
        bool $syncEmbeddings = true,
    ): array {
        $normalizedModes = array_values(array_unique(array_filter(
            array_map(static fn (string $m): string => strtoupper(trim($m)), $modes),
            static fn (string $m): bool => in_array($m, ['A', 'B', 'C'], true),
        )));
        if ($normalizedModes === []) {
            $normalizedModes = ['A', 'B', 'C'];
        }

        $seedInfo = null;
        if ($seedCorpusFirst) {
            $seedInfo = $this->datasetService->seedCorpus(syncEmbeddings: $syncEmbeddings);
        }

        $briefs = is_array($this->datasetService->loadBriefs()['briefs'] ?? null)
            ? $this->datasetService->loadBriefs()['briefs']
            : [];

        $styles = VisualStyle::query()
            ->active()
            ->with(['slug', 'tags', 'categories', 'embeddings', 'styleReferences.reference.latestAnalysis'])
            ->get();

        $slugById = [];
        foreach ($styles as $style) {
            $slugById[(int) $style->id] = $style->slug_text;
        }

        // Dựng trước ảnh tham khảo độc lập (`case_only`) cho các brief image/hybrid
        $briefRefs = [];
        foreach ($briefs as $brief) {
            $briefId = (string) ($brief['id'] ?? '');
            $briefRefs[$briefId] = $this->datasetService->materializeBriefReference($brief);
        }

        $results = [];
        foreach ($normalizedModes as $mode) {
            $results[$mode] = $this->evaluateMode($mode, $briefs, $styles, $slugById, $briefRefs);
        }

        return [
            'pilot_top3_target' => self::PILOT_TOP3_TARGET,
            'corpus_summary'    => [
                'styles_count'      => $styles->count(),
                'briefs_count'      => count($briefs),
                'synced_embeddings' => $seedInfo['synced_embeddings'] ?? null,
            ],
            'modes'             => $results,
            'comparison'        => $this->buildComparisonSummary($results),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $briefs
     * @param  Collection<int, VisualStyle>  $styles
     * @param  array<int, string>  $slugById
     * @param  array<string, ?VisualReference>  $briefRefs
     * @return array<string, mixed>
     */
    private function evaluateMode(
        string $mode,
        array $briefs,
        Collection $styles,
        array $slugById,
        array $briefRefs,
    ): array {
        $matchTotal = 0;
        $top1Hits = 0;
        $top3Hits = 0;
        $noMatchTotal = 0;
        $noMatchHits = 0;
        $clarTotal = 0;
        $clarHits = 0;
        $allViolations = [];
        $latencies = [];
        $byQueryMode = [];
        $perBrief = [];

        foreach ($briefs as $brief) {
            $id = (string) ($brief['id'] ?? '');
            $qMode = (string) ($brief['query_mode'] ?? 'text');
            $expectedDecision = (string) ($brief['expected_decision'] ?? VisualMatchDecision::Matched->value);
            $expectedSlugs = array_values((array) ($brief['expected_style_slugs'] ?? []));
            $queryRef = $briefRefs[$id] ?? null;

            $started = microtime(true);
            [$actualDecision, $candidates] = $mode === 'C'
                ? $this->matchModeC($brief, $queryRef)
                : $this->matchModeAOrB($mode, $brief, $styles, $queryRef);
            $elapsedMs = round((microtime(true) - $started) * 1000.0, 2);
            $latencies[] = $elapsedMs;

            $predictedSlugs = array_values(array_filter(array_map(
                static fn (array $c): string => (string) ($slugById[(int) ($c['style_id'] ?? 0)] ?? ''),
                $candidates,
            )));

            $top1Ok = null;
            $top3Ok = null;
            $violations = [];

            if (! isset($byQueryMode[$qMode])) {
                $byQueryMode[$qMode] = ['total' => 0, 'passed' => 0, 'matched_total' => 0, 'top1_hits' => 0, 'top3_hits' => 0];
            }
            $byQueryMode[$qMode]['total']++;

            if ($expectedDecision === VisualMatchDecision::Matched->value) {
                $matchTotal++;
                $byQueryMode[$qMode]['matched_total']++;
                $top1Ok = $actualDecision === VisualMatchDecision::Matched->value
                    && isset($predictedSlugs[0])
                    && in_array($predictedSlugs[0], $expectedSlugs, true);
                $top3Ok = $actualDecision === VisualMatchDecision::Matched->value
                    && array_intersect($predictedSlugs, $expectedSlugs) !== [];

                if ($top1Ok) {
                    $top1Hits++;
                    $byQueryMode[$qMode]['top1_hits']++;
                }
                if ($top3Ok) {
                    $top3Hits++;
                    $byQueryMode[$qMode]['top3_hits']++;
                    $byQueryMode[$qMode]['passed']++;
                }

                // Kiểm toán 0 vi phạm ràng buộc cứng trên bản phối thật (Mode C)
                if ($mode === 'C' && $actualDecision === VisualMatchDecision::Matched->value && isset($candidates[0]['style_id'])) {
                    $violations = $this->auditBriefMix($brief, (int) $candidates[0]['style_id'], $queryRef);
                    foreach ($violations as $v) {
                        $allViolations[] = "[{$id}] {$v}";
                    }
                }
            } elseif ($expectedDecision === VisualMatchDecision::NoMatch->value) {
                $noMatchTotal++;
                if ($actualDecision === VisualMatchDecision::NoMatch->value) {
                    $noMatchHits++;
                    $byQueryMode[$qMode]['passed']++;
                }
            } elseif ($expectedDecision === VisualMatchDecision::NeedsClarification->value) {
                $clarTotal++;
                if ($actualDecision === VisualMatchDecision::NeedsClarification->value) {
                    $clarHits++;
                    $byQueryMode[$qMode]['passed']++;
                }
            }

            $perBrief[] = [
                'id'                => $id,
                'query_mode'        => $qMode,
                'category_tag'      => (string) ($brief['category_tag'] ?? 'standard'),
                'expected_decision' => $expectedDecision,
                'actual_decision'   => $actualDecision,
                'expected_slugs'    => $expectedSlugs,
                'predicted_slugs'   => $predictedSlugs,
                'top1_ok'           => $top1Ok,
                'top3_ok'           => $top3Ok,
                'violations'        => $violations,
                'elapsed_ms'        => $elapsedMs,
            ];
        }

        sort($latencies);
        $countLat = count($latencies);
        $p95Idx = $countLat > 0 ? min($countLat - 1, (int) floor(($countLat - 1) * 0.95)) : 0;
        $top1Rate = $matchTotal > 0 ? round(($top1Hits / $matchTotal) * 100.0, 2) : 0.0;
        $top3Rate = $matchTotal > 0 ? round(($top3Hits / $matchTotal) * 100.0, 2) : 0.0;

        return [
            'mode'                        => $mode,
            'label'                       => match ($mode) {
                'A'     => 'A — 5 DNA cũ (không vector, không màu CIE Lab)',
                'B'     => 'B — 8 DNA mới (không vector, không màu CIE Lab)',
                default => 'C — 8 DNA + Vector + Màu CIE Lab Python (V2 đầy đủ)',
            },
            'matched_briefs_total'        => $matchTotal,
            'top1_hits'                   => $top1Hits,
            'top1_rate'                   => $top1Rate,
            'top3_hits'                   => $top3Hits,
            'top3_rate'                   => $top3Rate,
            'no_match_hits'               => $noMatchHits,
            'no_match_total'              => $noMatchTotal,
            'no_match_rate'               => $noMatchTotal > 0 ? round(($noMatchHits / $noMatchTotal) * 100.0, 2) : 100.0,
            'clarification_hits'          => $clarHits,
            'clarification_total'         => $clarTotal,
            'clarification_rate'          => $clarTotal > 0 ? round(($clarHits / $clarTotal) * 100.0, 2) : 100.0,
            'constraint_violations_count' => count($allViolations),
            'constraint_violations'       => $allViolations,
            'avg_elapsed_ms'              => $countLat > 0 ? round(array_sum($latencies) / $countLat, 2) : 0.0,
            'p95_elapsed_ms'              => $countLat > 0 ? $latencies[$p95Idx] : 0.0,
            'total_elapsed_ms'            => round(array_sum($latencies), 2),
            'image_gen_cost_vnd'          => 0,
            'pilot_gate_passed'           => $top3Rate >= self::PILOT_TOP3_TARGET && count($allViolations) === 0,
            'by_query_mode'               => $byQueryMode,
            'per_brief'                   => $perBrief,
        ];
    }

    /** @return array{0: string, 1: list<array<string, mixed>>} */
    private function matchModeC(array $brief, ?VisualReference $queryRef): array
    {
        $res = $this->matchService->match(new VisualStyleMatchRequestDto(
            queryText: isset($brief['query_text']) ? (string) $brief['query_text'] : null,
            queryReferenceId: $queryRef?->id,
            designType: isset($brief['design_type']) ? (string) $brief['design_type'] : null,
            caseId: 'benchmark-' . (string) ($brief['id'] ?? 'x'),
            explicitOverrides: is_array($brief['overrides'] ?? null) ? $brief['overrides'] : [],
            printProfile: is_array($brief['print_profile'] ?? null) ? $brief['print_profile'] : [],
            topK: 3,
            persist: false,
        ));

        return [$res->decision, $res->candidates];
    }

    /**
     * CHỨC NĂNG: Chấm chế độ A (chỉ 5 DNA v1) hoặc B (8 DNA không vector/Lab) bằng chính `VisualStyleMatchScorer`.
     *
     * @param  Collection<int, VisualStyle>  $styles
     * @return array{0: string, 1: list<array<string, mixed>>}
     */
    private function matchModeAOrB(
        string $mode,
        array $brief,
        Collection $styles,
        ?VisualReference $queryRef,
    ): array {
        $queryText = trim((string) ($brief['query_text'] ?? ''));
        $parsedBrief = $this->parser->parse(
            queryText: $queryText,
            explicitDesignType: $mode === 'A' ? null : (isset($brief['design_type']) ? (string) $brief['design_type'] : null),
            explicitOverrides: is_array($brief['overrides'] ?? null) ? $brief['overrides'] : [],
            printProfile: is_array($brief['print_profile'] ?? null) ? $brief['print_profile'] : [],
        );

        if ($parsedBrief['conflicts'] !== []) {
            return [VisualMatchDecision::NeedsClarification->value, []];
        }

        // Tắt vector & màu CIE Lab ở cả A và B để đo riêng hiệu quả 5 DNA vs 8 DNA
        $disabledEmbedding = new class extends VisualStyleEmbeddingService
        {
            /** CHỨC NĂNG: Khởi tạo đối tượng. */
            public function __construct() {}

            /** CHỨC NĂNG: Luôn tắt embedding trong chế độ so sánh này. */
            public function isEnabled(): bool
            {
                return false;
            }
        };
        $scorer = new VisualStyleMatchScorer($this->parser, $disabledEmbedding, $this->textBuilder);

        $evalStyles = $mode === 'A'
            ? $styles->map(fn (VisualStyle $s): VisualStyle => $this->cloneAsLegacyV1Style($s))
            : $styles;
        $evalRef = ($mode === 'A' && $queryRef !== null)
            ? $this->cloneAsLegacyV1Reference($queryRef)
            : $queryRef;

        $activeChannels = $queryText !== '' ? ['description', 'dna_traits'] : ['dna_traits'];
        $ranked = $scorer->scoreAndRank(
            styles: $evalStyles,
            parsedBrief: $parsedBrief,
            queryReference: $evalRef,
            queryMode: (string) ($brief['query_mode'] ?? 'text'),
            activeChannels: $activeChannels,
            requestedDesignType: $mode === 'A' ? null : (isset($brief['design_type']) ? (string) $brief['design_type'] : null),
        );

        $minMatchScore = (float) config('visualstyle.matching.min_match_score', 0.22);
        $minChannelScore = (float) config('visualstyle.matching.min_channel_score', 0.18);
        $qualified = array_values(array_filter(
            $ranked,
            static fn (array $item): bool => (float) ($item['best_raw_signal'] ?? 0.0) >= $minMatchScore
                && (float) ($item['normalized_score'] ?? 0.0) >= $minChannelScore,
        ));
        $top3 = array_slice($qualified, 0, 3);

        return $top3 === []
            ? [VisualMatchDecision::NoMatch->value, []]
            : [VisualMatchDecision::Matched->value, $top3];
    }

    /** @return list<string> */
    private function auditBriefMix(array $brief, int $styleId, ?VisualReference $queryRef): array
    {
        $dnaSources = [];
        if ($queryRef !== null) {
            $dnaSources = [
                'typography'   => ['reference_id' => $queryRef->id],
                'illustration' => ['reference_id' => $queryRef->id],
            ];
        }

        $overrides = is_array($brief['overrides'] ?? null) ? $brief['overrides'] : [];
        $mix = $this->mixService->resolve(new VisualStyleMixRequestDto(
            caseId: 'benchmark-mix-' . (string) ($brief['id'] ?? 'x'),
            styleId: $styleId,
            designType: isset($brief['design_type']) ? (string) $brief['design_type'] : null,
            briefText: isset($brief['query_text']) ? (string) $brief['query_text'] : null,
            brief: $overrides,
            dnaSources: $dnaSources,
            overrides: $overrides,
            printProfile: is_array($brief['print_profile'] ?? null) ? $brief['print_profile'] : [],
            lockByUser: false,
            persist: false,
        ));

        return $this->auditor->audit($brief, $mix, $queryRef);
    }

    /** CHỨC NĂNG: Tạo bản sao Style chỉ còn DNA kiểu V1 để so sánh. */
    private function cloneAsLegacyV1Style(VisualStyle $style): VisualStyle
    {
        $clone = $style->replicate();
        $clone->id = $style->id;
        $clone->schema_version = '1.0';
        $clone->design_type = 'product_photo';
        $clone->dna_json = $this->stripToLegacyV1Dna(is_array($style->dna_json) ? $style->dna_json : []);
        $clone->setRelation('tags', collect());
        $clone->setRelation('categories', collect());
        $clone->setRelation('embeddings', collect());
        $clone->setRelation('styleReferences', collect());

        return $clone;
    }

    /** CHỨC NĂNG: Tạo bản sao ảnh tham chiếu chỉ còn DNA kiểu V1 để so sánh. */
    private function cloneAsLegacyV1Reference(VisualReference $ref): VisualReference
    {
        $clone = $ref->replicate();
        $clone->id = $ref->id;
        if ($ref->latestAnalysis !== null) {
            $analysisClone = $ref->latestAnalysis->replicate();
            $analysisClone->raw_dna_json = $this->stripToLegacyV1Dna((array) ($ref->latestAnalysis->raw_dna_json ?? []));
            $analysisClone->normalized_traits_json = $analysisClone->raw_dna_json;
            $clone->setRelation('latestAnalysis', $analysisClone);
        }

        return $clone;
    }

    /** @param array<string, mixed> $dna @return array<string, mixed> */
    private function stripToLegacyV1Dna(array $dna): array
    {
        $legacyFields = VisualPromptPack::dnaFields();
        $stripped = [];
        foreach ($legacyFields as $section => $def) {
            $group = is_array($dna[$section] ?? null) ? $dna[$section] : [];
            $cleanGroup = [];
            foreach (array_keys((array) ($def['fields'] ?? [])) as $field) {
                if (array_key_exists($field, $group)) {
                    $cleanGroup[$field] = $group[$field];
                }
            }
            $stripped[$section] = $cleanGroup;
        }

        return $stripped;
    }

    /** @param array<string, array<string, mixed>> $results @return array<string, mixed> */
    private function buildComparisonSummary(array $results): array
    {
        $aTop3 = (float) ($results['A']['top3_rate'] ?? 0.0);
        $bTop3 = (float) ($results['B']['top3_rate'] ?? 0.0);
        $cTop3 = (float) ($results['C']['top3_rate'] ?? 0.0);

        return [
            'delta_b_vs_a_top3' => isset($results['A'], $results['B']) ? round($bTop3 - $aTop3, 2) : null,
            'delta_c_vs_a_top3' => isset($results['A'], $results['C']) ? round($cTop3 - $aTop3, 2) : null,
            'delta_c_vs_b_top3' => isset($results['B'], $results['C']) ? round($cTop3 - $bTop3, 2) : null,
            'mode_c_gate_passed' => isset($results['C']) ? (bool) $results['C']['pilot_gate_passed'] : null,
        ];
    }
}
