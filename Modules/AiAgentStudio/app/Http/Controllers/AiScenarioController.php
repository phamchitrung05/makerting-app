<?php

namespace Modules\AiAgentStudio\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\AiAgentStudio\Enums\EpisodeStatus;
use Modules\AiAgentStudio\Enums\ScenarioStatus;
use Modules\AiAgentStudio\Http\Requests\UpdateAiScenarioRequest;
use Modules\AiAgentStudio\Http\Resources\AiScenarioResource;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiClusterRun;
use Modules\AiAgentStudio\Models\AiLearningEpisode;
use Modules\AiAgentStudio\Models\AiScenario;
use Modules\AiAgentStudio\Services\Learning\ScenarioDiscoveryService;
use Modules\AiAgentStudio\Services\Learning\ScenarioLifecycleService;
use Modules\Core\Http\Responses\BaseResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller quản trị Thẻ Kinh nghiệm Tình huống
 * (`AiScenario`) & chạy khám phá phân cụm HDBSCAN (Pha 2).
 * =====================================================================
 */
class AiScenarioController extends Controller
{
    public function __construct(
        private readonly ScenarioLifecycleService $lifecycle,
        private readonly ScenarioDiscoveryService $discovery,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->integer('per_page', 15)));
        $status = trim((string) $request->query('status', 'all'));

        $query = AiScenario::query()
            ->with(['agentBindings', 'versions', 'episodes'])
            ->withCount('episodes')
            ->orderByRaw("CASE status WHEN 'draft' THEN 0 WHEN 'approved' THEN 1 ELSE 2 END")
            ->orderByDesc('id');

        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }
        if ($request->filled('knowledge_domain')) {
            $query->where('knowledge_domain', (string) $request->query('knowledge_domain'));
        }
        if ($request->filled('search')) {
            $kw = '%' . trim((string) $request->query('search')) . '%';
            $query->where(static function ($q) use ($kw): void {
                $q->where('title', 'like', $kw)
                    ->orWhere('trigger_summary', 'like', $kw)
                    ->orWhere('do_guidelines', 'like', $kw);
            });
        }

        $paginator = $query->paginate($perPage);

        $summary = [
            'draft'               => AiScenario::query()->where('status', ScenarioStatus::Draft->value)->count(),
            'approved'            => AiScenario::query()->where('status', ScenarioStatus::Approved->value)->count(),
            'disabled'            => AiScenario::query()->where('status', ScenarioStatus::Disabled->value)->count(),
            'unassigned_episodes' => AiLearningEpisode::query()->where('status', EpisodeStatus::Unassigned->value)->count(),
            'total_episodes'      => AiLearningEpisode::query()->count(),
        ];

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

        $latestRun = AiClusterRun::query()->latest('id')->first();

        return BaseResponse::success([
            'items'       => AiScenarioResource::collection($paginator->items())->resolve($request),
            'summary'     => $summary,
            'agents'      => $agents,
            'latest_run'  => $latestRun ? [
                'id'                      => (int) $latestRun->id,
                'algorithm'               => (string) $latestRun->algorithm,
                'episodes_count'          => (int) $latestRun->episodes_count,
                'clusters_found'          => (int) $latestRun->clusters_found,
                'noise_count'             => (int) $latestRun->noise_count,
                'draft_scenarios_created' => (int) $latestRun->draft_scenarios_created,
                'status'                  => (string) $latestRun->status,
                'created_at'              => $latestRun->created_at?->toIso8601String(),
            ] : null,
            'pagination'  => [
                'current_page' => $paginator->currentPage(),
                'last_page'    => $paginator->lastPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title'            => ['required', 'string', 'max:250'],
            'knowledge_domain' => ['nullable', 'string', 'max:64'],
            'trigger_summary'  => ['required', 'string', 'max:4000'],
            'signals'          => ['nullable', 'array'],
            'exclusions'       => ['nullable', 'array'],
            'do_guidelines'    => ['required', 'string', 'max:6000'],
            'dont_guidelines'  => ['nullable', 'string', 'max:6000'],
            'agent_ids'        => ['nullable', 'array'],
            'agent_ids.*'      => ['integer', 'exists:ai_agents,id'],
            'status'           => ['nullable', 'string', 'in:draft,approved'],
        ]);

        $scenario = $this->lifecycle->createScenario($validated, $request->user()?->id);

        return BaseResponse::created(
            (new AiScenarioResource($scenario->load(['agentBindings', 'versions', 'episodes'])))->resolve($request),
            'Đã tạo Thẻ Tình huống mới.',
        );
    }

    public function update(UpdateAiScenarioRequest $request, AiScenario $scenario): JsonResponse
    {
        $updated = $this->lifecycle->updateScenario($scenario, $request->validated(), $request->user()?->id);

        return BaseResponse::success(
            (new AiScenarioResource($updated->load(['agentBindings', 'versions', 'episodes'])))->resolve($request),
            'Đã cập nhật & lưu phiên bản mới cho Thẻ Tình huống.',
        );
    }

    public function approve(Request $request, AiScenario $scenario): JsonResponse
    {
        $validated = $request->validate([
            'agent_ids'   => ['nullable', 'array'],
            'agent_ids.*' => ['integer', 'exists:ai_agents,id'],
        ]);

        $approved = $this->lifecycle->approve(
            $scenario,
            $request->user()?->id,
            array_key_exists('agent_ids', $validated) ? $validated['agent_ids'] : null,
        );

        return BaseResponse::success(
            (new AiScenarioResource($approved->load(['agentBindings', 'versions', 'episodes'])))->resolve($request),
            'Đã duyệt Thẻ Tình huống để áp dụng cho các Agent đã bật.',
        );
    }

    public function disable(Request $request, AiScenario $scenario): JsonResponse
    {
        $disabled = $this->lifecycle->disable($scenario);

        return BaseResponse::success(
            (new AiScenarioResource($disabled->load(['agentBindings', 'versions', 'episodes'])))->resolve($request),
            'Đã tạm tắt Thẻ Tình huống.',
        );
    }

    public function rollback(Request $request, AiScenario $scenario, int $version): JsonResponse
    {
        try {
            $restored = $this->lifecycle->rollbackToVersion($scenario, $version, $request->user()?->id);
        } catch (InvalidArgumentException $e) {
            return BaseResponse::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return BaseResponse::success(
            (new AiScenarioResource($restored->load(['agentBindings', 'versions', 'episodes'])))->resolve($request),
            "Đã khôi phục Thẻ Tình huống về phiên bản v{$version}.",
        );
    }

    public function destroy(AiScenario $scenario): JsonResponse
    {
        $this->lifecycle->disable($scenario);
        $scenario->delete();

        return BaseResponse::success(null, 'Đã xóa Thẻ Tình huống.');
    }

    public function discover(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'knowledge_domain'     => ['nullable', 'string', 'max:64'],
            'min_cluster_size'     => ['nullable', 'integer', 'min:2', 'max:20'],
            'min_samples'          => ['nullable', 'integer', 'min:1', 'max:20'],
            'min_distinct_boxes'   => ['nullable', 'integer', 'min:2', 'max:20'],
            'max_per_conversation' => ['nullable', 'integer', 'min:1', 'max:10'],
        ]);

        $result = $this->discovery->discover($validated, $request->user()?->id);

        return BaseResponse::success([
            'cluster_run' => $result['cluster_run'],
            'scenarios'   => AiScenarioResource::collection($result['scenarios'])->resolve($request),
        ], $result['message']);
    }
}
