<?php

namespace Modules\AiAgentStudio\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\Http\Requests\RunAiAgentRequest;
use Modules\AiAgentStudio\Http\Requests\StoreAiAgentRequest;
use Modules\AiAgentStudio\Http\Requests\UpdateAiAgentRequest;
use Modules\AiAgentStudio\Http\Resources\AiAgentResource;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Symfony\Component\HttpFoundation\Response;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: CRUD AI Agent, nhân bản và thực thi chạy thử (`AiAgentController`).
 * =====================================================================
 *
 * Bộ endpoint quản trị CRUD chuẩn `BaseResponse` cho bảng `ai_agents`
 * (các endpoint danh mục Registry `tools`/`query-entities`/`options`/`sync-presets`
 * được tách sang `AiAgentCatalogController` để giữ Controller gọn < 350 dòng).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(AgentStudioRunner) : inject động cơ thực thi AI Agent.
 * - index(Request)                 : phân trang `VDataTableServer` lọc theo scope/active/system/search.
 * - show(AiAgent)                  : chi tiết 1 Agent kèm provider, model, slug, executions_count.
 * - store(StoreAiAgentRequest)     : tạo Agent mới (`is_system = false`).
 * - update(UpdateAiAgentRequest)   : cập nhật partial + tăng `version`.
 * - destroy(AiAgent)               : xóa Agent (chặn 422 nếu `is_system = true`).
 * - duplicate(AiAgent)             : nhân bản nhanh thành Agent custom mới.
 * - run(RunAiAgentRequest, AiAgent): chạy thử Agent (`mode=sync` -> 200; `mode=async` -> 202 TaskCenter).
 * - generateUniqueCopyCode(string) : sinh mã `code` duy nhất (<= 80 ký tự) khi nhân bản.
 * - normalizeEntityList(mixed)     : chuẩn hóa mảng entity key lưu vào `allowed_query_entities_json`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP Request đã qua FormRequest & kiểm quyền `agent.*`.
 * - OUTPUT: JsonResponse chuẩn `BaseResponse`.
 * =====================================================================
 */
class AiAgentController extends Controller
{
    /**
     * CHỨC NĂNG: Khởi tạo Controller với `AgentStudioRunner`.
     * INPUT: AgentStudioRunner $runner. OUTPUT: void.
     */
    public function __construct(
        protected AgentStudioRunner $runner,
    ) {}

    /**
     * CHỨC NĂNG: Liệt kê phân trang danh sách AI Agent cho `VDataTableServer`.
     * ROUTE: GET /api/v1/admin/ai-agent-studio/agents
     * INPUT: Request (search, module_scope, is_active, is_system, itemsPerPage, sortBy, orderBy).
     * OUTPUT: JsonResponse chuẩn `BaseResponse::dataTable` gồm `AiAgentResource`.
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
     * CHỨC NĂNG: Xem chi tiết cấu hình 1 AI Agent kèm provider, model, slug và số lượt chạy.
     * ROUTE: GET /api/v1/admin/ai-agent-studio/agents/{ai_agent}
     * INPUT: AiAgent $aiAgent. OUTPUT: JsonResponse `AiAgentResource`.
     */
    public function show(AiAgent $aiAgent): JsonResponse
    {
        $aiAgent->load(['provider', 'model', 'slug'])->loadCount('executions');

        return BaseResponse::success(new AiAgentResource($aiAgent));
    }

    /**
     * CHỨC NĂNG: Tạo mới 1 AI Agent tùy biến (`is_system = false`).
     * ROUTE: POST /api/v1/admin/ai-agent-studio/agents
     * INPUT: StoreAiAgentRequest $request.
     * OUTPUT: JsonResponse 201 `AiAgentResource`.
     * SIDE EFFECT: INSERT bản ghi vào `ai_agents`.
     */
    public function store(StoreAiAgentRequest $request): JsonResponse
    {
        $data = $request->validated();
        $userId = auth()->id();

        $agent = AiAgent::create([
            'code'                           => $data['code'],
            'name'                           => $data['name'],
            'module_scope'                   => $data['module_scope'] ?? AiAgent::SCOPE_GENERAL,
            'description'                    => $data['description'] ?? null,
            'system_prompt'                  => $data['system_prompt'],
            'ai_provider_id'                 => $data['ai_provider_id'] ?? null,
            'ai_model_id'                    => $data['ai_model_id'] ?? null,
            'writing_profile_id'             => $data['writing_profile_id'] ?? null,
            'temperature'                    => $data['temperature'] ?? config('aiagentstudio.default_temperature', 0.40),
            'max_steps'                      => $data['max_steps'] ?? config('aiagentstudio.default_max_steps', 6),
            'max_tokens'                     => $data['max_tokens'] ?? config('aiagentstudio.default_max_tokens', 4096),
            'enabled_tools_json'             => array_values(array_unique($data['enabled_tools_json'] ?? [])),
            'enabled_skills_json'            => array_values(array_unique($data['enabled_skills_json'] ?? [])),
            'allowed_knowledge_domains_json' => ! empty($data['allowed_knowledge_domains_json'])
                ? array_values(array_unique($data['allowed_knowledge_domains_json']))
                : null,
            'allowed_query_entities_json'    => $this->normalizeEntityList($data['allowed_query_entities_json'] ?? null),
            'output_schema_json'             => $data['output_schema_json'] ?? null,
            'is_system'                      => false,
            'is_active'                      => $data['is_active'] ?? true,
            'version'                        => 1,
            'created_by'                     => $userId,
            'updated_by'                     => $userId,
        ]);

        $agent->load(['provider', 'model', 'slug'])->loadCount('executions');

        return BaseResponse::created(new AiAgentResource($agent), 'Tạo AI Agent thành công');
    }

    /**
     * CHỨC NĂNG: Cập nhật cấu hình AI Agent theo dạng partial và tự tăng `version`.
     * ROUTE: PUT/PATCH /api/v1/admin/ai-agent-studio/agents/{ai_agent}
     * INPUT: UpdateAiAgentRequest $request, AiAgent $aiAgent.
     * OUTPUT: JsonResponse `AiAgentResource`.
     * SIDE EFFECT: UPDATE bản ghi `ai_agents`.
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

        if (array_key_exists('allowed_query_entities_json', $data)) {
            $data['allowed_query_entities_json'] = $this->normalizeEntityList($data['allowed_query_entities_json']);
        }

        $aiAgent->fill($data);
        $aiAgent->version = ((int) $aiAgent->version) + 1;
        $aiAgent->updated_by = auth()->id();
        $aiAgent->save();

        $aiAgent->load(['provider', 'model', 'slug'])->loadCount('executions');

        return BaseResponse::success(new AiAgentResource($aiAgent), 'Cập nhật AI Agent thành công');
    }

    /**
     * CHỨC NĂNG: Xóa 1 AI Agent tùy biến (chặn 422 nếu là Agent hệ thống `is_system = true`).
     * ROUTE: DELETE /api/v1/admin/ai-agent-studio/agents/{ai_agent}
     * INPUT: AiAgent $aiAgent. OUTPUT: JsonResponse 200 hoặc 422.
     * SIDE EFFECT: DELETE bản ghi `ai_agents`.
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
     * CHỨC NĂNG: Nhân bản nhanh một AI Agent sẵn có thành bản sao tùy biến (`is_system = false`).
     * ROUTE: POST /api/v1/admin/ai-agent-studio/agents/{ai_agent}/duplicate
     * INPUT: AiAgent $aiAgent. OUTPUT: JsonResponse 201 `AiAgentResource`.
     * SIDE EFFECT: INSERT bản sao vào `ai_agents`.
     */
    public function duplicate(AiAgent $aiAgent): JsonResponse
    {
        $userId = auth()->id();
        $newCode = $this->generateUniqueCopyCode($aiAgent->code);

        $copy = AiAgent::create([
            'code'                           => $newCode,
            'name'                           => Str::limit($aiAgent->name, 145, '') . ' (Bản sao)',
            'module_scope'                   => $aiAgent->module_scope,
            'description'                    => $aiAgent->description,
            'system_prompt'                  => $aiAgent->system_prompt,
            'ai_provider_id'                 => $aiAgent->ai_provider_id,
            'ai_model_id'                    => $aiAgent->ai_model_id,
            'writing_profile_id'             => $aiAgent->writing_profile_id,
            'temperature'                    => $aiAgent->temperature,
            'max_steps'                      => $aiAgent->max_steps,
            'max_tokens'                     => $aiAgent->max_tokens,
            'enabled_tools_json'             => $aiAgent->enabledTools(),
            'enabled_skills_json'            => $aiAgent->enabledSkills(),
            'allowed_knowledge_domains_json' => $aiAgent->allowed_knowledge_domains_json,
            'allowed_query_entities_json'    => $aiAgent->allowed_query_entities_json,
            'output_schema_json'             => $aiAgent->output_schema_json,
            'is_system'                      => false,
            'is_active'                      => $aiAgent->is_active,
            'version'                        => 1,
            'created_by'                     => $userId,
            'updated_by'                     => $userId,
        ]);

        $copy->load(['provider', 'model', 'slug'])->loadCount('executions');

        return BaseResponse::created(new AiAgentResource($copy), 'Nhân bản AI Agent thành công');
    }

    /**
     * CHỨC NĂNG: Chạy thử AI Agent ở chế độ đồng bộ (`sync` -> 200) hoặc bất đồng bộ (`async` -> 202 TaskCenter).
     * ROUTE: POST /api/v1/admin/ai-agent-studio/agents/{ai_agent}/run
     * INPUT: RunAiAgentRequest $request, AiAgent $aiAgent.
     * OUTPUT: JsonResponse 200 / 202 hoặc lỗi 422/502 khi `AiGatewayException`.
     * SIDE EFFECT: gọi LLM qua `AgentStudioRunner` hoặc dispatch `RunStudioAgentJob`.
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
                    'task_run_id'  => $taskRun->id,
                    'execution_id' => $taskRun->meta_json['execution_id'] ?? null,
                    'status'       => $taskRun->status,
                    'agent_id'     => $aiAgent->id,
                    'agent_code'   => $aiAgent->code,
                ], 'Đã đưa AI Agent vào hàng đợi xử lý nền');
            }

            $result = $this->runner->runSync($input);

            return BaseResponse::success($result->toArray(), 'Thực thi AI Agent thành công');
        } catch (AiGatewayException $e) {
            $status = in_array($e->errorCode(), ['agent_not_found', 'agent_inactive', 'unsupported', 'validation', 'invalid_config'], true)
                ? Response::HTTP_UNPROCESSABLE_ENTITY
                : Response::HTTP_BAD_GATEWAY;

            return BaseResponse::error($e->getMessage(), $status, [], ['error_code' => $e->errorCode()]);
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

    /**
     * CHỨC NĂNG: Chuẩn hóa mảng khóa entity đọc được lưu vào `allowed_query_entities_json`.
     * INPUT: mixed $raw. OUTPUT: ?list<string>.
     *
     * @return list<string>|null
     */
    protected function normalizeEntityList(mixed $raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }

        $normalized = array_values(array_unique(array_filter(array_map(
            static fn ($item): string => strtolower(trim((string) $item)),
            $raw
        ), static fn (string $s): bool => $s !== '')));

        return $normalized !== [] ? $normalized : null;
    }
}
