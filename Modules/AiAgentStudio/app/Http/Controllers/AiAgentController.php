<?php

namespace Modules\AiAgentStudio\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\Enums\KnowledgeDomain;
use Modules\AiAgentStudio\Http\Requests\RunAiAgentRequest;
use Modules\AiAgentStudio\Http\Requests\StoreAiAgentRequest;
use Modules\AiAgentStudio\Http\Requests\UpdateAiAgentRequest;
use Modules\AiAgentStudio\Http\Resources\AiAgentResource;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Services\AgentPresetSyncService;
use Modules\AiAgentStudio\Services\AgentSkillSyncService;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Symfony\Component\HttpFoundation\Response;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: CRUD AI Agent, liệt kê Tools/Options, Sync Preset & Run.
 * =====================================================================
 *
 * Bộ endpoint Admin chuẩn `BaseResponse` cho Tầng 3 (`AiAgentStudio`):
 * - `index()`       : phân trang `VDataTableServer` lọc theo scope/active/system/search.
 * - `options()`     : danh sách Agent active, `module_scopes` và KPI summary cho UI.
 * - `tools()`       : danh sách Tool từ `AgentToolRegistryContract` gom theo module.
 * - `syncPresets()` : đồng bộ Preset từ `AgentPresetRegistry` vào bảng `ai_agents`.
 * - `show()`        : chi tiết 1 Agent kèm provider, model, slug, executions_count.
 * - `store()`       : tạo Agent mới (`is_system = false`).
 * - `update()`      : cập nhật partial + tăng `version` (khóa `code` khi `is_system`).
 * - `destroy()`     : xóa Agent (chặn 422 nếu `is_system = true`).
 * - `duplicate()`   : nhân bản nhanh thành Agent custom mới.
 * - `run()`         : chạy thử Agent (`mode=sync` -> 200; `mode=async` -> 202 TaskCenter).
 * =====================================================================
 */
class AiAgentController extends Controller
{
    protected const SCOPE_LABELS = [
        AiAgent::SCOPE_GENERAL => 'Đa năng (Chung)',
        AiAgent::SCOPE_WRITING_STYLE => 'DNA Văn phong',
        AiAgent::SCOPE_VISUAL_STYLE => 'DNA Hình ảnh',
        AiAgent::SCOPE_YOUTUBE => 'YouTube Intelligence',
        AiAgent::SCOPE_BLOG => 'Blog & SEO',
        AiAgent::SCOPE_VIDEO => 'Video Studio',
        AiAgent::SCOPE_SOCIAL => 'Mạng xã hội',
        AiAgent::SCOPE_OMNI_INBOX => 'OmniInbox (Tư vấn Chat)',
    ];

    public function __construct(
        protected AgentToolRegistryContract $toolRegistry,
        protected AgentPresetSyncService $presetSync,
        protected AgentSkillSyncService $skillSync,
        protected AgentStudioRunner $runner,
    ) {}

    /**
     * GET /api/v1/admin/ai-agent-studio/agents
     * INPUT: Request (search, module_scope, is_active, is_system, itemsPerPage, sortBy, orderBy).
     * OUTPUT: BaseResponse::dataTable items=AiAgentResource.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->integer('itemsPerPage', $request->integer('per_page', 15))));
        $search = trim((string) $request->query('search', ''));
        $scope = trim((string) $request->query('module_scope', ''));
        $isActive = $request->query('is_active');
        $isSystem = $request->query('is_system');

        $allowedSorts = ['name', 'code', 'module_scope', 'is_active', 'version', 'created_at', 'updated_at'];
        $sortBy = (string) $request->query('sortBy', 'updated_at');
        if (! in_array($sortBy, $allowedSorts, true)) {
            $sortBy = 'updated_at';
        }
        $orderBy = strtolower((string) $request->query('orderBy', 'desc')) === 'asc' ? 'asc' : 'desc';

        $query = AiAgent::query()
            ->with(['provider', 'model', 'slug'])
            ->withCount('executions')
            ->when($search !== '', fn ($q) => $q->where(function ($w) use ($search): void {
                $w->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            }))
            ->when($scope !== '', fn ($q) => $q->where('module_scope', $scope))
            ->when($isActive !== null && $isActive !== '', fn ($q) => $q->where('is_active', filter_var($isActive, FILTER_VALIDATE_BOOLEAN)))
            ->when($isSystem !== null && $isSystem !== '', fn ($q) => $q->where('is_system', filter_var($isSystem, FILTER_VALIDATE_BOOLEAN)))
            ->orderBy($sortBy, $orderBy);

        $paginator = $query->paginate($perPage)->appends($request->query());

        return BaseResponse::dataTable(
            $paginator->setCollection(
                AiAgentResource::collection($paginator->getCollection())->collection
            )
        );
    }

    /**
     * GET /api/v1/admin/ai-agent-studio/agents/options
     * INPUT: Request (?module_scope).
     * OUTPUT: BaseResponse::success {agents, module_scopes, summary}.
     */
    public function options(Request $request): JsonResponse
    {
        $scope = trim((string) $request->query('module_scope', ''));

        $agents = AiAgent::query()
            ->active()
            ->when($scope !== '', fn ($q) => $q->forModule($scope))
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'module_scope', 'is_system'])
            ->map(fn (AiAgent $agent): array => [
                'id' => $agent->id,
                'code' => $agent->code,
                'name' => $agent->name,
                'module_scope' => $agent->module_scope,
                'is_system' => (bool) $agent->is_system,
            ])
            ->values()
            ->all();

        $moduleScopes = [];
        foreach (AiAgent::MODULE_SCOPES as $value) {
            $moduleScopes[] = [
                'value' => $value,
                'label' => self::SCOPE_LABELS[$value] ?? $value,
            ];
        }

        $total = AiAgent::query()->count();
        $active = AiAgent::query()->where('is_active', true)->count();
        $system = AiAgent::query()->where('is_system', true)->count();

        return BaseResponse::success([
            'agents' => $agents,
            'module_scopes' => $moduleScopes,
            'knowledge_domains' => KnowledgeDomain::options(),
            'summary' => [
                'total' => $total,
                'active' => $active,
                'system' => $system,
                'custom' => max(0, $total - $system),
            ],
        ]);
    }

    /**
     * GET /api/v1/admin/ai-agent-studio/tools
     * INPUT: không. OUTPUT: BaseResponse::success {items, grouped}.
     */
    public function tools(): JsonResponse
    {
        $items = $this->toolRegistry->toMetadataList();
        $grouped = [];

        foreach ($items as $item) {
            $module = (string) ($item['module'] ?? 'general');
            $grouped[$module][] = $item;
        }
        ksort($grouped);

        return BaseResponse::success([
            'items' => $items,
            'grouped' => $grouped,
        ]);
    }

    /**
     * POST /api/v1/admin/ai-agent-studio/agents/sync-presets
     * INPUT: Request (?overwrite=bool). OUTPUT: BaseResponse::success thống kê đồng bộ.
     */
    public function syncPresets(Request $request): JsonResponse
    {
        $overwrite = $request->boolean('overwrite', false);
        $skillStats = $this->skillSync->syncAll(overwriteCustomized: $overwrite);
        $stats = $this->presetSync->syncAll(overwriteCustomized: $overwrite);
        $stats['skills'] = $skillStats;

        return BaseResponse::success($stats, 'Đồng bộ Agent & Skill hệ thống thành công');
    }

    /**
     * GET /api/v1/admin/ai-agent-studio/agents/{ai_agent}
     * INPUT: AiAgent. OUTPUT: BaseResponse::success AiAgentResource.
     */
    public function show(AiAgent $aiAgent): JsonResponse
    {
        $aiAgent->load(['provider', 'model', 'slug'])->loadCount('executions');

        return BaseResponse::success(new AiAgentResource($aiAgent));
    }

    /**
     * POST /api/v1/admin/ai-agent-studio/agents
     * INPUT: StoreAiAgentRequest. OUTPUT: BaseResponse::created AiAgentResource.
     */
    public function store(StoreAiAgentRequest $request): JsonResponse
    {
        $data = $request->validated();
        $userId = auth()->id();

        $agent = AiAgent::create([
            'code' => $data['code'],
            'name' => $data['name'],
            'module_scope' => $data['module_scope'] ?? AiAgent::SCOPE_GENERAL,
            'description' => $data['description'] ?? null,
            'system_prompt' => $data['system_prompt'],
            'ai_provider_id' => $data['ai_provider_id'] ?? null,
            'ai_model_id' => $data['ai_model_id'] ?? null,
            'temperature' => $data['temperature'] ?? config('aiagentstudio.default_temperature', 0.40),
            'max_steps' => $data['max_steps'] ?? config('aiagentstudio.default_max_steps', 6),
            'max_tokens' => $data['max_tokens'] ?? config('aiagentstudio.default_max_tokens', 4096),
            'enabled_tools_json' => array_values(array_unique($data['enabled_tools_json'] ?? [])),
            'enabled_skills_json' => array_values(array_unique($data['enabled_skills_json'] ?? [])),
            'allowed_knowledge_domains_json' => ! empty($data['allowed_knowledge_domains_json'])
                ? array_values(array_unique($data['allowed_knowledge_domains_json']))
                : null,
            'output_schema_json' => $data['output_schema_json'] ?? null,
            'is_system' => false,
            'is_active' => $data['is_active'] ?? true,
            'version' => 1,
            'created_by' => $userId,
            'updated_by' => $userId,
        ]);

        $agent->load(['provider', 'model', 'slug'])->loadCount('executions');

        return BaseResponse::created(
            new AiAgentResource($agent),
            'Tạo AI Agent thành công'
        );
    }

    /**
     * PUT/PATCH /api/v1/admin/ai-agent-studio/agents/{ai_agent}
     * INPUT: UpdateAiAgentRequest, AiAgent. OUTPUT: BaseResponse::success AiAgentResource.
     */
    public function update(UpdateAiAgentRequest $request, AiAgent $aiAgent): JsonResponse
    {
        $data = $request->validated();

        if (array_key_exists('enabled_tools_json', $data)) {
            $data['enabled_tools_json'] = is_array($data['enabled_tools_json'])
                ? array_values(array_unique($data['enabled_tools_json']))
                : [];
        }

        if (array_key_exists('enabled_skills_json', $data)) {
            $data['enabled_skills_json'] = is_array($data['enabled_skills_json'])
                ? array_values(array_unique($data['enabled_skills_json']))
                : [];
        }

        if (array_key_exists('allowed_knowledge_domains_json', $data)) {
            $domains = is_array($data['allowed_knowledge_domains_json'])
                ? array_values(array_unique($data['allowed_knowledge_domains_json']))
                : [];
            $data['allowed_knowledge_domains_json'] = $domains !== [] ? $domains : null;
        }

        $aiAgent->fill($data);
        $aiAgent->version = ((int) $aiAgent->version) + 1;
        $aiAgent->updated_by = auth()->id();
        $aiAgent->save();

        $aiAgent->load(['provider', 'model', 'slug'])->loadCount('executions');

        return BaseResponse::success(
            new AiAgentResource($aiAgent),
            'Cập nhật AI Agent thành công'
        );
    }

    /**
     * DELETE /api/v1/admin/ai-agent-studio/agents/{ai_agent}
     * INPUT: AiAgent. OUTPUT: 422 nếu is_system=true, ngược lại 200 success.
     */
    public function destroy(AiAgent $aiAgent): JsonResponse
    {
        if ($aiAgent->is_system) {
            return BaseResponse::error(
                'Không thể xóa Agent hệ thống mặc định.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                ['is_system' => ['Agent hệ thống chỉ cho phép chỉnh sửa hoặc tạm tắt, không cho xóa cứng.']]
            );
        }

        $aiAgent->delete();

        return BaseResponse::success(null, 'Đã xóa AI Agent thành công');
    }

    /**
     * POST /api/v1/admin/ai-agent-studio/agents/{ai_agent}/duplicate
     * INPUT: AiAgent. OUTPUT: BaseResponse::created bản sao custom (is_system=false).
     */
    public function duplicate(AiAgent $aiAgent): JsonResponse
    {
        $userId = auth()->id();
        $newCode = $this->generateUniqueCopyCode($aiAgent->code);

        $copy = AiAgent::create([
            'code' => $newCode,
            'name' => Str::limit($aiAgent->name, 145, '') . ' (Bản sao)',
            'module_scope' => $aiAgent->module_scope,
            'description' => $aiAgent->description,
            'system_prompt' => $aiAgent->system_prompt,
            'ai_provider_id' => $aiAgent->ai_provider_id,
            'ai_model_id' => $aiAgent->ai_model_id,
            'temperature' => $aiAgent->temperature,
            'max_steps' => $aiAgent->max_steps,
            'max_tokens' => $aiAgent->max_tokens,
            'enabled_tools_json' => $aiAgent->enabledTools(),
            'enabled_skills_json' => $aiAgent->enabledSkills(),
            'allowed_knowledge_domains_json' => $aiAgent->allowed_knowledge_domains_json,
            'output_schema_json' => $aiAgent->output_schema_json,
            'is_system' => false,
            'is_active' => $aiAgent->is_active,
            'version' => 1,
            'created_by' => $userId,
            'updated_by' => $userId,
        ]);

        $copy->load(['provider', 'model', 'slug'])->loadCount('executions');

        return BaseResponse::created(
            new AiAgentResource($copy),
            'Nhân bản AI Agent thành công'
        );
    }

    /**
     * POST /api/v1/admin/ai-agent-studio/agents/{ai_agent}/run
     * INPUT: RunAiAgentRequest, AiAgent.
     * OUTPUT: 200 (sync) hoặc 202 Accepted (async qua TaskCenter).
     */
    public function run(RunAiAgentRequest $request, AiAgent $aiAgent): JsonResponse
    {
        $data = $request->validated();
        $mode = (string) ($data['mode'] ?? 'sync');

        $input = new AgentRunInputDto(
            agentCodeOrId: $aiAgent->id,
            prompt: (string) $data['prompt'],
            attachments: [],
            context: new AgentExecutionContext(
                userId: auth()->id() !== null ? (int) auth()->id() : null,
                channelGroupId: isset($data['channel_group_id']) ? (int) $data['channel_group_id'] : null,
                conversationId: $data['conversation_id'] ?? null,
                variables: is_array($data['variables'] ?? null) ? $data['variables'] : [],
            ),
            overrideProviderKey: $data['override_provider_key'] ?? null,
            overrideModelId: $data['override_model_id'] ?? null,
            timeout: isset($data['timeout']) ? (int) $data['timeout'] : null,
            operation: 'studio_api_run',
        );

        try {
            if ($mode === 'async') {
                $taskRun = $this->runner->dispatchJob($input, $data['dedupe_key'] ?? null);

                return BaseResponse::accepted([
                    'task_run_id' => $taskRun->id,
                    'execution_id' => $taskRun->meta_json['execution_id'] ?? null,
                    'status' => $taskRun->status,
                    'agent_id' => $aiAgent->id,
                    'agent_code' => $aiAgent->code,
                ], 'Đã đưa AI Agent vào hàng đợi xử lý nền');
            }

            $result = $this->runner->runSync($input);

            return BaseResponse::success($result->toArray(), 'Thực thi AI Agent thành công');
        } catch (AiGatewayException $e) {
            $status = in_array($e->errorCode(), ['agent_not_found', 'agent_inactive', 'unsupported', 'validation', 'invalid_config'], true)
                ? Response::HTTP_UNPROCESSABLE_ENTITY
                : Response::HTTP_BAD_GATEWAY;

            return BaseResponse::error(
                $e->getMessage(),
                $status,
                [],
                ['error_code' => $e->errorCode()]
            );
        }
    }

    /**
     * CHỨC NĂNG: Sinh mã `code` duy nhất (<= 80 ký tự) khi nhân bản Agent.
     * INPUT: string $baseCode. OUTPUT: string.
     */
    protected function generateUniqueCopyCode(string $baseCode): string
    {
        $prefix = Str::limit($baseCode, 68, '');
        $candidate = $prefix . '_copy';
        $counter = 2;

        while (AiAgent::query()->where('code', $candidate)->exists()) {
            $candidate = Str::limit($baseCode, 64, '') . '_copy_' . $counter;
            $counter++;
        }

        return $candidate;
    }
}
