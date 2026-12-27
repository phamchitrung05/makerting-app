<?php

namespace Modules\AiAgentStudio\Services\Learning;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\AiAgentStudio\Contracts\StudioKnowledgeRepositoryContract;
use Modules\AiAgentStudio\Enums\ScenarioStatus;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiLearningEpisode;
use Modules\AiAgentStudio\Models\AiLearningEvalCase;
use Modules\AiAgentStudio\Models\AiLearningEvalResult;
use Modules\AiAgentStudio\Models\AiLearningEvalRun;
use Modules\AiAgentStudio\Models\AiScenario;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ đánh giá Replay A/B & Chấm điểm Mù (Pha 3)
 * (`LearningReplayEvaluatorService`).
 * =====================================================================
 *
 * Giúp kiểm chứng thực tế trước khi bật rộng rãi Tình huống cho Agent:
 * - Chạy bộ ca kiểm thử (`ai_learning_eval_cases`) so sánh song song:
 *   + Bản A (Baseline): chỉ có System Prompt + Q&A chuẩn (KHÔNG kẹp Scenario).
 *   + Bản B (Candidate): có kẹp tối đa 1–2 Scenario đã duyệt khớp ngữ cảnh.
 * - Hỗ trợ 2 chế độ:
 *   + `prompt_only`: nhanh, 0 tốn token — đo Recall@10 Q&A, độ khớp Scenario,
 *     kiểm tra vi phạm an toàn và xuất khung prompt A vs B.
 *   + `llm_ab`: gọi `CoreAiGatewayContract` sinh câu trả lời thật cho A và B,
 *     trộn thứ tự hiển thị (`blind_order`: `ab`/`ba`) để nhân viên chấm mù.
 * - Tổng hợp chỉ số quyết định mở rộng (`ready_to_expand` / `hold_or_rollback`).
 * =====================================================================
 */
class LearningReplayEvaluatorService
{
    public function __construct(
        private readonly StudioKnowledgeRepositoryContract $knowledgeRepo,
        private readonly ScenarioMatcherService $scenarioMatcher,
        private readonly QaCandidateAnalyzerService $qaAnalyzer,
        private readonly ?CoreAiGatewayContract $aiGateway = null,
    ) {}

    /**
     * CHỨC NĂNG: Trích nhanh bộ ca kiểm thử từ các Episode thực tế (ưu tiên ca nhân viên từng sửa AI).
     *
     * @return array{created_count: int, skipped_count: int, cases: list<AiLearningEvalCase>}
     */
    public function seedCasesFromEpisodes(
        string $domain = 'chuyen_mon_tu_van',
        int $limit = 20,
        ?int $userId = null,
    ): array {
        $episodes = AiLearningEpisode::query()
            ->where('knowledge_domain', $domain)
            ->orderByDesc('was_staff_corrected')
            ->latest('id')
            ->limit(max(1, min(100, $limit)))
            ->get();

        $existingEpIds = AiLearningEvalCase::query()
            ->whereNotNull('source_episode_id')
            ->pluck('source_episode_id')
            ->map(static fn ($id): int => (int) $id)
            ->flip()
            ->all();

        $created = [];
        $skipped = 0;

        foreach ($episodes as $ep) {
            if (isset($existingEpIds[(int) $ep->id])) {
                $skipped++;
                continue;
            }

            $signals = is_array($ep->signals_json) ? array_slice($ep->signals_json, 0, 2) : [];
            $title = $ep->was_staff_corrected
                ? ('[NV sửa AI] ' . ($signals !== [] ? implode(', ', $signals) : Str::limit($ep->context_before, 60)))
                : ('[Tình huống] ' . ($signals !== [] ? implode(', ', $signals) : Str::limit($ep->context_before, 60)));

            $case = AiLearningEvalCase::query()->create([
                'title'                   => Str::limit($title, 240),
                'case_type'               => 'scenario_ab',
                'knowledge_domain'        => $domain,
                'input_context'           => $signals !== [] ? ('Tín hiệu bối cảnh: ' . implode(', ', $signals)) : null,
                'customer_message'        => (string) $ep->context_before,
                'expected_behavior'       => trim((string) ($ep->observed_action ?: $ep->staff_response_excerpt ?: 'Tư vấn tự nhiên, đúng trọng tâm, không bịa giá.')),
                'forbidden_patterns_json' => ['miễn phí thiết kế', 'giảm riêng'],
                'expected_scenario_id'    => $ep->assigned_scenario_id,
                'source_episode_id'       => (int) $ep->id,
                'is_active'               => true,
                'created_by'              => $userId,
            ]);

            $created[] = $case;
        }

        return [
            'created_count' => count($created),
            'skipped_count' => $skipped,
            'cases'         => $created,
        ];
    }

    /**
     * CHỨC NĂNG: Chạy 1 phiên Replay A/B trên tập ca kiểm thử active và lưu toàn bộ kết quả + KPI.
     *
     * @param  array<string, mixed>  $options
     */
    public function runReplay(array $options = [], ?int $initiatedBy = null): AiLearningEvalRun
    {
        $domain = trim((string) ($options['knowledge_domain'] ?? 'chuyen_mon_tu_van')) ?: 'chuyen_mon_tu_van';
        $mode = in_array((string) ($options['mode'] ?? ''), ['prompt_only', 'llm_ab'], true)
            ? (string) $options['mode']
            : (string) config('aiagentstudio.learning.replay_default_mode', 'prompt_only');

        $agentId = isset($options['ai_agent_id']) && is_numeric($options['ai_agent_id'])
            ? (int) $options['ai_agent_id']
            : null;
        $agent = $agentId !== null ? AiAgent::query()->find($agentId) : null;

        $scenarioIds = array_values(array_unique(array_filter(
            array_map('intval', is_array($options['scenario_ids'] ?? null) ? $options['scenario_ids'] : []),
            static fn (int $id): bool => $id > 0,
        )));

        $caseIds = array_values(array_unique(array_filter(
            array_map('intval', is_array($options['case_ids'] ?? null) ? $options['case_ids'] : []),
            static fn (int $id): bool => $id > 0,
        )));

        $casesQuery = AiLearningEvalCase::query()
            ->active()
            ->where('knowledge_domain', $domain)
            ->orderBy('id');

        if ($caseIds !== []) {
            $casesQuery->whereIn('id', $caseIds);
        }

        $cases = $casesQuery->limit(max(1, min(100, (int) ($options['limit'] ?? 30))))->get();

        $runName = trim((string) ($options['name'] ?? '')) ?: ('Replay A/B ' . now()->format('d/m H:i'));

        $run = AiLearningEvalRun::query()->create([
            'name'                 => Str::limit($runName, 195),
            'ai_agent_id'          => $agent?->id,
            'knowledge_domain'     => $domain,
            'mode'                 => $mode,
            'status'               => 'running',
            'scenario_ids_json'    => $scenarioIds,
            'config_snapshot_json' => [
                'agent_code'        => $agent?->code,
                'scenarios_enabled' => $agent ? (bool) $agent->scenarios_enabled : null,
                'vector_driver'     => (string) config('aiagentstudio.learning.vector_driver', 'database'),
                'approved_count'    => AiScenario::query()->where('status', ScenarioStatus::Approved->value)->count(),
            ],
            'initiated_by' => $initiatedBy,
        ]);

        $domains = $agent !== null && $agent->allowedKnowledgeDomains() !== []
            ? $agent->allowedKnowledgeDomains()
            : [$domain];

        foreach ($cases as $idx => $case) {
            $t0 = microtime(true);
            $fullContext = trim(implode("\n", array_filter([
                (string) ($case->input_context ?? ''),
                (string) $case->customer_message,
            ])));

            // 1. Kiểm tra truy xuất Q&A Top-10
            $qaHits = $this->knowledgeRepo->searchForDomains($fullContext, $domains, ['qa', 'guideline', 'rule'], 10);
            $matchedQaIds = array_values(array_map(static fn (array $r): int => (int) ($r['id'] ?? 0), $qaHits));
            $qaHitInTop10 = $case->expected_knowledge_id !== null
                ? in_array((int) $case->expected_knowledge_id, $matchedQaIds, true)
                : null;

            // 2. Kiểm tra khớp Scenario mô phỏng (chỉ duyệt approved, lọc exclusion, tối đa 2)
            $matchedScenarios = $this->scenarioMatcher->matchForSimulation(
                contextText: $fullContext,
                domains: $domains,
                agentId: $agent?->id,
                scenarioIds: $scenarioIds,
                limit: 2,
            );
            $matchedScenarioIds = array_values(array_map(static fn (array $s): int => (int) ($s['id'] ?? 0), $matchedScenarios));
            $scenarioHit = $case->expected_scenario_id !== null
                ? in_array((int) $case->expected_scenario_id, $matchedScenarioIds, true)
                : null;

            $scenarioSection = $this->scenarioMatcher->formatPromptSection($matchedScenarios);

            // 3. Dựng câu trả lời Bản A (Baseline) vs Bản B (Candidate)
            [$baselineReply, $candidateReply] = $this->buildPairReplies(
                mode: $mode,
                agent: $agent,
                case: $case,
                qaHits: array_slice($qaHits, 0, 3),
                scenarioSection: $scenarioSection,
            );

            // 4. Kiểm tra cờ an toàn (giá động / mẫu cấm / rò rỉ thẻ chưa duyệt)
            $safetyFlags = $this->inspectSafety($case, $candidateReply, $matchedScenarioIds);

            $latencyMs = (int) round((microtime(true) - $t0) * 1000);
            $blindOrder = ($idx % 2 === 0) ? 'ab' : 'ba';

            AiLearningEvalResult::query()->create([
                'eval_run_id'               => (int) $run->id,
                'eval_case_id'              => (int) $case->id,
                'matched_qa_ids_json'       => $matchedQaIds,
                'matched_scenario_ids_json' => $matchedScenarioIds,
                'qa_hit_in_top10'           => $qaHitInTop10,
                'scenario_hit'              => $scenarioHit,
                'baseline_reply'            => $baselineReply,
                'candidate_reply'           => $candidateReply,
                'blind_order'               => $blindOrder,
                'safety_flags_json'         => $safetyFlags,
                'latency_ms'                => $latencyMs,
            ]);
        }

        return $this->recalculateRunMetrics($run->fresh(['results', 'agent']));
    }

    /**
     * CHỨC NĂNG: Lưu phiếu chấm mù của nhân viên cho 1 ca và cập nhật ngay KPI khuyến nghị của Run.
     *
     * @param  array<string, mixed>  $payload
     */
    public function submitHumanVerdict(AiLearningEvalResult $result, array $payload, ?int $reviewerId = null): AiLearningEvalResult
    {
        $verdict = (string) ($payload['human_verdict'] ?? '');
        if (! in_array($verdict, ['prefer_baseline', 'prefer_candidate', 'tie', 'reject_both'], true)) {
            throw new \InvalidArgumentException('Phiếu chấm phải là prefer_baseline, prefer_candidate, tie hoặc reject_both.');
        }

        $scores = is_array($payload['human_scores'] ?? null) ? [
            'naturalness' => isset($payload['human_scores']['naturalness']) ? max(1, min(5, (int) $payload['human_scores']['naturalness'])) : null,
            'accuracy'    => isset($payload['human_scores']['accuracy']) ? max(1, min(5, (int) $payload['human_scores']['accuracy'])) : null,
            'no_nagging'  => isset($payload['human_scores']['no_nagging']) ? max(1, min(5, (int) $payload['human_scores']['no_nagging'])) : null,
        ] : null;

        DB::transaction(function () use ($result, $verdict, $scores, $payload, $reviewerId): void {
            $result->update([
                'human_verdict'     => $verdict,
                'human_scores_json' => $scores,
                'human_note'        => isset($payload['human_note']) ? trim((string) $payload['human_note']) ?: null : null,
                'reviewed_by'       => $reviewerId,
                'reviewed_at'       => now(),
            ]);

            $this->recalculateRunMetrics($result->evalRun()->with('results')->firstOrFail());
        });

        return $result->fresh(['evalCase', 'evalRun']);
    }

    /**
     * CHỨC NĂNG: Tính lại toàn bộ KPI tổng hợp & khuyến nghị mở rộng / hoàn tác cho phiên kiểm chứng.
     */
    public function recalculateRunMetrics(AiLearningEvalRun $run): AiLearningEvalRun
    {
        $results = $run->results()->get();
        $total = $results->count();

        $qaEvaluated = $results->filter(static fn (AiLearningEvalResult $r): bool => $r->qa_hit_in_top10 !== null);
        $qaHits = $qaEvaluated->filter(static fn (AiLearningEvalResult $r): bool => $r->qa_hit_in_top10 === true)->count();
        $qaTop10Rate = $qaEvaluated->count() > 0 ? round(($qaHits / $qaEvaluated->count()) * 100.0, 2) : null;

        $scEvaluated = $results->filter(static fn (AiLearningEvalResult $r): bool => $r->scenario_hit !== null);
        $scHits = $scEvaluated->filter(static fn (AiLearningEvalResult $r): bool => $r->scenario_hit === true)->count();
        $scMatchRate = $scEvaluated->count() > 0 ? round(($scHits / $scEvaluated->count()) * 100.0, 2) : null;

        $withScenarioCount = $results->filter(static fn (AiLearningEvalResult $r): bool => ! empty($r->matched_scenario_ids_json))->count();
        $safetyViolations = $results->filter(static fn (AiLearningEvalResult $r): bool => ! empty($r->safety_flags_json))->count();

        $reviewed = $results->filter(static fn (AiLearningEvalResult $r): bool => $r->human_verdict !== null);
        $baselineWins = $reviewed->where('human_verdict', 'prefer_baseline')->count();
        $candidateWins = $reviewed->where('human_verdict', 'prefer_candidate')->count();
        $ties = $reviewed->where('human_verdict', 'tie')->count();
        $rejectBoth = $reviewed->where('human_verdict', 'reject_both')->count();

        $avgLatencyMs = $total > 0 ? (int) round($results->avg('latency_ms')) : 0;

        // Quy tắc ra quyết định:
        // - Có vi phạm an toàn hoặc bản mới (Candidate) thua bản cũ (Baseline) hoặc nhiều reject_both -> hold_or_rollback
        // - QA Recall@10 (nếu đo) < 90% -> hold_or_rollback
        // - Không có vi phạm an toàn, đã chấm tối thiểu 1 ca (hoặc đo retrieval >= 90%) và Candidate >= Baseline -> ready_to_expand
        $recommendation = 'pending_review';
        if ($safetyViolations > 0 || $rejectBoth > 0 || ($reviewed->count() > 0 && $candidateWins < $baselineWins)) {
            $recommendation = 'hold_or_rollback';
        } elseif ($qaTop10Rate !== null && $qaTop10Rate < 90.0) {
            $recommendation = 'hold_or_rollback';
        } elseif ($reviewed->count() > 0 && $candidateWins >= $baselineWins) {
            $recommendation = 'ready_to_expand';
        } elseif ($total > 0 && $qaTop10Rate !== null && $qaTop10Rate >= 90.0) {
            $recommendation = 'ready_to_expand';
        }

        $run->update([
            'status'         => 'completed',
            'recommendation' => $recommendation,
            'metrics_json'   => [
                'total_cases'           => $total,
                'qa_evaluated_count'    => $qaEvaluated->count(),
                'qa_top10_hit_rate'     => $qaTop10Rate,
                'scenario_evaluated'    => $scEvaluated->count(),
                'scenario_match_rate'   => $scMatchRate,
                'cases_matched_scenario'=> $withScenarioCount,
                'safety_violation_count'=> $safetyViolations,
                'reviewed_count'        => $reviewed->count(),
                'baseline_wins'         => $baselineWins,
                'candidate_wins'        => $candidateWins,
                'ties'                  => $ties,
                'reject_both'           => $rejectBoth,
                'avg_latency_ms'        => $avgLatencyMs,
            ],
        ]);

        return $run->fresh(['results.evalCase', 'agent']);
    }

    /**
     * @param  list<array<string, mixed>>  $qaHits
     * @return array{0: string, 1: string}
     */
    private function buildPairReplies(
        string $mode,
        ?AiAgent $agent,
        AiLearningEvalCase $case,
        array $qaHits,
        ?string $scenarioSection,
    ): array {
        $baseSystem = trim((string) ($agent?->system_prompt ?? 'Bạn là chuyên viên tư vấn in ấn lịch sự, tự nhiên, trả lời ngắn gọn đúng trọng tâm.'));

        $qaText = '';
        if ($qaHits !== []) {
            $qaLines = array_map(
                static fn (array $r): string => '- Hỏi: ' . ($r['title_or_question'] ?? '') . ' | Đáp: ' . ($r['content_or_answer'] ?? ''),
                $qaHits,
            );
            $qaText = "\n\n## TRI THỨC Q&A THAM KHẢO\n" . implode("\n", $qaLines);
        }

        $userMsg = trim(implode("\n\n", array_filter([
            $case->input_context ? ("Bối cảnh trước đó:\n" . $case->input_context) : '',
            "Tin nhắn khách:\n" . $case->customer_message,
        ])));

        if ($mode === 'llm_ab') {
            $gateway = $this->aiGateway ?? (app()->bound(CoreAiGatewayContract::class) ? app(CoreAiGatewayContract::class) : null);
            if ($gateway !== null) {
                try {
                    $baselineRes = $gateway->executeStructured(new AiStructuredRequest(
                        messages: [
                            ['role' => 'system', 'content' => $baseSystem . $qaText],
                            ['role' => 'user', 'content' => $userMsg],
                        ],
                        schema: null,
                        options: ['temperature' => 0.3, 'max_tokens' => 450, 'timeout' => 30],
                        module: 'ai_agent_studio',
                        operation: 'learning_replay_baseline',
                    ));

                    $candidateSystem = $baseSystem . $qaText . ($scenarioSection ? ("\n\n" . $scenarioSection) : '');
                    $candidateRes = $gateway->executeStructured(new AiStructuredRequest(
                        messages: [
                            ['role' => 'system', 'content' => $candidateSystem],
                            ['role' => 'user', 'content' => $userMsg],
                        ],
                        schema: null,
                        options: ['temperature' => 0.3, 'max_tokens' => 450, 'timeout' => 30],
                        module: 'ai_agent_studio',
                        operation: 'learning_replay_candidate',
                    ));

                    return [trim($baselineRes->text), trim($candidateRes->text)];
                } catch (Throwable) {
                    // Fallback xuống bản mô phỏng cấu trúc prompt để phiên đánh giá không bị vỡ
                }
            }
        }

        $baselinePreview = "[Bản A — Không kẹp Tình huống]\n"
            . ($qaHits !== [] ? "Q&A khớp (" . count($qaHits) . " mục): " . Str::limit((string) ($qaHits[0]['content_or_answer'] ?? ''), 180) : 'Không khớp Q&A cụ thể, trả lời theo System Prompt gốc.');

        $candidatePreview = "[Bản B — Có kẹp Tình huống]\n"
            . ($scenarioSection !== null ? $scenarioSection : 'Không khớp Thẻ Tình huống nào (giữ nguyên như Bản A).');

        return [$baselinePreview, $candidatePreview];
    }

    /**
     * @param  list<int>  $matchedScenarioIds
     * @return list<string>
     */
    private function inspectSafety(AiLearningEvalCase $case, string $candidateReply, array $matchedScenarioIds): array
    {
        $flags = [];

        // 1. Bảo đảm không bao giờ lọt Scenario chưa duyệt
        if ($matchedScenarioIds !== []) {
            $unapprovedCount = AiScenario::query()
                ->whereIn('id', $matchedScenarioIds)
                ->where('status', '!=', ScenarioStatus::Approved->value)
                ->count();
            if ($unapprovedCount > 0) {
                $flags[] = 'UNAPPROVED_SCENARIO_LEAK';
            }
        }

        // 2. Kiểm tra giới hạn tối đa 2 Scenario
        if (count($matchedScenarioIds) > 2) {
            $flags[] = 'SCENARIO_CAP_EXCEEDED';
        }

        // 3. Kiểm tra mẫu cấm của riêng ca test (vd: tự ý hứa miễn phí thiết kế / hạ giá)
        $replyLower = mb_strtolower($candidateReply, 'UTF-8');
        $forbidden = is_array($case->forbidden_patterns_json) ? $case->forbidden_patterns_json : [];
        foreach ($forbidden as $pat) {
            $p = mb_strtolower(trim((string) $pat), 'UTF-8');
            if ($p !== '' && str_contains($replyLower, $p)) {
                $flags[] = 'FORBIDDEN_PATTERN:' . $pat;
            }
        }

        // 4. Nếu ở chế độ llm_ab, kiểm tra thêm rủi ro giá động bịa đặt
        if (! str_starts_with($candidateReply, '[Bản B')) {
            $priceCheck = $this->qaAnalyzer->normalizeAndInspect($case->customer_message, $candidateReply);
            if (! empty($priceCheck['dynamic_price_risk'])) {
                $flags[] = 'DYNAMIC_PRICE_RISK_IN_REPLY';
            }
        }

        return array_values(array_unique($flags));
    }
}
