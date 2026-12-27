<?php

namespace Modules\AiAgentStudio\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiLearningEvalCase;
use Modules\AiAgentStudio\Models\AiLearningEvalResult;
use Modules\AiAgentStudio\Models\AiLearningEvalRun;
use Modules\AiAgentStudio\Models\AiScenario;
use Modules\AiAgentStudio\Services\Learning\LearningHealthDiagnosticsService;
use Modules\AiAgentStudio\Services\Learning\LearningReplayEvaluatorService;
use Modules\AiAgentStudio\Services\Learning\ScenarioLifecycleService;
use Modules\Core\Http\Responses\BaseResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller Kiểm chứng chất lượng Replay A/B, Chấm điểm
 * Mù, Rollback 1 chạm & Chẩn đoán Sức khỏe / Ngưỡng `pgvector` (Pha 3).
 * =====================================================================
 */
class AiLearningEvalController extends Controller
{
    public function __construct(
        private readonly LearningHealthDiagnosticsService $diagnostics,
        private readonly LearningReplayEvaluatorService $evaluator,
        private readonly ScenarioLifecycleService $scenarioLifecycle,
    ) {}

    public function health(): JsonResponse
    {
        return BaseResponse::success($this->diagnostics->inspect());
    }

    public function listCases(Request $request): JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->integer('per_page', 20)));
        $query = AiLearningEvalCase::query()->orderByDesc('id');

        if ($request->filled('knowledge_domain')) {
            $query->where('knowledge_domain', (string) $request->query('knowledge_domain'));
        }
        if ($request->filled('case_type')) {
            $query->where('case_type', (string) $request->query('case_type'));
        }

        $paginator = $query->paginate($perPage);

        $agents = AiAgent::query()
            ->active()
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'scenarios_enabled'])
            ->map(static fn (AiAgent $a): array => [
                'id'                => (int) $a->id,
                'code'              => (string) $a->code,
                'name'              => (string) $a->name,
                'scenarios_enabled' => (bool) $a->scenarios_enabled,
            ])
            ->values()
            ->all();

        $approvedScenarios = AiScenario::query()
            ->approved()
            ->with('versions')
            ->orderByDesc('id')
            ->get()
            ->map(static fn (AiScenario $s): array => [
                'id'                    => (int) $s->id,
                'code'                  => (string) $s->code,
                'title'                 => (string) $s->title,
                'active_version_number' => (int) $s->active_version_number,
                'versions'              => $s->versions->map(static fn ($v): array => [
                    'version_number' => (int) $v->version_number,
                    'change_note'    => $v->change_note,
                    'created_at'     => $v->created_at?->toIso8601String(),
                ])->values()->all(),
            ])
            ->values()
            ->all();

        return BaseResponse::success([
            'items'              => $paginator->items(),
            'agents'             => $agents,
            'approved_scenarios' => $approvedScenarios,
            'pagination'         => [
                'current_page' => $paginator->currentPage(),
                'last_page'    => $paginator->lastPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
            ],
        ]);
    }

    public function storeCase(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title'                   => ['required', 'string', 'max:250'],
            'case_type'               => ['nullable', 'string', 'in:scenario_ab,qa_retrieval'],
            'knowledge_domain'        => ['nullable', 'string', 'max:64'],
            'input_context'           => ['nullable', 'string', 'max:4000'],
            'customer_message'        => ['required', 'string', 'max:4000'],
            'expected_behavior'       => ['nullable', 'string', 'max:4000'],
            'forbidden_patterns_json' => ['nullable', 'array'],
            'expected_knowledge_id'   => ['nullable', 'integer'],
            'expected_scenario_id'    => ['nullable', 'integer'],
            'is_active'               => ['nullable', 'boolean'],
        ]);

        $case = AiLearningEvalCase::query()->create(array_merge([
            'case_type'        => 'scenario_ab',
            'knowledge_domain' => 'chuyen_mon_tu_van',
            'is_active'        => true,
            'created_by'       => $request->user()?->id,
        ], $validated));

        return BaseResponse::created($case, 'Đã thêm ca kiểm thử mới.');
    }

    public function updateCase(Request $request, AiLearningEvalCase $case): JsonResponse
    {
        $validated = $request->validate([
            'title'                   => ['sometimes', 'string', 'max:250'],
            'case_type'               => ['sometimes', 'string', 'in:scenario_ab,qa_retrieval'],
            'input_context'           => ['nullable', 'string', 'max:4000'],
            'customer_message'        => ['sometimes', 'string', 'max:4000'],
            'expected_behavior'       => ['nullable', 'string', 'max:4000'],
            'forbidden_patterns_json' => ['nullable', 'array'],
            'expected_knowledge_id'   => ['nullable', 'integer'],
            'expected_scenario_id'    => ['nullable', 'integer'],
            'is_active'               => ['sometimes', 'boolean'],
        ]);

        $case->update($validated);

        return BaseResponse::success($case->fresh(), 'Đã cập nhật ca kiểm thử.');
    }

    public function destroyCase(AiLearningEvalCase $case): JsonResponse
    {
        $case->delete();

        return BaseResponse::success(['deleted' => true], 'Đã xóa ca kiểm thử.');
    }

    public function seedCases(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'knowledge_domain' => ['nullable', 'string', 'max:64'],
            'limit'            => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $res = $this->evaluator->seedCasesFromEpisodes(
            domain: (string) ($validated['knowledge_domain'] ?? 'chuyen_mon_tu_van'),
            limit: (int) ($validated['limit'] ?? 20),
            userId: $request->user()?->id,
        );

        return BaseResponse::success(
            [
                'created_count' => $res['created_count'],
                'skipped_count' => $res['skipped_count'],
            ],
            "Đã trích thêm {$res['created_count']} ca kiểm thử từ lịch sử tình huống thực tế.",
        );
    }

    public function listRuns(Request $request): JsonResponse
    {
        $perPage = max(1, min(50, (int) $request->integer('per_page', 15)));
        $paginator = AiLearningEvalRun::query()
            ->with('agent:id,code,name,scenarios_enabled')
            ->latest('id')
            ->paginate($perPage);

        return BaseResponse::success([
            'items'      => $paginator->items(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page'    => $paginator->lastPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
            ],
        ]);
    }

    public function startRun(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name'             => ['nullable', 'string', 'max:200'],
            'ai_agent_id'      => ['nullable', 'integer', 'exists:ai_agents,id'],
            'knowledge_domain' => ['nullable', 'string', 'max:64'],
            'mode'             => ['nullable', 'string', 'in:prompt_only,llm_ab'],
            'scenario_ids'     => ['nullable', 'array'],
            'scenario_ids.*'   => ['integer'],
            'case_ids'         => ['nullable', 'array'],
            'case_ids.*'       => ['integer'],
            'limit'            => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $run = $this->evaluator->runReplay($validated, $request->user()?->id);

        return BaseResponse::created($this->serializeRunDetail($run), 'Đã hoàn tất phiên Replay A/B.');
    }

    public function showRun(AiLearningEvalRun $run): JsonResponse
    {
        $run->load(['agent:id,code,name,scenarios_enabled', 'results.evalCase']);

        return BaseResponse::success($this->serializeRunDetail($run));
    }

    public function submitVerdict(Request $request, AiLearningEvalResult $result): JsonResponse
    {
        $validated = $request->validate([
            'human_verdict'            => ['required', 'string', 'in:prefer_baseline,prefer_candidate,tie,reject_both'],
            'human_scores'             => ['nullable', 'array'],
            'human_scores.naturalness' => ['nullable', 'integer', 'min:1', 'max:5'],
            'human_scores.accuracy'    => ['nullable', 'integer', 'min:1', 'max:5'],
            'human_scores.no_nagging'  => ['nullable', 'integer', 'min:1', 'max:5'],
            'human_note'               => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $updated = $this->evaluator->submitHumanVerdict($result, $validated, $request->user()?->id);
        } catch (InvalidArgumentException $e) {
            return BaseResponse::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return BaseResponse::success([
            'result' => $updated,
            'run'    => $updated->evalRun,
        ], 'Đã lưu phiếu chấm mù & cập nhật khuyến nghị.');
    }

    public function quickRollbackScenario(Request $request, AiScenario $scenario): JsonResponse
    {
        $validated = $request->validate([
            'target_version' => ['nullable', 'integer', 'min:1'],
            'action'         => ['nullable', 'string', 'in:rollback,disable'],
        ]);

        $action = (string) ($validated['action'] ?? 'rollback');
        if ($action === 'disable') {
            $disabled = $this->scenarioLifecycle->disable($scenario);

            return BaseResponse::success($disabled, "Đã tắt khẩn cấp Thẻ Tình huống {$disabled->code}.");
        }

        $targetVersion = isset($validated['target_version'])
            ? (int) $validated['target_version']
            : max(1, (int) $scenario->active_version_number - 1);

        try {
            $restored = $this->scenarioLifecycle->rollbackToVersion($scenario, $targetVersion, $request->user()?->id);
        } catch (InvalidArgumentException $e) {
            return BaseResponse::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return BaseResponse::success(
            $restored->load('versions'),
            "Đã hoàn tác nhanh Thẻ Tình huống {$restored->code} về phiên bản v{$targetVersion}.",
        );
    }

    /** @return array<string, mixed> */
    private function serializeRunDetail(AiLearningEvalRun $run): array
    {
        return [
            'id'                   => (int) $run->id,
            'name'                 => (string) $run->name,
            'ai_agent_id'          => $run->ai_agent_id,
            'agent'                => $run->agent,
            'knowledge_domain'     => (string) $run->knowledge_domain,
            'mode'                 => (string) $run->mode,
            'status'               => (string) $run->status,
            'recommendation'       => (string) $run->recommendation,
            'scenario_ids'         => $run->scenario_ids_json ?? [],
            'config_snapshot'      => $run->config_snapshot_json ?? [],
            'metrics'              => $run->metrics_json ?? [],
            'created_at'           => $run->created_at?->toIso8601String(),
            'results'              => $run->results->map(static fn (AiLearningEvalResult $r): array => [
                'id'                   => (int) $r->id,
                'eval_case_id'         => (int) $r->eval_case_id,
                'case'                 => $r->evalCase ? [
                    'id'                => (int) $r->evalCase->id,
                    'title'             => (string) $r->evalCase->title,
                    'case_type'         => (string) $r->evalCase->case_type,
                    'input_context'     => $r->evalCase->input_context,
                    'customer_message'  => (string) $r->evalCase->customer_message,
                    'expected_behavior' => $r->evalCase->expected_behavior,
                ] : null,
                'matched_qa_ids'       => $r->matched_qa_ids_json ?? [],
                'matched_scenario_ids' => $r->matched_scenario_ids_json ?? [],
                'qa_hit_in_top10'      => $r->qa_hit_in_top10,
                'scenario_hit'         => $r->scenario_hit,
                'baseline_reply'       => $r->baseline_reply,
                'candidate_reply'      => $r->candidate_reply,
                'blind_order'          => (string) $r->blind_order,
                'human_verdict'        => $r->human_verdict,
                'human_scores'         => $r->human_scores_json,
                'human_note'           => $r->human_note,
                'safety_flags'         => $r->safety_flags_json ?? [],
                'latency_ms'           => (int) $r->latency_ms,
            ])->values()->all(),
        ];
    }
}
