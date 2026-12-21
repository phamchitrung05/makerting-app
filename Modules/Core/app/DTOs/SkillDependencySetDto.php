<?php

namespace Modules\Core\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến mô tả tập phụ thuộc của 1 Skill
 * (`tools`, `resources`, `knowledge_domains`, `skills`).
 * =====================================================================
 *
 * Phân biệt rõ 2 trạng thái trên `ai_agent_skills.dependencies_json`:
 * - `null`  → Skill cũ chưa khai báo (`legacy_unmapped`).
 * - Mảng có cấu trúc (kể cả mọi danh sách đều rỗng via `::empty()`) →
 *   đã khai báo tường minh (`pure_instruction` nếu rỗng, `declared` nếu có).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Các danh sách mã Tool/Resource/Knowledge/Skill phụ thuộc.
 * - OUTPUT: Readonly DTO bất biến hỗ trợ `toArray()`, `fromArray()`, `empty()`, `isEmpty()`.
 * =====================================================================
 */
readonly class SkillDependencySetDto
{
    /**
     * @param  list<string>  $requiredTools
     * @param  list<string>  $optionalTools
     * @param  list<array{tool: string, when: string}>  $conditionalTools
     * @param  list<array{resource: string, operation: string, required: bool}>  $resources
     * @param  list<string>  $knowledgeDomains
     * @param  list<string>  $requiredSkills
     */
    public function __construct(
        public array $requiredTools = [],
        public array $optionalTools = [],
        public array $conditionalTools = [],
        public array $resources = [],
        public array $knowledgeDomains = [],
        public array $requiredSkills = [],
    ) {}

    /**
     * CHỨC NĂNG: Trả bộ phụ thuộc rỗng tường minh cho Skill thuần hướng dẫn (`SK03`).
     * INPUT: không. OUTPUT: self.
     */
    public static function empty(): self
    {
        return new self();
    }

    /**
     * CHỨC NĂNG: Kiểm tra Skill có khai báo bất kỳ phụ thuộc nào không.
     * INPUT: không. OUTPUT: bool.
     */
    public function isEmpty(): bool
    {
        return $this->requiredTools === []
            && $this->optionalTools === []
            && $this->conditionalTools === []
            && $this->resources === []
            && $this->knowledgeDomains === []
            && $this->requiredSkills === [];
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa DTO sang mảng JSON chuẩn lưu vào cột `dependencies_json`.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'tools' => [
                'required'    => array_values(array_unique($this->requiredTools)),
                'optional'    => array_values(array_unique($this->optionalTools)),
                'conditional' => array_values($this->conditionalTools),
            ],
            'resources'         => array_values($this->resources),
            'knowledge_domains' => array_values(array_unique($this->knowledgeDomains)),
            'skills'            => array_values(array_unique($this->requiredSkills)),
        ];
    }

    /**
     * CHỨC NĂNG: Khởi tạo DTO từ mảng JSON đã validate (`dependencies_json`).
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $tools = is_array($data['tools'] ?? null) ? $data['tools'] : [];

        $normalizeStrings = static function (mixed $raw): array {
            if (! is_array($raw)) {
                return [];
            }

            $out = [];
            foreach ($raw as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $out[] = trim($item);
                }
            }

            return array_values(array_unique($out));
        };

        $conditional = [];
        if (is_array($tools['conditional'] ?? null)) {
            foreach ($tools['conditional'] as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $tool = trim((string) ($entry['tool'] ?? ''));
                $when = trim((string) ($entry['when'] ?? ''));
                if ($tool !== '' && $when !== '') {
                    $conditional[] = ['tool' => $tool, 'when' => $when];
                }
            }
        }

        $resources = [];
        if (is_array($data['resources'] ?? null)) {
            foreach ($data['resources'] as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $resource = strtolower(trim((string) ($entry['resource'] ?? '')));
                $operation = strtolower(trim((string) ($entry['operation'] ?? 'query')));
                if ($resource !== '' && $operation !== '') {
                    $resources[] = [
                        'resource'  => $resource,
                        'operation' => $operation,
                        'required'  => (bool) ($entry['required'] ?? true),
                    ];
                }
            }
        }

        return new self(
            requiredTools: $normalizeStrings($tools['required'] ?? []),
            optionalTools: $normalizeStrings($tools['optional'] ?? []),
            conditionalTools: $conditional,
            resources: $resources,
            knowledgeDomains: $normalizeStrings($data['knowledge_domains'] ?? []),
            requiredSkills: $normalizeStrings($data['skills'] ?? []),
        );
    }
}
