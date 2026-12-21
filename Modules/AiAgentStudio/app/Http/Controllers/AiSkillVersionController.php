<?php

namespace Modules\AiAgentStudio\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\AiAgentStudio\Http\Resources\AiAgentSkillResource;
use Modules\AiAgentStudio\Models\AiAgentSkill;
use Modules\AiAgentStudio\Models\AiAgentSkillVersion;
use Modules\AiAgentStudio\Services\Skills\SkillVersionService;
use Modules\Core\DTOs\SkillDependencySetDto;
use Modules\Core\DTOs\SkillReadinessResultDto;
use Modules\Core\Http\Responses\BaseResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: API xem lịch sử phiên bản và khôi phục (rollback)
 * cho AI Agent Skill (`SK15`).
 * =====================================================================
 *
 * Route:
 * - GET  /api/v1/admin/ai-agent-studio/skills/{ai_agent_skill}/versions
 * - POST /api/v1/admin/ai-agent-studio/skills/{ai_agent_skill}/rollback/{version}
 * =====================================================================
 */
class AiSkillVersionController extends Controller
{
    public function __construct(
        protected SkillVersionService $versionService,
    ) {}

    /**
     * GET /api/v1/admin/ai-agent-studio/skills/{ai_agent_skill}/versions
     */
    public function index(Request $request, AiAgentSkill $aiAgentSkill): JsonResponse
    {
        $limit = max(1, min(100, (int) $request->integer('limit', 50)));
        $versions = $this->versionService->listForSkill($aiAgentSkill, $limit);

        $items = $versions->map(static function (AiAgentSkillVersion $v): array {
            $mappingMode = SkillReadinessResultDto::MAPPING_LEGACY_UNMAPPED;
            if (is_array($v->dependencies_json)) {
                $dto = SkillDependencySetDto::fromArray($v->dependencies_json);
                $mappingMode = $dto->isEmpty()
                    ? SkillReadinessResultDto::MAPPING_PURE_INSTRUCTION
                    : SkillReadinessResultDto::MAPPING_DECLARED;
            }

            return [
                'id'                => $v->id,
                'skill_id'          => $v->skill_id,
                'version'           => (int) $v->version,
                'name'              => $v->name,
                'module_scope'      => $v->module_scope,
                'description'       => $v->description,
                'files_count'       => is_array($v->files_json) ? count($v->files_json) : 0,
                'instructions_size' => mb_strlen((string) $v->instructions),
                'mapping_mode'      => $mappingMode,
                'dependencies_json' => $v->dependencies_json,
                'checksum'          => $v->checksum,
                'change_note'       => $v->change_note,
                'created_by'        => $v->created_by,
                'published_at'      => $v->published_at?->toISOString(),
                'created_at'        => $v->created_at?->toISOString(),
            ];
        })->values()->all();

        return BaseResponse::success([
            'skill_id'        => $aiAgentSkill->id,
            'skill_code'      => $aiAgentSkill->code,
            'current_version' => (int) $aiAgentSkill->version,
            'items'           => $items,
        ]);
    }

    /**
     * POST /api/v1/admin/ai-agent-studio/skills/{ai_agent_skill}/rollback/{version}
     */
    public function rollback(AiAgentSkill $aiAgentSkill, int $version): JsonResponse
    {
        try {
            $restored = $this->versionService->rollback(
                skill: $aiAgentSkill,
                targetVersion: $version,
                userId: auth()->id() !== null ? (int) auth()->id() : null,
            );
        } catch (ModelNotFoundException) {
            return BaseResponse::error(
                "Không tìm thấy phiên bản v{$version} của Skill '{$aiAgentSkill->code}'.",
                Response::HTTP_NOT_FOUND
            );
        }

        return BaseResponse::success(
            new AiAgentSkillResource($restored),
            "Đã khôi phục Skill '{$restored->name}' về nội dung phiên bản v{$version} (tạo bản mới v{$restored->version})."
        );
    }
}
