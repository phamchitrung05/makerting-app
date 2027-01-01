<?php

namespace Modules\VisualStyle\Services\Matching;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Models\VisualStyleEmbedding;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingService;
use Modules\VisualStyle\Services\Mixing\VisualColorRoleResolver;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ tìm kiếm chất liệu thành phần đa kênh theo ngữ nghĩa
 * (`vector` + `keyword` + `color`) và xếp hạng RRF trong từng ngăn cho
 * Kho Chất liệu (`VisualIngredientMatcherService`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nạp dịch vụ tìm kiếm, chấm điểm và khởi tạo quy tắc tránh màu.
 * - matchCandidatesBySection(): tìm danh sách ứng viên chất liệu theo 5 nhóm DNA.
 * - paletteGroups(): tách bảng sạch và bảng trùng một phần trước khi chấm điểm.
 * - matchForBrief(): lớp mỏng tương thích ngược, trả tối đa 1 ứng viên đầu mỗi nhóm.
 * - extractTopPerSection(): rút ứng viên điểm cao nhất mỗi nhóm từ kết quả đã tính.
 * - collectVectorCandidatesByCategory(): lấy điểm vector theo từng ngăn (fail-safe).
 * - loadCandidatePool() / baseEligibleReferenceQuery() / loadLatestAnalysesByRefIds() /
 *   resolveReferenceSelectColumns() / emptySectionsTemplate(): nạp ứng viên tối ưu (0 N+1).
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Yêu cầu, điểm gu → ứng viên hợp lệ của từng ngăn.
 * =====================================================================
 */
class VisualIngredientMatcherService
{
    /** @var array<string, string> Ánh xạ ngăn chất liệu thành phần -> nhóm DNA trong `dna_sources`. */
    private const CATEGORY_TO_DNA_SECTION = [
        VisualIngredientCategory::Typography->value        => 'typography',
        VisualIngredientCategory::LayoutFrame->value       => 'composition',
        VisualIngredientCategory::BackgroundTexture->value => 'environment',
        VisualIngredientCategory::DecorationMotif->value   => 'decoration',
        VisualIngredientCategory::ColorPalette->value      => 'color_mood',
    ];

    private readonly VisualPaletteAvoidRule $avoidRule;

    /**
     * CHỨC NĂNG: Khởi tạo dịch vụ tìm kiếm chất liệu và quy tắc dùng chung bộ so màu.
     * INPUT : Dịch vụ embedding, phân tích brief, chấm điểm và đọc màu.
     * OUTPUT: void. SIDE EFFECT: không.
     */
    public function __construct(
        private readonly VisualStyleEmbeddingService $embeddingService,
        private readonly VisualBriefSignalParser $parser,
        private readonly VisualIngredientScorer $scorer,
        private readonly VisualColorRoleResolver $colors,
    ) {
        $this->avoidRule = new VisualPaletteAvoidRule($colors);
    }

    /**
     * CHỨC NĂNG: Tìm kiếm và xếp hạng nhiều ứng viên chất liệu cho đủ 5 nhóm DNA.
     * INPUT : ?string $queryText, array $parsedBrief, int $perCategoryLimit, array $tasteBoostByRefId.
     * OUTPUT: array<string, list<array<string, mixed>>> đủ 5 khóa `typography`, `composition`, `environment`, `decoration`, `color_mood`.
     * SIDE EFFECT: chỉ đọc DB và tùy chọn gọi 1 lượt API Embedding (fail-safe khi tắt/lỗi).
     *
     * @param  array<string, mixed>  $parsedBrief
     * @param  array<int|string, mixed>  $tasteBoostByRefId
     * @return array{typography: list<array<string, mixed>>, composition: list<array<string, mixed>>, environment: list<array<string, mixed>>, decoration: list<array<string, mixed>>, color_mood: list<array<string, mixed>>}
     */
    public function matchCandidatesBySection(
        ?string $queryText,
        array $parsedBrief = [],
        int $perCategoryLimit = 2,
        array $tasteBoostByRefId = [],
    ): array {
        $sections = $this->emptySectionsTemplate();
        if (
            $perCategoryLimit <= 0
            || ! Schema::hasTable('visual_references')
            || ! Schema::hasTable('visual_reference_analyses')
            || ! Schema::hasColumn('visual_references', 'ingredient_category')
        ) {
            return $sections;
        }

        $cleanQuery = trim((string) ($queryText ?? ($parsedBrief['raw_text'] ?? '')));
        $effectiveBrief = ($parsedBrief === [] && $cleanQuery !== '')
            ? $this->parser->parse($cleanQuery)
            : $parsedBrief;

        $queryTokens = $this->scorer->extractQueryTokens($cleanQuery, $effectiveBrief);
        $paletteTokens = VisualPaletteKeywords::tokens($cleanQuery, $queryTokens);
        if ($cleanQuery === '' && $queryTokens === []) {
            return $sections;
        }

        [$vectorActive, $vectorScoresByCategory] = $this->collectVectorCandidatesByCategory($cleanQuery);
        if (! $vectorActive && $paletteTokens === []) {
            return $sections;
        }

        $avoid = $effectiveBrief['color_intent']['avoid'] ?? [];
        [$refsByCategory, $analysesByRefId] = $this->loadCandidatePool($vectorScoresByCategory, $paletteTokens !== [], $avoid !== []);
        if ($refsByCategory === [] || $analysesByRefId === []) {
            return $sections;
        }

        $targetPaletteLab = $this->scorer->resolveTargetPaletteLab($effectiveBrief);

        foreach (self::CATEGORY_TO_DNA_SECTION as $category => $dnaSection) {
            $categoryRefs = $refsByCategory[$category] ?? [];
            if ($categoryRefs === []) {
                continue;
            }

            // Chấm riêng từng nhóm để điểm cao không đẩy bảng sạch xuống sau bảng trùng một phần.
            $rank = fn (array $refs, int $limit) => $this->scorer->rankSectionCandidates(
                category: $category,
                dnaSection: $dnaSection,
                references: $refs,
                analysesByRefId: $analysesByRefId,
                vectorScores: $vectorScoresByCategory[$category] ?? [],
                queryTokens: $dnaSection === 'color_mood' ? $paletteTokens : $queryTokens,
                targetPaletteLab: $targetPaletteLab,
                vectorActive: $vectorActive,
                tasteBoostByRefId: $tasteBoostByRefId,
                limit: $limit,
                accentedQuery: preg_match('/[^\x00-\x7F]/', $cleanQuery) === 1,
            );
            if ($dnaSection !== 'color_mood') {
                $sections[$dnaSection] = $rank($categoryRefs, $perCategoryLimit);
                continue;
            }

            [$clean, $partial] = $this->paletteGroups($categoryRefs, $analysesByRefId, $avoid);
            $selected = $clean ? $rank($clean, $perCategoryLimit) : [];
            $remaining = $perCategoryLimit - count($selected);
            if ($remaining > 0 && $partial) {
                // Bộ chấm chỉ khử trùng trong một lượt. Bỏ họ đã chọn trước khi cắt hạng lượt sau.
                $families = [];
                foreach ($selected as $item) {
                    $family = trim((string) $clean[$item['reference_id']]->duplicate_family_key);
                    if ($family !== '') {
                        $families[$family] = true;
                    }
                }
                $partial = array_filter($partial, static fn ($ref) => ! isset($families[trim((string) $ref->duplicate_family_key)]));
                $selected = array_merge($selected, $rank($partial, $remaining));
            }
            $sections[$dnaSection] = $selected;
        }

        return $sections;
    }

    /**
     * CHỨC NĂNG: Bỏ nguồn sai ngăn, thiếu màu hoặc không thể dùng sau khi tránh màu.
     * INPUT : Bảng màu, phân tích theo mã chất liệu và danh sách màu tránh.
     * OUTPUT: Hai nhóm sạch và trùng một phần, cùng giữ khóa mã chất liệu.
     */
    private function paletteGroups(array $refs, array $analysesByRefId, array $avoid): array
    {
        $clean = $partial = [];
        foreach ($refs as $id => $ref) {
            $analysis = $analysesByRefId[$id] ?? null;
            if (! $analysis || ($analysis->ingredient_category ?: $ref->ingredient_category) !== $ref->ingredient_category
                || ! $this->colors->hexes((array) ($analysis->raw_dna_json['color_mood'] ?? []))) {
                continue;
            }
            $level = $this->avoidRule->evaluate($analysis, $avoid);
            if ($level === VisualPaletteAvoidRule::CLEAN) {
                $clean[$id] = $ref;
            } elseif ($level === VisualPaletteAvoidRule::PARTIAL) {
                $partial[$id] = $ref;
            }
        }

        return [$clean, $partial];
    }

    /**
     * CHỨC NĂNG: Lớp mỏng tương thích ngược — lấy ứng viên đầu của mỗi nhóm DNA, xếp theo `score`.
     * INPUT : ?string $queryText, array $parsedBrief, int $limit.
     * OUTPUT: list<array<string, mixed>>. SIDE EFFECT: chỉ đọc DB và tùy chọn gọi 1 lượt API Embedding.
     *
     * @param  array<string, mixed>  $parsedBrief
     * @return list<array<string, mixed>>
     */
    public function matchForBrief(?string $queryText, array $parsedBrief = [], int $limit = 5): array
    {
        $candidatesBySection = $this->matchCandidatesBySection($queryText, $parsedBrief, perCategoryLimit: 1);

        return $this->extractTopPerSection($candidatesBySection, $limit);
    }

    /**
     * CHỨC NĂNG: Rút ứng viên đầu bảng của mỗi nhóm từ kết quả đã tính và xếp theo `score` (0 gọi API/DB).
     * INPUT : array $candidatesBySection, int $limit. OUTPUT: list<array<string, mixed>>. SIDE EFFECT: không.
     *
     * @param  array<string, list<array<string, mixed>>>  $candidatesBySection
     * @return list<array<string, mixed>>
     */
    public function extractTopPerSection(array $candidatesBySection, int $limit = 5): array
    {
        $topItems = [];
        foreach (self::CATEGORY_TO_DNA_SECTION as $dnaSection) {
            $first = $candidatesBySection[$dnaSection][0] ?? null;
            if (is_array($first)) {
                $topItems[] = $first;
            }
        }

        usort(
            $topItems,
            static fn (array $a, array $b): int => (($b['score'] ?? 0.0) <=> ($a['score'] ?? 0.0))
                ?: (((int) ($b['reference_id'] ?? 0)) <=> ((int) ($a['reference_id'] ?? 0))),
        );

        return array_slice($topItems, 0, max(1, $limit));
    }

    /**
     * CHỨC NĂNG: Nhúng câu truy vấn đúng 1 lần và tìm Top-K vector tương đồng riêng cho từng ngăn (fail-safe).
     *
     * @return array{0: bool, 1: array<string, array<int, float>>}
     */
    private function collectVectorCandidatesByCategory(string $cleanQuery): array
    {
        if ($cleanQuery === '') {
            return [false, []];
        }

        $topK = max(1, (int) config('visualstyle.matching.ingredients.top_k', 60));
        $minVectorScore = (float) config('visualstyle.matching.ingredients.min_vector_score', 0.55);

        try {
            if (! $this->embeddingService->isEnabled()) {
                return [false, []];
            }

            $embedded = $this->embeddingService->embedQueryText($cleanQuery);
            if (! is_array($embedded) || empty($embedded['vector']) || ! is_array($embedded['vector'])) {
                return [false, []];
            }

            $byCategory = [];
            foreach (array_keys(self::CATEGORY_TO_DNA_SECTION) as $category) {
                $hits = $this->embeddingService->searchTopK(
                    queryVector: $embedded['vector'],
                    entityTypes: [VisualStyleEmbedding::TYPE_REFERENCE_DNA],
                    designType: null,
                    topK: $topK,
                    minScore: $minVectorScore,
                    profileKey: isset($embedded['profile_key']) ? (string) $embedded['profile_key'] : null,
                    ingredientCategories: [$category],
                );

                foreach ($hits as $hit) {
                    $refId = (int) ($hit['visual_reference_id'] ?? $hit['entity_id'] ?? 0);
                    $score = max(0.0, min(1.0, (float) ($hit['score'] ?? 0.0)));
                    if ($refId > 0 && $score >= $minVectorScore) {
                        $byCategory[$category][$refId] = max($byCategory[$category][$refId] ?? 0.0, $score);
                    }
                }
            }

            return [true, $byCategory];
        } catch (Throwable $e) {
            Log::warning('visual_style.ingredient_vector_search_failed', ['error_type' => $e::class]);

            return [false, []];
        }
    }

    /**
     * CHỨC NĂNG: Nạp hợp ứng viên của vector và quét từ khóa từng ngăn, chỉ chọn cột cần dùng (không N+1).
     * INPUT: Điểm vector, cờ quét từ khóa và cờ cần xét màu tránh. OUTPUT: Ứng viên và phân tích theo mã.
     *
     * @param  array<string, array<int, float>>  $vectorScoresByCategory
     * @return array{0: array<string, array<int, VisualReference>>, 1: array<int, VisualReferenceAnalysis>}
     */
    private function loadCandidatePool(array $vectorScoresByCategory, bool $runKeywordScan, bool $hasAvoid): array
    {
        $scanLimit = max(1, (int) config('visualstyle.matching.ingredients.keyword_scan_limit', 200));
        $refColumns = $this->resolveReferenceSelectColumns();
        $refsByCategory = [];
        $allRefIds = [];

        if ($runKeywordScan) {
            foreach (array_keys(self::CATEGORY_TO_DNA_SECTION) as $category) {
                $rows = $this->baseEligibleReferenceQuery($refColumns)
                    ->where('ingredient_category', $category)
                    ->orderByDesc('id')
                    ->limit($scanLimit)
                    ->get();

                foreach ($rows as $ref) {
                    $rid = (int) $ref->id;
                    $refsByCategory[$category][$rid] = $ref;
                    $allRefIds[$rid] = $rid;
                }
            }
        }

        $missingVectorIds = [];
        foreach ($vectorScoresByCategory as $category => $scoresByRefId) {
            foreach (array_keys($scoresByRefId) as $rid) {
                if (! isset($refsByCategory[$category][$rid])) {
                    $missingVectorIds[$rid] = (int) $rid;
                }
            }
        }

        if ($missingVectorIds !== []) {
            $extraRefs = $this->baseEligibleReferenceQuery($refColumns)
                ->whereIn('ingredient_category', array_keys(self::CATEGORY_TO_DNA_SECTION))
                ->whereIn('id', array_values($missingVectorIds))
                ->get();

            foreach ($extraRefs as $ref) {
                $cat = (string) $ref->ingredient_category;
                $rid = (int) $ref->id;
                if (isset(self::CATEGORY_TO_DNA_SECTION[$cat])) {
                    $refsByCategory[$cat][$rid] = $ref;
                    $allRefIds[$rid] = $rid;
                }
            }
        }

        if ($allRefIds === []) {
            return [[], []];
        }

        $needPaletteDetails = $hasAvoid && isset($refsByCategory[VisualIngredientCategory::ColorPalette->value]);

        return [$refsByCategory, $this->loadLatestAnalysesByRefIds(array_values($allRefIds), $needPaletteDetails)];
    }

    /**
     * CHỨC NĂNG: Dựng query gốc cho các `VisualReference` đủ điều kiện (`library_shared`, chưa `revoked`, có DNA).
     *
     * @param  list<string>  $columns
     * @return Builder<VisualReference>
     */
    private function baseEligibleReferenceQuery(array $columns): Builder
    {
        return VisualReference::query()
            ->select($columns)
            ->where('status', '!=', VisualReference::STATUS_REVOKED)
            ->where('usage_scope', VisualReferenceUsageScope::LibraryShared->value)
            ->whereExists(static function ($sub): void {
                $sub->selectRaw('1')
                    ->from('visual_reference_analyses')
                    ->whereColumn('visual_reference_analyses.visual_reference_id', 'visual_references.id')
                    ->where('visual_reference_analyses.is_stale', false)
                    ->whereNotNull('visual_reference_analyses.raw_dna_json');
            });
    }

    /**
     * CHỨC NĂNG: Nạp theo lô bản phân tích mới nhất không stale cho tập `reference_id` trong 1 truy vấn.
     * INPUT: Mã chất liệu và cờ cần nguồn, kiểu phối. OUTPUT: Phân tích theo mã chất liệu.
     *
     * @param  list<int>  $refIds
     * @return array<int, VisualReferenceAnalysis>
     */
    private function loadLatestAnalysesByRefIds(array $refIds, bool $needPaletteDetails): array
    {
        $rows = VisualReferenceAnalysis::query()
            ->select(['id', 'visual_reference_id', 'raw_dna_json', 'content_exclusions_json', 'is_stale', 'ingredient_category'])
            ->when($needPaletteDetails, fn ($query) => $query->addSelect(['ingredient_dna_json', 'diagnostics_json']))
            ->whereIn('visual_reference_id', $refIds)
            ->where('is_stale', false)
            ->orderByDesc('id')
            ->get();

        $latestByRefId = [];
        foreach ($rows as $analysis) {
            $rid = (int) $analysis->visual_reference_id;
            $latestByRefId[$rid] ??= $analysis;
        }

        return $latestByRefId;
    }

    /** @return list<string> Danh sách cột cần nạp trên bảng `visual_references`. */
    private function resolveReferenceSelectColumns(): array
    {
        $columns = [
            'id', 'title', 'ingredient_category', 'tags_json',
            'usage_scope', 'duplicate_family_key', 'python_metrics_json', 'status',
        ];
        if (Schema::hasColumn('visual_references', 'search_description')) {
            $columns[] = 'search_description';
        }

        return $columns;
    }

    /** @return array{typography: list<array<string, mixed>>, composition: list<array<string, mixed>>, environment: list<array<string, mixed>>, decoration: list<array<string, mixed>>, color_mood: list<array<string, mixed>>} Khung kết quả mặc định đủ 5 nhóm DNA rỗng. */
    private function emptySectionsTemplate(): array
    {
        return array_fill_keys(array_values(self::CATEGORY_TO_DNA_SECTION), []);
    }
}
