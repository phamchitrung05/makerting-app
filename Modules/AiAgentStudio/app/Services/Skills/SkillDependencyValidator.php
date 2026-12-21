<?php

namespace Modules\AiAgentStudio\Services\Skills;

use Illuminate\Support\Facades\Validator;
use Modules\AiAgentStudio\Models\AiAgentSkill;
use Modules\AiAgentStudio\Rules\ValidSkillDependenciesRule;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\HasSkillDependenciesContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\Contracts\SupportsTypedFiltersContract;
use Modules\Core\DTOs\SkillDependencySetDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra tính hợp lệ ngữ nghĩa của tập phụ thuộc Skill
 * (`Tool`, `Resource + operation`, `when`, `Skill → Skill` chống vòng lặp).
 * =====================================================================
 *
 * Dùng chung cho:
 * - API `POST /skills/validate` (kiểm tra trước khi lưu trên UI).
 * - `SkillReadinessResolver` (phát hiện `incompatible` khi Tool/Resource bị gỡ
 *   hoặc xuất hiện vòng lặp phụ thuộc `SK13`).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `SkillDependencySetDto` (hoặc payload thô) + mã Skill tùy chọn.
 * - OUTPUT: Mảng `{valid, errors[], warnings[], cycle}` không ném exception.
 * =====================================================================
 */
class SkillDependencyValidator
{
    public function __construct(
        protected AgentToolRegistryContract $toolRegistry,
        protected QueryableEntityRegistryContract $entityRegistry,
        protected ?AgentSkillRegistryContract $skillRegistry = null,
    ) {}

    /**
     * CHỨC NĂNG: Validate payload thô từ API (`/skills/validate`), gồm cả schema `SK02`.
     * INPUT: mixed $rawDependencies, ?string $skillCode.
     * OUTPUT: array{valid: bool, errors: list<array{code: string, path: string, message: string}>, warnings: list<array{code: string, path: string, message: string}>, cycle: list<string>|null}.
     */
    public function validatePayload(mixed $rawDependencies, ?string $skillCode = null): array
    {
        if ($rawDependencies === null) {
            return $this->formatResult([], [
                [
                    'code'    => 'legacy_unmapped',
                    'path'    => 'dependencies_json',
                    'message' => 'Skill chưa khai báo phụ thuộc (legacy_unmapped) — hệ thống giữ nguyên hành vi cũ.',
                ],
            ], null);
        }

        $schemaValidator = Validator::make(
            ['dependencies_json' => $rawDependencies],
            ['dependencies_json' => [new ValidSkillDependenciesRule()]]
        );

        if ($schemaValidator->fails()) {
            $errors = [];
            foreach ($schemaValidator->errors()->get('dependencies_json') as $msg) {
                $errors[] = [
                    'code'    => 'invalid_schema',
                    'path'    => 'dependencies_json',
                    'message' => (string) $msg,
                ];
            }

            return $this->formatResult($errors, [], null);
        }

        $dto = SkillDependencySetDto::fromArray(is_array($rawDependencies) ? $rawDependencies : []);

        return $this->validateDto($dto, $skillCode);
    }

    /**
     * CHỨC NĂNG: Kiểm tra ngữ nghĩa tập phụ thuộc đã qua chuẩn hóa DTO.
     * INPUT: SkillDependencySetDto $deps, ?string $skillCode, ?array $skillOverrides.
     * OUTPUT: array{valid: bool, errors: list<array{code: string, path: string, message: string}>, warnings: list<array{code: string, path: string, message: string}>, cycle: list<string>|null}.
     *
     * @param  array<string, SkillDependencySetDto|null>|null  $skillOverrides
     */
    public function validateDto(
        SkillDependencySetDto $deps,
        ?string $skillCode = null,
        ?array $skillOverrides = null,
    ): array {
        $errors = [];
        $warnings = [];

        if ($deps->isEmpty()) {
            return $this->formatResult([], [], null);
        }

        // 1. Kiểm tra Tool bắt buộc và tùy chọn.
        foreach (['required' => $deps->requiredTools, 'optional' => $deps->optionalTools] as $group => $toolKeys) {
            foreach ($toolKeys as $idx => $toolKey) {
                if (! $this->toolRegistry->has($toolKey)) {
                    $errors[] = [
                        'code'    => 'unknown_tool',
                        'path'    => "dependencies_json.tools.{$group}.{$idx}",
                        'message' => "Tool '{$toolKey}' chưa được đăng ký trong AgentToolRegistry.",
                    ];
                }
            }
        }

        // 2. Kiểm tra Tool có điều kiện & danh sách mã `when` hợp lệ (không eval).
        $allowedConditions = $this->allowedConditions();
        foreach ($deps->conditionalTools as $idx => $entry) {
            $toolKey = $entry['tool'];
            $when = $entry['when'];

            if (! $this->toolRegistry->has($toolKey)) {
                $errors[] = [
                    'code'    => 'unknown_tool',
                    'path'    => "dependencies_json.tools.conditional.{$idx}.tool",
                    'message' => "Tool điều kiện '{$toolKey}' chưa được đăng ký trong AgentToolRegistry.",
                ];
            }

            if (! in_array($when, $allowedConditions, true)) {
                $errors[] = [
                    'code'    => 'unknown_condition',
                    'path'    => "dependencies_json.tools.conditional.{$idx}.when",
                    'message' => "Mã điều kiện '{$when}' không nằm trong danh sách cho phép (aiagentstudio.skills.allowed_conditions).",
                ];
            }
        }

        // 3. Kiểm tra Resource & operation được entity hỗ trợ.
        foreach ($deps->resources as $idx => $entry) {
            $resourceKey = strtolower(trim($entry['resource']));
            $operation = strtolower(trim($entry['operation']));
            $entity = $this->entityRegistry->get($resourceKey);

            if ($entity === null) {
                $errors[] = [
                    'code'    => 'unknown_resource',
                    'path'    => "dependencies_json.resources.{$idx}.resource",
                    'message' => "Nguồn dữ liệu '{$resourceKey}' chưa được đăng ký trong QueryableEntityRegistry.",
                ];

                continue;
            }

            $supportedOps = $entity instanceof SupportsTypedFiltersContract
                ? array_values(array_unique(array_map('strtolower', $entity->supportedOperations())))
                : ['query'];

            if (! in_array($operation, $supportedOps, true)) {
                $errors[] = [
                    'code'    => 'unsupported_operation',
                    'path'    => "dependencies_json.resources.{$idx}.operation",
                    'message' => "Nguồn dữ liệu '{$resourceKey}' không hỗ trợ phép toán '{$operation}' (chỉ hỗ trợ: " . implode(', ', $supportedOps) . ').',
                ];
            }
        }

        // 4. Kiểm tra trùng lặp giữa required & optional (cảnh báo nhẹ).
        $overlap = array_values(array_intersect($deps->requiredTools, $deps->optionalTools));
        foreach ($overlap as $dupTool) {
            $warnings[] = [
                'code'    => 'duplicate_tool_declaration',
                'path'    => 'dependencies_json.tools',
                'message' => "Tool '{$dupTool}' xuất hiện ở cả required và optional (ưu tiên required).",
            ];
        }

        // 5. Kiểm tra Skill phụ thuộc tồn tại và phát hiện vòng lặp Skill -> Skill (SK13).
        $cycle = null;
        if ($deps->requiredSkills !== []) {
            $graph = $this->buildDependencyGraph($skillCode, $deps, $skillOverrides);

            foreach ($deps->requiredSkills as $idx => $refSkill) {
                if ($skillCode !== null && $refSkill === $skillCode) {
                    $cycle = [$skillCode, $skillCode];
                    $errors[] = [
                        'code'    => 'skill_dependency_cycle',
                        'path'    => "dependencies_json.skills.{$idx}",
                        'message' => "Skill '{$skillCode}' tự phụ thuộc vào chính nó.",
                    ];

                    continue;
                }

                if (! array_key_exists($refSkill, $graph)) {
                    $errors[] = [
                        'code'    => 'unknown_skill',
                        'path'    => "dependencies_json.skills.{$idx}",
                        'message' => "Skill phụ thuộc '{$refSkill}' không tồn tại trong DB hoặc AgentSkillRegistry.",
                    ];
                }
            }

            if ($cycle === null && $skillCode !== null && trim($skillCode) !== '') {
                $cycle = $this->detectCycleFrom($skillCode, $graph);
                if ($cycle !== null) {
                    $errors[] = [
                        'code'    => 'skill_dependency_cycle',
                        'path'    => 'dependencies_json.skills',
                        'message' => 'Phát hiện vòng lặp phụ thuộc Skill: ' . implode(' → ', $cycle) . '.',
                    ];
                }
            }
        }

        return $this->formatResult($errors, $warnings, $cycle);
    }

    /**
     * CHỨC NĂNG: Trả danh sách mã điều kiện (`when`) được phép từ config.
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function allowedConditions(): array
    {
        $raw = config('aiagentstudio.skills.allowed_conditions', []);

        return is_array($raw)
            ? array_values(array_unique(array_filter(array_map('strval', $raw), static fn (string $s): bool => trim($s) !== '')))
            : [];
    }

    /**
     * CHỨC NĂNG: Xây dựng đồ thị phụ thuộc `skillCode => list<refSkillCode>`.
     *
     * @param  array<string, SkillDependencySetDto|null>|null  $skillOverrides
     * @return array<string, list<string>>
     */
    protected function buildDependencyGraph(
        ?string $skillCode,
        SkillDependencySetDto $currentDeps,
        ?array $skillOverrides,
    ): array {
        $graph = [];

        $dbSkills = AiAgentSkill::query()->get(['code', 'dependencies_json']);
        foreach ($dbSkills as $skill) {
            $dto = $skill->dependencySet();
            $graph[$skill->code] = $dto?->requiredSkills ?? [];
        }

        if ($this->skillRegistry !== null) {
            foreach ($this->skillRegistry->all() as $code => $registered) {
                if (array_key_exists($code, $graph)) {
                    continue;
                }
                $dto = $registered instanceof HasSkillDependenciesContract ? $registered->dependencies() : null;
                $graph[$code] = $dto?->requiredSkills ?? [];
            }
        }

        if (is_array($skillOverrides)) {
            foreach ($skillOverrides as $code => $dto) {
                $graph[$code] = $dto?->requiredSkills ?? [];
            }
        }

        if ($skillCode !== null && trim($skillCode) !== '') {
            $graph[$skillCode] = $currentDeps->requiredSkills;
        }

        return $graph;
    }

    /**
     * CHỨC NĂNG: Phát hiện chu trình (cycle) xuất phát từ `$start` bằng DFS 3 màu.
     *
     * @param  array<string, list<string>>  $graph
     * @return list<string>|null
     */
    protected function detectCycleFrom(string $start, array $graph): ?array
    {
        $state = []; // 1 = visiting, 2 = visited
        $stack = [];

        $dfs = static function (string $node) use (&$dfs, &$state, &$stack, $graph): ?array {
            $state[$node] = 1;
            $stack[] = $node;

            foreach ($graph[$node] ?? [] as $next) {
                if (! array_key_exists($next, $graph)) {
                    continue;
                }
                if (($state[$next] ?? 0) === 1) {
                    $idx = array_search($next, $stack, true);
                    $slice = $idx !== false ? array_slice($stack, $idx) : $stack;
                    $slice[] = $next;

                    return array_values($slice);
                }
                if (($state[$next] ?? 0) === 0) {
                    $found = $dfs($next);
                    if ($found !== null) {
                        return $found;
                    }
                }
            }

            array_pop($stack);
            $state[$node] = 2;

            return null;
        };

        return $dfs($start);
    }

    /**
     * @param  list<array{code: string, path: string, message: string}>  $errors
     * @param  list<array{code: string, path: string, message: string}>  $warnings
     * @param  list<string>|null  $cycle
     * @return array{valid: bool, errors: list<array{code: string, path: string, message: string}>, warnings: list<array{code: string, path: string, message: string}>, cycle: list<string>|null}
     */
    private function formatResult(array $errors, array $warnings, ?array $cycle): array
    {
        return [
            'valid'    => $errors === [],
            'errors'   => $errors,
            'warnings' => $warnings,
            'cycle'    => $cycle,
        ];
    }
}
