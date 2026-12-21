<?php

namespace Modules\AiAgentStudio\Services\Skills;

use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentSkill;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\HasSkillDependenciesContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\DTOs\SkillReadinessResultDto;
use Modules\Identity\Models\User;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tính mức độ sẵn sàng (`Readiness`) cho cặp
 * `(Agent × Skill)` theo thứ tự ưu tiên:
 * `disabled` > `incompatible` > `blocked` > `degraded` > `ready`.
 * =====================================================================
 *
 * Nguyên tắc bảo mật:
 * - Skill CHỈ khai báo nhu cầu, KHÔNG tự cấp quyền cho Agent hay User.
 * - Khi có `context->userId()`, kiểm tra thêm Spatie permission (guard `admin`).
 * - Điều kiện `when` đối chiếu biến ngữ cảnh an toàn, KHÔNG dùng `eval`.
 * =====================================================================
 */
class SkillReadinessResolver
{
    /** @var array<int, User|null> */
    protected array $userCache = [];

    public function __construct(
        protected AgentToolRegistryContract $toolRegistry,
        protected QueryableEntityRegistryContract $entityRegistry,
        protected SkillDependencyValidator $validator,
        protected ?AgentSkillRegistryContract $skillRegistry = null,
    ) {}

    /** @return list<SkillReadinessResultDto> */
    public function resolveForAgent(AiAgent $agent, ?AgentExecutionContextContract $context = null): array
    {
        $codes = $agent->enabledSkills();
        if ($codes === []) {
            return [];
        }

        $dbSkills = AiAgentSkill::query()->whereIn('code', $codes)->get()->keyBy('code');

        return array_map(
            fn (string $code): SkillReadinessResultDto => $this->resolveForCode($agent, $code, $context, $dbSkills->get($code)),
            $codes,
        );
    }

    /**
     * @param  list<string>|null  $overrideTools
     * @param  list<string>|null  $overrideEntities
     * @param  array<string, bool>  $visiting
     */
    public function resolveForCode(
        AiAgent $agent,
        string $skillCode,
        ?AgentExecutionContextContract $context = null,
        ?AiAgentSkill $preloadedSkill = null,
        ?array $overrideTools = null,
        ?array $overrideEntities = null,
        ?string $disabledSkillCode = null,
        array $visiting = [],
    ): SkillReadinessResultDto {
        $record = $preloadedSkill ?? AiAgentSkill::query()->where('code', $skillCode)->first();
        $registered = $this->skillRegistry?->get($skillCode);

        if ($record === null && $registered === null) {
            return $this->simpleResult($skillCode, 0, $agent->code, SkillReadinessResultDto::STATUS_INCOMPATIBLE, SkillReadinessResultDto::MAPPING_LEGACY_UNMAPPED, ["Skill '{$skillCode}' không tồn tại trong DB hoặc AgentSkillRegistry."]);
        }

        $version = $record !== null ? (int) $record->version : 0;
        $isActive = ($disabledSkillCode !== null && $skillCode === $disabledSkillCode) ? false : ($record !== null ? (bool) $record->is_active : true);
        $deps = $record !== null
            ? $record->dependencySet()
            : ($registered instanceof HasSkillDependenciesContract ? $registered->dependencies() : null);
        $mappingMode = $deps === null
            ? SkillReadinessResultDto::MAPPING_LEGACY_UNMAPPED
            : ($deps->isEmpty() ? SkillReadinessResultDto::MAPPING_PURE_INSTRUCTION : SkillReadinessResultDto::MAPPING_DECLARED);

        if (! $isActive) {
            return $this->simpleResult($skillCode, $version, $agent->code, SkillReadinessResultDto::STATUS_DISABLED, $mappingMode, ["Skill '{$skillCode}' hiện đang tạm tắt."]);
        }

        if ($deps === null || $deps->isEmpty()) {
            $reasons = $deps === null ? ['Skill cũ chưa khai báo phụ thuộc (legacy_unmapped) — giữ nguyên hành vi cũ.'] : [];

            return $this->simpleResult($skillCode, $version, $agent->code, SkillReadinessResultDto::STATUS_READY, $mappingMode, $reasons);
        }

        $validation = $this->validator->validateDto($deps, $skillCode);
        if (! $validation['valid']) {
            $errors = array_values(array_map(static fn (array $e): string => $e['message'], $validation['errors']));

            return $this->simpleResult($skillCode, $version, $agent->code, SkillReadinessResultDto::STATUS_INCOMPATIBLE, $mappingMode, $errors);
        }

        $agentTools = $overrideTools ?? $agent->enabledTools();
        $agentEntities = array_map(static fn (string $k): string => strtolower(trim($k)), $overrideEntities ?? $agent->allowedQueryEntities());
        $userId = $context?->userId();
        $variables = $context?->variables() ?? [];

        $available = [];
        $missingReq = [];
        $missingOpt = [];
        $missingRes = [];
        $blockedBranches = [];
        $reasons = [];
        $hasBlocker = false;
        $hasDegraded = false;

        foreach ($deps->requiredTools as $toolKey) {
            if (($issue = $this->checkToolAccess($toolKey, $agentTools, $userId)) === null) {
                $available[] = $toolKey;
            } else {
                $missingReq[] = $toolKey;
                $reasons[] = $issue;
                $hasBlocker = true;
            }
        }

        foreach ($deps->optionalTools as $toolKey) {
            if (($issue = $this->checkToolAccess($toolKey, $agentTools, $userId)) === null) {
                $available[] = $toolKey;
            } else {
                $missingOpt[] = $toolKey;
                $reasons[] = "Tool tùy chọn: {$issue}";
                $hasDegraded = true;
            }
        }

        foreach ($deps->conditionalTools as $entry) {
            $toolKey = $entry['tool'];
            $when = $entry['when'];
            if (array_key_exists($when, $variables) && ! filter_var($variables[$when] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                continue;
            }
            if (($issue = $this->checkToolAccess($toolKey, $agentTools, $userId)) === null) {
                $available[] = $toolKey;
            } else {
                $blockedBranches[] = ['when' => $when, 'tool' => $toolKey, 'reason' => $issue];
                $reasons[] = "Nhánh điều kiện '{$when}' bị chặn: {$issue}";
                $hasDegraded = true;
            }
        }

        foreach ($deps->resources as $entry) {
            $resourceKey = strtolower(trim($entry['resource']));
            $operation = strtolower(trim($entry['operation']));
            $isRequired = (bool) $entry['required'];
            if (($issue = $this->checkResourceAccess($resourceKey, $agentEntities, $userId)) !== null) {
                $missingRes[] = ['resource' => $resourceKey, 'operation' => $operation, 'required' => $isRequired, 'reason' => $issue];
                $reasons[] = "Nguồn dữ liệu '{$resourceKey}:{$operation}': {$issue}";
                $isRequired ? ($hasBlocker = true) : ($hasDegraded = true);
            }
        }

        if ($deps->knowledgeDomains !== []) {
            $agentDomains = $agent->allowedKnowledgeDomains();
            foreach ($deps->knowledgeDomains as $domain) {
                if (! in_array($domain, $agentDomains, true)) {
                    $reasons[] = "Agent chưa được cấp quyền đọc nhóm tri thức '{$domain}'.";
                    $hasDegraded = true;
                }
            }
        }

        $visiting[$skillCode] = true;
        foreach ($deps->requiredSkills as $refSkill) {
            if (isset($visiting[$refSkill])) {
                return $this->simpleResult($skillCode, $version, $agent->code, SkillReadinessResultDto::STATUS_INCOMPATIBLE, $mappingMode, ["Phát hiện vòng lặp phụ thuộc Skill tại '{$refSkill}'."]);
            }
            $child = $this->resolveForCode($agent, $refSkill, $context, null, $overrideTools, $overrideEntities, $disabledSkillCode, $visiting);
            if (in_array($child->status, [SkillReadinessResultDto::STATUS_DISABLED, SkillReadinessResultDto::STATUS_INCOMPATIBLE, SkillReadinessResultDto::STATUS_BLOCKED], true)) {
                $hasBlocker = true;
                $reasons[] = "Skill phụ thuộc '{$refSkill}' đang ở trạng thái '{$child->status}'.";
            } elseif ($child->status === SkillReadinessResultDto::STATUS_DEGRADED) {
                $hasDegraded = true;
                $reasons[] = "Skill phụ thuộc '{$refSkill}' đang hoạt động suy giảm (degraded).";
            }
        }

        $status = $hasBlocker
            ? SkillReadinessResultDto::STATUS_BLOCKED
            : ($hasDegraded ? SkillReadinessResultDto::STATUS_DEGRADED : SkillReadinessResultDto::STATUS_READY);

        return new SkillReadinessResultDto(
            skillCode: $skillCode,
            version: $version,
            agentCode: $agent->code,
            status: $status,
            executable: $status !== SkillReadinessResultDto::STATUS_BLOCKED,
            mappingMode: $mappingMode,
            availableTools: array_values(array_unique($available)),
            missingRequiredTools: array_values(array_unique($missingReq)),
            missingOptionalTools: array_values(array_unique($missingOpt)),
            missingResources: $missingRes,
            blockedBranches: $blockedBranches,
            reasons: array_values(array_unique($reasons)),
        );
    }

    public function flushUserCache(): void
    {
        $this->userCache = [];
    }

    /** @param list<string> $agentTools */
    protected function checkToolAccess(string $toolKey, array $agentTools, ?int $userId): ?string
    {
        if (! in_array($toolKey, $agentTools, true)) {
            return "Agent chưa được bật Tool '{$toolKey}'.";
        }
        $tool = $this->toolRegistry->get($toolKey);
        if ($tool === null) {
            return "Tool '{$toolKey}' không tồn tại trong AgentToolRegistry.";
        }
        $perm = $tool->requiredPermission();
        if ($userId !== null && $perm !== null && $perm !== '' && ! $this->userHasPermission($userId, $perm)) {
            return "Người dùng hiện tại thiếu quyền '{$perm}' để dùng Tool '{$toolKey}'.";
        }

        return null;
    }

    /** @param list<string> $agentEntities */
    protected function checkResourceAccess(string $resourceKey, array $agentEntities, ?int $userId): ?string
    {
        if (! in_array($resourceKey, $agentEntities, true)) {
            return "Agent chưa được cấp quyền truy cập nguồn dữ liệu '{$resourceKey}'.";
        }
        $entity = $this->entityRegistry->get($resourceKey);
        if ($entity === null) {
            return "Nguồn dữ liệu '{$resourceKey}' không tồn tại trong QueryableEntityRegistry.";
        }
        $perm = $entity->requiredPermission();
        if ($userId !== null && $perm !== null && $perm !== '' && ! $this->userHasPermission($userId, $perm)) {
            return "Người dùng hiện tại thiếu quyền '{$perm}' cho nguồn dữ liệu '{$resourceKey}'.";
        }

        return null;
    }

    protected function userHasPermission(int $userId, string $permission): bool
    {
        if (! array_key_exists($userId, $this->userCache)) {
            $this->userCache[$userId] = User::query()->find($userId);
        }
        $user = $this->userCache[$userId];
        if ($user === null) {
            return false;
        }
        if ($user->hasRole('super-admin', 'admin') || $user->isSuperAdmin()) {
            return true;
        }

        try {
            return $user->hasPermissionTo($permission, 'admin');
        } catch (PermissionDoesNotExist) {
            return false;
        }
    }

    /** @param list<string> $reasons */
    private function simpleResult(string $skillCode, int $version, string $agentCode, string $status, string $mappingMode, array $reasons): SkillReadinessResultDto
    {
        return new SkillReadinessResultDto(
            skillCode: $skillCode,
            version: $version,
            agentCode: $agentCode,
            status: $status,
            executable: $status === SkillReadinessResultDto::STATUS_READY || $status === SkillReadinessResultDto::STATUS_DEGRADED,
            mappingMode: $mappingMode,
            reasons: $reasons,
        );
    }
}
