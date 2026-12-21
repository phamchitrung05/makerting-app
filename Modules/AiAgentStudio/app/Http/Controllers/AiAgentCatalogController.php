<?php

namespace Modules\AiAgentStudio\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\AiAgentStudio\Enums\KnowledgeDomain;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Services\AgentPresetSyncService;
use Modules\AiAgentStudio\Services\AgentSkillSyncService;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\Contracts\WritingStyleProviderContract;
use Modules\Core\Http\Responses\BaseResponse;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cung cấp metadata, danh mục Registry (Tools, Query Entities,
 * Options) và đồng bộ Preset/Skill hệ thống cho `AiAgentStudio`.
 * =====================================================================
 *
 * Tách khỏi `AiAgentController` nhằm giữ Controller CRUD chính gọn dưới
 * 350 dòng theo chuẩn `BACKEND_FOLDER_NAMING_STANDARD.md` và tách bạch
 * nhóm endpoint đọc danh mục Registry / đồng bộ hệ thống.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(...)          : inject registries và dịch vụ đồng bộ Preset/Skill.
 * - options(Request $request) : trả danh sách Agent active, scopes, domains, query_entities và KPI.
 * - queryEntities()           : trả danh mục Queryable Entities cho `studio.query_data`.
 * - tools()                   : trả danh mục Tools từ `AgentToolRegistryContract` gom theo module.
 * - syncPresets(Request)      : đồng bộ Agent Preset & Skill hệ thống vào DB.
 * - resolveQueryEntityCatalog(): đọc catalog Queryable Entities an toàn từ Container.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP Request quản trị có quyền `agent.view` / `agent.manage`.
 * - OUTPUT: JsonResponse chuẩn `BaseResponse::success(...)`.
 * =====================================================================
 */
class AiAgentCatalogController extends Controller
{
    protected const SCOPE_LABELS = [
        AiAgent::SCOPE_GENERAL       => 'Đa năng (Chung)',
        AiAgent::SCOPE_WRITING_STYLE => 'DNA Văn phong',
        AiAgent::SCOPE_VISUAL_STYLE  => 'DNA Hình ảnh',
        AiAgent::SCOPE_YOUTUBE       => 'YouTube Intelligence',
        AiAgent::SCOPE_BLOG          => 'Blog & SEO',
        AiAgent::SCOPE_VIDEO         => 'Video Studio',
        AiAgent::SCOPE_SOCIAL        => 'Mạng xã hội',
        AiAgent::SCOPE_OMNI_INBOX    => 'OmniInbox (Tư vấn Chat)',
    ];

    /**
     * CHỨC NĂNG: Khởi tạo Controller danh mục Registry và đồng bộ Preset/Skill.
     * INPUT: AgentToolRegistryContract, AgentPresetSyncService, AgentSkillSyncService, ?QueryableEntityRegistryContract.
     * OUTPUT: void.
     */
    public function __construct(
        protected AgentToolRegistryContract $toolRegistry,
        protected AgentPresetSyncService $presetSync,
        protected AgentSkillSyncService $skillSync,
        protected ?QueryableEntityRegistryContract $queryEntityRegistry = null,
    ) {}

    /**
     * CHỨC NĂNG: Trả danh sách tùy chọn UI gồm Agent active, `module_scopes`,
     * `knowledge_domains`, `query_entities` và thống kê KPI tổng quan.
     * ROUTE: GET /api/v1/admin/ai-agent-studio/agents/options
     * INPUT: Request (?module_scope).
     * OUTPUT: JsonResponse chuẩn `BaseResponse::success`.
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
                'id'           => $agent->id,
                'code'         => $agent->code,
                'name'         => $agent->name,
                'module_scope' => $agent->module_scope,
                'is_system'    => (bool) $agent->is_system,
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
            'agents'            => $agents,
            'module_scopes'     => $moduleScopes,
            'knowledge_domains' => KnowledgeDomain::options(),
            'query_entities'    => $this->resolveQueryEntityCatalog(),
            'writing_profiles'  => app()->bound(WritingStyleProviderContract::class)
                ? app(WritingStyleProviderContract::class)->listUsableProfiles()
                : [],
            'summary'           => [
                'total'  => $total,
                'active' => $active,
                'system' => $system,
                'custom' => max(0, $total - $system),
            ],
        ]);
    }

    /**
     * CHỨC NĂNG: Trả danh mục Queryable Entities đã đăng ký cho `studio.query_data` (dạng phẳng và gom nhóm theo module).
     * ROUTE: GET /api/v1/admin/ai-agent-studio/query-entities
     * INPUT: không.
     * OUTPUT: JsonResponse `{items, grouped}`.
     */
    public function queryEntities(): JsonResponse
    {
        $items = $this->resolveQueryEntityCatalog();
        $grouped = [];

        foreach ($items as $item) {
            $module = (string) ($item['module'] ?? 'general');
            $grouped[$module][] = $item;
        }
        ksort($grouped);

        return BaseResponse::success([
            'items'   => $items,
            'grouped' => $grouped,
        ]);
    }

    /**
     * CHỨC NĂNG: Trả danh sách toàn bộ Tool từ `AgentToolRegistryContract` dạng phẳng và gom theo module.
     * ROUTE: GET /api/v1/admin/ai-agent-studio/tools
     * INPUT: không.
     * OUTPUT: JsonResponse `{items, grouped}`.
     */
    public function tools(): JsonResponse
    {
        $items = $this->toolRegistry->toMetadataList();
        $grouped = [];
        $groupedByType = [];
        $typeCounts = [
            'generic'     => 0,
            'specific'    => 0,
            'integration' => 0,
        ];

        foreach ($items as $item) {
            $module = (string) ($item['module'] ?? 'general');
            $grouped[$module][] = $item;

            $type = (string) ($item['tool_type'] ?? 'unclassified');
            $groupedByType[$type][] = $item;
            $typeCounts[$type] = ($typeCounts[$type] ?? 0) + 1;
        }
        ksort($grouped);
        ksort($groupedByType);

        return BaseResponse::success([
            'items'           => $items,
            'grouped'         => $grouped,
            'grouped_by_type' => $groupedByType,
            'type_counts'     => $typeCounts,
        ]);
    }

    /**
     * CHỨC NĂNG: Đồng bộ toàn bộ Agent Preset & Skill từ Registry vào CSDL (bảo vệ tùy chỉnh trừ khi `overwrite=true`).
     * ROUTE: POST /api/v1/admin/ai-agent-studio/agents/sync-presets
     * INPUT: Request (?overwrite=bool).
     * OUTPUT: JsonResponse thống kê `{created, updated, skipped, total, skills}`.
     * SIDE EFFECT: ghi/cập nhật bảng `ai_agents` và `ai_agent_skills`.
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
     * CHỨC NĂNG: Đọc catalog Queryable Entities đã đăng ký trong `QueryableEntityRegistryContract`.
     * INPUT: không.
     * OUTPUT: list<array<string, mixed>>.
     *
     * @return list<array<string, mixed>>
     */
    protected function resolveQueryEntityCatalog(): array
    {
        $registry = $this->queryEntityRegistry
            ?? (app()->bound(QueryableEntityRegistryContract::class) ? app(QueryableEntityRegistryContract::class) : null);

        return $registry !== null ? $registry->describeForCatalog() : [];
    }
}
