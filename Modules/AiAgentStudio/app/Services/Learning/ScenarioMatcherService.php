<?php

namespace Modules\AiAgentStudio\Services\Learning;

use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\AiAgentStudio\Contracts\ScenarioMatcherContract;
use Modules\AiAgentStudio\Contracts\VectorIndexContract;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiLearningVector;
use Modules\AiAgentStudio\Models\AiScenario;
use Modules\AiAgentStudio\Services\Knowledge\StudioKnowledgeScorer;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ khớp Tình huống lúc tư vấn (`ScenarioMatcherService`).
 * =====================================================================
 *
 * - Chỉ chạy khi Agent mục tiêu bật `scenarios_enabled = true`.
 * - Lấy tối đa 2 Tình huống đã duyệt (`status = approved`), lọc điều kiện
 *   loại trừ (`exclusions_json`), ưu tiên vector cosine + fallback keyword.
 * - Luôn đính kèm quy tắc phân tầng: Tình huống chỉ là gợi ý ứng xử mềm,
 *   KHÔNG ghi đè `Skill`, bảng giá `Product`/Tool hay thỏa thuận trực tiếp
 *   của Chủ shop/Nhân viên trong chính box chat hiện tại.
 * =====================================================================
 */
class ScenarioMatcherService implements ScenarioMatcherContract
{
    public function __construct(
        private readonly VectorIndexContract $vectorIndex,
        private readonly KnowledgeVectorSyncService $vectorSync,
        private readonly StudioKnowledgeScorer $scorer,
    ) {}

    /**
     * @param  list<string>  $domains
     * @return list<array<string, mixed>>
     */
    public function matchForAgent(
        ?int $agentId,
        string $contextText,
        array $domains = ['chuyen_mon_tu_van'],
        int $limit = 2,
    ): array {
        $cleanContext = trim($contextText);
        if ($cleanContext === '' || ! Schema::hasTable('ai_scenarios')) {
            return [];
        }

        $limit = max(1, min(2, $limit));
        $effectiveDomains = $domains;

        if ($agentId !== null && $agentId > 0 && Schema::hasTable('ai_agents')) {
            $agent = AiAgent::query()->find($agentId);
            if ($agent === null || ! $agent->scenarios_enabled) {
                return [];
            }
            $agentDomains = $agent->allowedKnowledgeDomains();
            if ($agentDomains !== []) {
                $effectiveDomains = $agentDomains;
            }
        }

        // Lọc các Scenario đã duyệt thuộc domain và khớp binding theo Agent
        $query = AiScenario::query()
            ->approved()
            ->with('agentBindings')
            ->whereIn('knowledge_domain', $effectiveDomains);

        $scenarios = $query->get()->filter(static function (AiScenario $sc) use ($agentId): bool {
            $bindings = $sc->agentBindings;
            if ($bindings->isEmpty()) {
                return true;
            }
            if ($agentId === null) {
                return false;
            }

            return $bindings->contains(static fn ($b): bool => (int) $b->ai_agent_id === $agentId && (bool) $b->is_enabled);
        })->values();

        if ($scenarios->isEmpty()) {
            return [];
        }

        return $this->rankMatchingScenarios($scenarios, $cleanContext, $effectiveDomains, $limit);
    }

    /**
     * CHỨC NĂNG: Chế độ mô phỏng cho Replay A/B — cho phép kiểm chứng ứng xử
     * với bộ Scenario đã duyệt (hoặc danh sách `scenarioIds` chỉ định) TRƯỚC khi
     * bật `scenarios_enabled = true` lên khách hàng thật.
     *
     * @param  list<string>  $domains
     * @param  list<int>  $scenarioIds
     * @return list<array<string, mixed>>
     */
    public function matchForSimulation(
        string $contextText,
        array $domains = ['chuyen_mon_tu_van'],
        ?int $agentId = null,
        array $scenarioIds = [],
        int $limit = 2,
    ): array {
        $cleanContext = trim($contextText);
        if ($cleanContext === '' || ! Schema::hasTable('ai_scenarios')) {
            return [];
        }

        $limit = max(1, min(2, $limit));
        $effectiveDomains = $domains;

        if ($agentId !== null && $agentId > 0 && Schema::hasTable('ai_agents')) {
            $agent = AiAgent::query()->find($agentId);
            if ($agent !== null && $agent->allowedKnowledgeDomains() !== []) {
                $effectiveDomains = $agent->allowedKnowledgeDomains();
            }
        }

        $query = AiScenario::query()
            ->approved()
            ->with('agentBindings')
            ->whereIn('knowledge_domain', $effectiveDomains);

        if ($scenarioIds !== []) {
            $query->whereIn('id', array_map('intval', $scenarioIds));
        }

        $scenarios = $query->get()->filter(static function (AiScenario $sc) use ($agentId): bool {
            $bindings = $sc->agentBindings;
            if ($bindings->isEmpty()) {
                return true;
            }
            if ($agentId === null) {
                return true;
            }

            return $bindings->contains(static fn ($b): bool => (int) $b->ai_agent_id === $agentId && (bool) $b->is_enabled);
        })->values();

        if ($scenarios->isEmpty()) {
            return [];
        }

        return $this->rankMatchingScenarios($scenarios, $cleanContext, $effectiveDomains, $limit);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, AiScenario>  $scenarios
     * @param  list<string>  $effectiveDomains
     * @return list<array<string, mixed>>
     */
    private function rankMatchingScenarios(
        \Illuminate\Support\Collection $scenarios,
        string $cleanContext,
        array $effectiveDomains,
        int $limit,
    ): array {
        $vecScores = $this->resolveVectorScores($cleanContext, $effectiveDomains, 6);
        $ctxLower = mb_strtolower($cleanContext, 'UTF-8');
        $ctxAscii = Str::ascii($ctxLower);
        $ctxTokens = $this->scorer->tokenize($cleanContext);

        $ranked = [];
        foreach ($scenarios as $sc) {
            if ($this->matchesExclusion($sc, $ctxLower, $ctxAscii)) {
                continue;
            }

            $vScore = (float) ($vecScores[(int) $sc->id] ?? 0.0);
            $kScore = $this->lexicalContextScore($sc, $ctxLower, $ctxAscii, $ctxTokens);
            $combined = ($vScore >= 0.58 ? $vScore * 20.0 : 0.0) + $kScore;

            if ($combined < 4.5) {
                continue;
            }

            $ranked[] = [
                'id'              => (int) $sc->id,
                'code'            => (string) $sc->code,
                'title'           => (string) $sc->title,
                'trigger_summary' => (string) $sc->trigger_summary,
                'signals'         => is_array($sc->signals_json) ? array_values($sc->signals_json) : [],
                'exclusions'      => is_array($sc->exclusions_json) ? array_values($sc->exclusions_json) : [],
                'do_guidelines'   => (string) $sc->do_guidelines,
                'dont_guidelines' => $sc->dont_guidelines,
                'score'           => round($combined, 3),
            ];
        }

        usort($ranked, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return array_slice($ranked, 0, $limit);
    }

    /**
     * @param  list<array<string, mixed>>  $matchedScenarios
     */
    public function formatPromptSection(array $matchedScenarios): ?string
    {
        if ($matchedScenarios === []) {
            return null;
        }

        $lines = [
            '## KINH NGHIỆM ỨNG XỬ THEO TÌNH HUỐNG (GỢI Ý MỀM)',
            '_Lưu ý ưu tiên: Các gợi ý dưới đây chỉ hỗ trợ cách giao tiếp khéo léo — TUYỆT ĐỐI KHÔNG ghi đè quy định của Skill, giá sống từ bảng Product/Tool, hay thỏa thuận trực tiếp của Chủ shop/Nhân viên trong chính phiên chat này._',
        ];

        foreach ($matchedScenarios as $idx => $sc) {
            $num = $idx + 1;
            $lines[] = "### {$num}. {$sc['title']} ({$sc['code']})";
            $lines[] = "- **Bối cảnh áp dụng:** {$sc['trigger_summary']}";
            $lines[] = "- **Nên làm:** {$sc['do_guidelines']}";
            if (! empty($sc['dont_guidelines'])) {
                $lines[] = "- **Cần tránh:** {$sc['dont_guidelines']}";
            }
            if (! empty($sc['exclusions'])) {
                $lines[] = '- **Không áp dụng nếu:** ' . implode('; ', $sc['exclusions']);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @param  list<string>  $domains
     * @return array<int, float>
     */
    private function resolveVectorScores(string $contextText, array $domains, int $topK): array
    {
        if (! $this->vectorSync->isEnabled() || ! Schema::hasTable('ai_learning_vectors')) {
            return [];
        }

        try {
            $embedded = $this->vectorSync->embedText($contextText, 'RETRIEVAL_QUERY');
            if ($embedded === null) {
                return [];
            }

            $hits = $this->vectorIndex->searchTopK(
                queryVector: $embedded['vector'],
                entityTypes: [AiLearningVector::TYPE_SCENARIO],
                domains: $domains,
                topK: $topK,
                minScore: 0.58,
                profileKey: $embedded['profile_key'],
            );

            $out = [];
            foreach ($hits as $h) {
                $out[(int) $h['entity_id']] = (float) $h['score'];
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    private function matchesExclusion(AiScenario $scenario, string $ctxLower, string $ctxAscii): bool
    {
        $exclusions = is_array($scenario->exclusions_json) ? $scenario->exclusions_json : [];
        foreach ($exclusions as $excl) {
            $eLower = mb_strtolower(trim((string) $excl), 'UTF-8');
            if (mb_strlen($eLower, 'UTF-8') < 4) {
                continue;
            }
            $eAscii = Str::ascii($eLower);
            if (str_contains($ctxLower, $eLower) || ($eAscii !== '' && str_contains($ctxAscii, $eAscii))) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $ctxTokens */
    private function lexicalContextScore(AiScenario $sc, string $ctxLower, string $ctxAscii, array $ctxTokens): float
    {
        $haystack = mb_strtolower(
            trim((string) $sc->title . ' ' . (string) $sc->trigger_summary . ' ' . implode(' ', is_array($sc->signals_json) ? $sc->signals_json : [])),
            'UTF-8',
        );
        $hayAscii = Str::ascii($haystack);

        $score = 0.0;
        foreach (is_array($sc->signals_json) ? $sc->signals_json : [] as $sig) {
            $sClean = mb_strtolower(str_replace('_', ' ', trim((string) $sig)), 'UTF-8');
            $sAscii = Str::ascii($sClean);
            if ($sClean !== '' && (str_contains($ctxLower, $sClean) || ($sAscii !== '' && str_contains($ctxAscii, $sAscii)))) {
                $score += 4.5;
            }
        }

        foreach ($ctxTokens as $tok) {
            $tokAscii = Str::ascii($tok);
            if (str_contains($haystack, $tok) || ($tokAscii !== '' && str_contains($hayAscii, $tokAscii))) {
                $score += 1.5;
            }
        }

        return $score;
    }
}
