<?php

namespace Modules\AiAgentStudio\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Services\Skills\SkillDependencyValidator;
use Modules\AiAgentStudio\Services\Skills\SkillImpactAnalyzer;
use Modules\AiAgentStudio\Services\Skills\SkillReadinessResolver;
use Modules\Core\DTOs\SkillReadinessResultDto;
use Modules\Core\Http\Responses\BaseResponse;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: API kiểm tra tính hợp lệ phụ thuộc Skill, trạng thái
 * sẵn sàng theo cặp `(Agent × Skill)` và phân tích tác động (`Impact`).
 * =====================================================================
 *
 * Route:
 * - GET  /api/v1/admin/ai-agent-studio/agents/{ai_agent}/skills/readiness
 * - POST /api/v1/admin/ai-agent-studio/skills/validate
 * - POST /api/v1/admin/ai-agent-studio/skills/impact
 * =====================================================================
 */
class AiSkillReadinessController extends Controller
{
    public function __construct(
        protected SkillDependencyValidator $validator,
        protected SkillReadinessResolver $readinessResolver,
        protected SkillImpactAnalyzer $impactAnalyzer,
    ) {}

    /**
     * GET /api/v1/admin/ai-agent-studio/agents/{ai_agent}/skills/readiness
     * Query tùy chọn: `?check_user_permissions=1` để giao thêm quyền Spatie của người gọi.
     */
    public function readinessForAgent(Request $request, AiAgent $aiAgent): JsonResponse
    {
        $checkUserPermissions = $request->boolean('check_user_permissions', false);
        $context = $checkUserPermissions && $request->user() !== null
            ? new AgentExecutionContext(userId: (int) $request->user()->id)
            : null;

        $this->readinessResolver->flushUserCache();
        $results = $this->readinessResolver->resolveForAgent($aiAgent, $context);

        $counts = [
            SkillReadinessResultDto::STATUS_READY        => 0,
            SkillReadinessResultDto::STATUS_DEGRADED     => 0,
            SkillReadinessResultDto::STATUS_BLOCKED      => 0,
            SkillReadinessResultDto::STATUS_INCOMPATIBLE => 0,
            SkillReadinessResultDto::STATUS_DISABLED     => 0,
        ];

        $items = [];
        foreach ($results as $dto) {
            $counts[$dto->status] = ($counts[$dto->status] ?? 0) + 1;
            $items[] = $dto->toArray();
        }

        return BaseResponse::success([
            'agent' => [
                'id'   => $aiAgent->id,
                'code' => $aiAgent->code,
                'name' => $aiAgent->name,
            ],
            'enforcement_mode'         => (string) config('aiagentstudio.skills.enforcement_mode', 'warn'),
            'checked_user_permissions' => $checkUserPermissions,
            'summary'                  => $counts,
            'items'                    => $items,
        ]);
    }

    /**
     * POST /api/v1/admin/ai-agent-studio/skills/validate
     * Body: `{ code?: string, dependencies_json?: object|null }`.
     */
    public function validateDependencies(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code'              => ['nullable', 'string', 'max:100'],
            'dependencies_json' => ['nullable'],
        ]);

        $result = $this->validator->validatePayload(
            rawDependencies: $data['dependencies_json'] ?? null,
            skillCode: isset($data['code']) && trim((string) $data['code']) !== '' ? trim((string) $data['code']) : null,
        );

        return BaseResponse::success($result);
    }

    /**
     * POST /api/v1/admin/ai-agent-studio/skills/impact
     * Body: `{ tool_keys_removed?: string[], resource_keys_removed?: string[], skill_code?: string|null }`.
     */
    public function previewImpact(Request $request): JsonResponse
    {
        $data = $request->validate([
            'tool_keys_removed'       => ['nullable', 'array'],
            'tool_keys_removed.*'     => ['string', 'max:120'],
            'resource_keys_removed'   => ['nullable', 'array'],
            'resource_keys_removed.*' => ['string', 'max:120'],
            'skill_code'              => ['nullable', 'string', 'max:100'],
        ]);

        $result = $this->impactAnalyzer->analyze(
            toolKeysRemoved: $data['tool_keys_removed'] ?? [],
            resourceKeysRemoved: $data['resource_keys_removed'] ?? [],
            skillCodeDisabled: $data['skill_code'] ?? null,
        );

        return BaseResponse::success($result);
    }
}
