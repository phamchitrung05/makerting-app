<?php

namespace Modules\AiAgentStudio\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\AiAgentStudio\Http\Requests\StoreAiAgentSkillRequest;
use Modules\AiAgentStudio\Http\Requests\UpdateAiAgentSkillRequest;
use Modules\AiAgentStudio\Http\Resources\AiAgentSkillResource;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentSkill;
use Modules\AiAgentStudio\Services\AgentSkillSyncService;
use Modules\AiAgentStudio\Services\Skills\SkillVersionService;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Core\Http\Responses\BaseResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: CRUD & Sync AI Agent Skills trong Studio Admin API.
 * =====================================================================
 */
class AiAgentSkillController extends Controller
{
    public function __construct(
        protected AgentSkillRegistryContract $skillRegistry,
        protected AgentSkillSyncService $skillSync,
        protected ?SkillVersionService $versionService = null,
    ) {}

    /**
     * GET /api/v1/admin/ai-agent-studio/skills
     * INPUT: Request (?search, ?module_scope, ?is_active, ?itemsPerPage).
     * OUTPUT: BaseResponse::dataTable items=AiAgentSkillResource.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->integer('itemsPerPage', $request->integer('per_page', 15))));
        $search = trim((string) $request->query('search', ''));
        $scope = trim((string) $request->query('module_scope', ''));
        $isActive = $request->query('is_active');

        $query = AiAgentSkill::query()
            ->when($search !== '', fn ($q) => $q->where(function ($w) use ($search): void {
                $w->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            }))
            ->when($scope !== '', fn ($q) => $q->where('module_scope', $scope))
            ->when($isActive !== null && $isActive !== '', fn ($q) => $q->where('is_active', filter_var($isActive, FILTER_VALIDATE_BOOLEAN)))
            ->orderByDesc('updated_at');

        $paginator = $query->paginate($perPage)->appends($request->query());

        return BaseResponse::dataTable(
            $paginator->setCollection(
                AiAgentSkillResource::collection($paginator->getCollection())->collection
            )
        );
    }

    /**
     * GET /api/v1/admin/ai-agent-studio/skills/options
     * INPUT: Request (?module_scope).
     * OUTPUT: BaseResponse::success danh sách Skill active gom nhóm để gắn cho Agent.
     */
    public function options(Request $request): JsonResponse
    {
        $scope = trim((string) $request->query('module_scope', ''));

        $dbSkills = AiAgentSkill::query()
            ->when($scope !== '', fn ($q) => $q->forModule($scope))
            ->orderBy('name')
            ->get();

        $byCode = [];
        foreach ($dbSkills as $skill) {
            if (! $skill->is_active) {
                $byCode[$skill->code] = null;

                continue;
            }

            $byCode[$skill->code] = [
                'id' => $skill->id,
                'code' => $skill->code,
                'name' => $skill->name,
                'module_scope' => $skill->module_scope,
                'description' => $skill->description,
                'dependencies_json' => $skill->dependencies_json,
                'mapping_mode' => $skill->mappingMode(),
                'is_system' => (bool) $skill->is_system,
                'source' => 'database',
            ];
        }

        $metaByCode = [];
        foreach ($this->skillRegistry->toMetadataList() as $meta) {
            $metaByCode[$meta['code']] = $meta;
        }

        foreach ($this->skillRegistry->all() as $registered) {
            $code = $registered->code();
            if (array_key_exists($code, $byCode)) {
                continue;
            }
            $meta = $metaByCode[$code] ?? [];
            $byCode[$code] = [
                'id' => null,
                'code' => $code,
                'name' => $registered->name(),
                'module_scope' => $registered->module(),
                'description' => $registered->description(),
                'dependencies_json' => $meta['dependencies'] ?? null,
                'mapping_mode' => $meta['mapping_mode'] ?? 'legacy_unmapped',
                'is_system' => true,
                'source' => 'registry',
            ];
        }

        $items = array_values(array_filter($byCode));

        return BaseResponse::success([
            'items' => $items,
            'allowed_conditions' => config('aiagentstudio.skills.allowed_conditions', []),
        ]);
    }

    /**
     * POST /api/v1/admin/ai-agent-studio/skills/sync
     * INPUT: Request (?overwrite=bool). OUTPUT: BaseResponse::success thống kê sync.
     */
    public function sync(Request $request): JsonResponse
    {
        $stats = $this->skillSync->syncAll(
            overwriteCustomized: $request->boolean('overwrite', false)
        );

        return BaseResponse::success($stats, 'Đồng bộ Skill hệ thống thành công');
    }

    /**
     * GET /api/v1/admin/ai-agent-studio/skills/{ai_agent_skill}
     */
    public function show(AiAgentSkill $aiAgentSkill): JsonResponse
    {
        return BaseResponse::success(new AiAgentSkillResource($aiAgentSkill));
    }

    /**
     * POST /api/v1/admin/ai-agent-studio/skills
     */
    public function store(StoreAiAgentSkillRequest $request): JsonResponse
    {
        $data = $request->validated();
        $userId = auth()->id();

        $skill = AiAgentSkill::create([
            'code' => $data['code'],
            'name' => $data['name'],
            'module_scope' => $data['module_scope'] ?? AiAgent::SCOPE_GENERAL,
            'description' => $data['description'],
            'instructions' => $data['instructions'],
            'files_json' => $data['files_json'] ?? null,
            'dependencies_json' => array_key_exists('dependencies_json', $data) ? $data['dependencies_json'] : null,
            'is_system' => false,
            'is_active' => $data['is_active'] ?? true,
            'version' => 1,
            'created_by' => $userId,
            'updated_by' => $userId,
        ]);

        $this->versionService?->snapshot($skill, $userId !== null ? (int) $userId : null, 'Tạo mới Skill');

        return BaseResponse::created(new AiAgentSkillResource($skill), 'Tạo Skill thành công');
    }

    /**
     * PUT/PATCH /api/v1/admin/ai-agent-studio/skills/{ai_agent_skill}
     */
    public function update(UpdateAiAgentSkillRequest $request, AiAgentSkill $aiAgentSkill): JsonResponse
    {
        $userId = auth()->id() !== null ? (int) auth()->id() : null;
        $this->versionService?->ensureSnapshotExists($aiAgentSkill, $userId, 'Bản lưu tự động trước khi chỉnh sửa');

        $aiAgentSkill->fill($request->validated());
        $aiAgentSkill->version = ((int) $aiAgentSkill->version) + 1;
        $aiAgentSkill->updated_by = $userId;
        $aiAgentSkill->save();

        $this->versionService?->snapshot($aiAgentSkill, $userId, 'Cập nhật nội dung Skill');

        return BaseResponse::success(new AiAgentSkillResource($aiAgentSkill), 'Cập nhật Skill thành công');
    }

    /**
     * DELETE /api/v1/admin/ai-agent-studio/skills/{ai_agent_skill}
     */
    public function destroy(AiAgentSkill $aiAgentSkill): JsonResponse
    {
        if ($aiAgentSkill->is_system) {
            return BaseResponse::error(
                'Không thể xóa Skill hệ thống mặc định.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                ['is_system' => ['Skill hệ thống chỉ cho phép chỉnh sửa hoặc tạm tắt, không cho xóa cứng.']]
            );
        }

        $aiAgentSkill->delete();

        return BaseResponse::success(null, 'Đã xóa Skill thành công');
    }
}
