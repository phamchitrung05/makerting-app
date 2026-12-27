<?php

namespace Modules\AiAgentStudio\Services\Skills;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Skills\Skill as SdkSkill;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentSkill;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Core\DTOs\SkillReadinessResultDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ nạp Skill runtime cho `AgentStudioRunner` theo
 * cấu hình `enforcement_mode` (`warn` | `enforce`) và `max_skills_per_run`.
 * =====================================================================
 *
 * - `disabled`: luôn bỏ qua (không nạp).
 * - `blocked` / `incompatible`: ghi log cảnh báo; nếu `'enforce'` thì bỏ khỏi
 *   prompt để tiết kiệm token và tránh LLM gọi Tool ngoài quyền.
 * - `degraded`: ghi log info và vẫn nạp để không làm mất chức năng lõi.
 * =====================================================================
 */
class SkillRuntimeLoader
{
    public function __construct(
        protected SkillReadinessResolver $readinessResolver,
        protected ?AgentSkillRegistryContract $skillRegistry = null,
    ) {}

    /**
     * @param  list<string>  $codes
     * @param  Collection<string, AiAgentSkill>  $dbSkills
     * @return list<SdkSkill>
     */
    public function loadForRun(
        AiAgent $agent,
        array $codes,
        Collection $dbSkills,
        ?AgentExecutionContextContract $context = null,
    ): array {
        $mode = strtolower((string) config('aiagentstudio.skills.enforcement_mode', 'warn'));
        $maxSkills = max(0, (int) config('aiagentstudio.skills.max_skills_per_run', 10));
        $resolved = [];

        foreach ($codes as $code) {
            if ($maxSkills > 0 && count($resolved) >= $maxSkills) {
                Log::warning('[AiAgentStudio] Vượt ngưỡng max_skills_per_run, bỏ qua các Skill còn lại.', [
                    'agent_code'   => $agent->code,
                    'skipped_from' => $code,
                    'max_skills'   => $maxSkills,
                ]);
                break;
            }

            /** @var AiAgentSkill|null $record */
            $record = $dbSkills->get($code);
            $readiness = $this->readinessResolver->resolveForCode($agent, $code, $context, $record);

            if ($readiness->status === SkillReadinessResultDto::STATUS_DISABLED) {
                continue;
            }

            if (in_array($readiness->status, [
                SkillReadinessResultDto::STATUS_BLOCKED,
                SkillReadinessResultDto::STATUS_INCOMPATIBLE,
            ], true)) {
                Log::warning('[AiAgentStudio] Skill chưa sẵn sàng khi chạy Agent.', [
                    'agent_code'             => $agent->code,
                    'skill_code'             => $code,
                    'status'                 => $readiness->status,
                    'enforcement_mode'       => $mode,
                    'missing_required_tools' => $readiness->missingRequiredTools,
                    'missing_resources'      => $readiness->missingResources,
                    'reasons'                => $readiness->reasons,
                ]);
                if ($mode === 'enforce') {
                    continue;
                }
            } elseif ($readiness->status === SkillReadinessResultDto::STATUS_DEGRADED) {
                Log::info('[AiAgentStudio] Skill chạy ở chế độ suy giảm (degraded).', [
                    'agent_code'             => $agent->code,
                    'skill_code'             => $code,
                    'missing_optional_tools' => $readiness->missingOptionalTools,
                    'blocked_branches'       => $readiness->blockedBranches,
                ]);
            }

            if ($record !== null) {
                $resolved[] = $record->toSdkSkill();
                continue;
            }

            $registered = $this->skillRegistry?->get($code);
            if ($registered !== null) {
                $resolved[] = new SdkSkill(
                    name: $registered->code(),
                    description: $registered->description(),
                    instructions: $registered->instructions(),
                    files: $registered->files(),
                );
            }
        }

        return $resolved;
    }
}
