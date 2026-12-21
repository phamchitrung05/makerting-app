<?php

namespace Modules\AiAgentStudio\Services\Skills;

use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentSkill;
use Modules\Core\DTOs\SkillReadinessResultDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Phân tích tác động (`Impact Analysis` — `SK20`) trước
 * khi gỡ Tool, gỡ Resource hoặc tạm tắt 1 Skill dùng chung.
 * =====================================================================
 *
 * Chỉ mô phỏng trạng thái trước/sau bằng `SkillReadinessResolver`, tuyệt đối
 * KHÔNG thay đổi dữ liệu trong DB.
 * =====================================================================
 */
class SkillImpactAnalyzer
{
    public function __construct(
        protected SkillReadinessResolver $readinessResolver,
    ) {}

    /**
     * CHỨC NĂNG: Mô phỏng ảnh hưởng tới mọi `(Agent × Skill)` khi thay đổi Tool/Resource/Skill.
     *
     * @param  list<string>  $toolKeysRemoved
     * @param  list<string>  $resourceKeysRemoved
     * @param  string|null  $skillCodeDisabled
     * @return array<string, mixed>
     */
    public function analyze(
        array $toolKeysRemoved = [],
        array $resourceKeysRemoved = [],
        ?string $skillCodeDisabled = null,
    ): array {
        $removedTools = $this->normalizeKeys($toolKeysRemoved);
        $removedResources = array_map('strtolower', $this->normalizeKeys($resourceKeysRemoved));
        $disabledSkill = $skillCodeDisabled !== null && trim($skillCodeDisabled) !== ''
            ? trim($skillCodeDisabled)
            : null;

        $agents = AiAgent::query()->orderBy('name')->get();
        $allSkillCodes = [];
        foreach ($agents as $agent) {
            foreach ($agent->enabledSkills() as $code) {
                $allSkillCodes[$code] = true;
            }
        }

        $dbSkills = $allSkillCodes !== []
            ? AiAgentSkill::query()->whereIn('code', array_keys($allSkillCodes))->get()->keyBy('code')
            : collect();

        $impacts = [];
        $affectedAgents = [];
        $affectedSkills = [];
        $becameDisabled = 0;
        $becameBlocked = 0;
        $becameDegraded = 0;

        foreach ($agents as $agent) {
            $codes = $agent->enabledSkills();
            if ($codes === []) {
                continue;
            }

            $simulatedTools = array_values(array_diff($agent->enabledTools(), $removedTools));
            $simulatedEntities = array_values(array_diff($agent->allowedQueryEntities(), $removedResources));

            foreach ($codes as $code) {
                $record = $dbSkills->get($code);

                $before = $this->readinessResolver->resolveForCode($agent, $code, null, $record);
                $after = $this->readinessResolver->resolveForCode(
                    agent: $agent,
                    skillCode: $code,
                    context: null,
                    preloadedSkill: $record,
                    overrideTools: $simulatedTools,
                    overrideEntities: $simulatedEntities,
                    disabledSkillCode: $disabledSkill,
                );

                $isDirectDisabled = $disabledSkill !== null && $code === $disabledSkill;
                if ($before->status === $after->status && ! $isDirectDisabled) {
                    continue;
                }

                $severity = $this->resolveSeverity($before->status, $after->status);
                if ($after->status === SkillReadinessResultDto::STATUS_DISABLED && $before->status !== SkillReadinessResultDto::STATUS_DISABLED) {
                    $becameDisabled++;
                } elseif (in_array($after->status, [
                    SkillReadinessResultDto::STATUS_BLOCKED,
                    SkillReadinessResultDto::STATUS_INCOMPATIBLE,
                ], true) && ! in_array($before->status, [
                    SkillReadinessResultDto::STATUS_BLOCKED,
                    SkillReadinessResultDto::STATUS_INCOMPATIBLE,
                ], true)) {
                    $becameBlocked++;
                } elseif ($after->status === SkillReadinessResultDto::STATUS_DEGRADED && $before->status === SkillReadinessResultDto::STATUS_READY) {
                    $becameDegraded++;
                }

                $affectedAgents[$agent->id] = true;
                $affectedSkills[$code] = true;

                $impacts[] = [
                    'agent_id'               => $agent->id,
                    'agent_code'             => $agent->code,
                    'agent_name'             => $agent->name,
                    'agent_is_active'        => (bool) $agent->is_active,
                    'skill_code'             => $code,
                    'before_status'          => $before->status,
                    'after_status'           => $after->status,
                    'severity'               => $severity,
                    'missing_required_tools' => $after->missingRequiredTools,
                    'missing_optional_tools' => $after->missingOptionalTools,
                    'missing_resources'      => $after->missingResources,
                    'blocked_branches'       => $after->blockedBranches,
                    'reasons'                => $after->reasons,
                ];
            }
        }

        return [
            'simulated_changes' => [
                'tool_keys_removed'     => $removedTools,
                'resource_keys_removed' => $removedResources,
                'skill_code_disabled'   => $disabledSkill,
            ],
            'has_breaking_impact' => ($becameDisabled + $becameBlocked) > 0,
            'summary'             => [
                'affected_agents_count' => count($affectedAgents),
                'affected_skills_count' => count($affectedSkills),
                'became_disabled'       => $becameDisabled,
                'became_blocked'        => $becameBlocked,
                'became_degraded'       => $becameDegraded,
            ],
            'impacts' => $impacts,
        ];
    }

    protected function resolveSeverity(string $before, string $after): string
    {
        if (in_array($after, [
            SkillReadinessResultDto::STATUS_DISABLED,
            SkillReadinessResultDto::STATUS_INCOMPATIBLE,
            SkillReadinessResultDto::STATUS_BLOCKED,
        ], true)) {
            return 'breaking';
        }

        if ($after === SkillReadinessResultDto::STATUS_DEGRADED && $before === SkillReadinessResultDto::STATUS_READY) {
            return 'warning';
        }

        return 'info';
    }

    /**
     * @param  array<int, mixed>  $items
     * @return list<string>
     */
    protected function normalizeKeys(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            if (is_string($item) && trim($item) !== '') {
                $out[] = trim($item);
            }
        }

        return array_values(array_unique($out));
    }
}
