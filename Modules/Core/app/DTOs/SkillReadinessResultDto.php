<?php

namespace Modules\Core\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến biểu diễn kết quả kiểm tra mức độ sẵn sàng
 * (`Readiness`) của một cặp `(Agent × Skill)`.
 * =====================================================================
 *
 * Thứ tự ưu tiên trạng thái:
 * `disabled` > `incompatible` > `blocked` > `degraded` > `ready`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Mã Skill, version, mã Agent, trạng thái, danh sách thiếu/bị chặn và lý do.
 * - OUTPUT: Readonly DTO bất biến xuất sang API & UI qua `toArray()`.
 * =====================================================================
 */
readonly class SkillReadinessResultDto
{
    public const STATUS_DISABLED = 'disabled';

    public const STATUS_INCOMPATIBLE = 'incompatible';

    public const STATUS_BLOCKED = 'blocked';

    public const STATUS_DEGRADED = 'degraded';

    public const STATUS_READY = 'ready';

    public const MAPPING_DECLARED = 'declared';

    public const MAPPING_PURE_INSTRUCTION = 'pure_instruction';

    public const MAPPING_LEGACY_UNMAPPED = 'legacy_unmapped';

    /**
     * @param  list<string>  $availableTools
     * @param  list<string>  $missingRequiredTools
     * @param  list<string>  $missingOptionalTools
     * @param  list<array{resource: string, operation: string, required: bool, reason: string}>  $missingResources
     * @param  list<array{when: string, tool: string, reason: string}>  $blockedBranches
     * @param  list<string>  $reasons
     */
    public function __construct(
        public string $skillCode,
        public int $version,
        public string $agentCode,
        public string $status,
        public bool $executable,
        public string $mappingMode,
        public array $availableTools = [],
        public array $missingRequiredTools = [],
        public array $missingOptionalTools = [],
        public array $missingResources = [],
        public array $blockedBranches = [],
        public array $reasons = [],
    ) {}

    /**
     * CHỨC NĂNG: Chuyển DTO sang mảng JSON ổn định cho API & Frontend Vuexy.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'skill'                  => $this->skillCode,
            'version'                => $this->version,
            'agent'                  => $this->agentCode,
            'status'                 => $this->status,
            'executable'             => $this->executable,
            'mapping_mode'           => $this->mappingMode,
            'available_tools'        => array_values($this->availableTools),
            'missing_required_tools' => array_values($this->missingRequiredTools),
            'missing_optional_tools' => array_values($this->missingOptionalTools),
            'missing_resources'      => array_values($this->missingResources),
            'blocked_branches'       => array_values($this->blockedBranches),
            'reasons'                => array_values($this->reasons),
        ];
    }
}
