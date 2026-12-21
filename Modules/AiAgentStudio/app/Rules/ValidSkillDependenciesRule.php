<?php

namespace Modules\AiAgentStudio\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra cấu trúc hợp lệ cho cột `dependencies_json`
 * của AI Agent Skill (`SK02`).
 * =====================================================================
 *
 * Quy tắc áp dụng:
 * - Cho phép `null` (`legacy_unmapped`) hoặc mảng cấu trúc rỗng (`pure_instruction`).
 * - Chặn key lạ ngoài `tools`, `resources`, `knowledge_domains`, `skills`.
 * - Trong `tools`: chỉ cho phép `required`, `optional`, `conditional` (`{tool, when}`).
 * - Trong `resources`: mỗi phần tử có `{resource, operation, required?}`,
 *   `operation` thuộc `query | count | sum`.
 * - Các mã định danh chỉ gồm `a-z`, `0-9`, `.`, `_`, `-` (không rỗng, không traversal).
 * =====================================================================
 */
class ValidSkillDependenciesRule implements ValidationRule
{
    private const ALLOWED_ROOT_KEYS = ['tools', 'resources', 'knowledge_domains', 'skills'];

    private const ALLOWED_TOOL_GROUPS = ['required', 'optional', 'conditional'];

    private const ALLOWED_RESOURCE_OPS = ['query', 'count', 'sum'];

    private const KEY_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,120}$/';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null) {
            return;
        }

        if (! is_array($value)) {
            $fail('dependencies_json phải là object/array hợp lệ hoặc null.');

            return;
        }

        if ($value === []) {
            return;
        }

        if (array_is_list($value)) {
            $fail('dependencies_json phải là object có các khóa tools, resources, knowledge_domains hoặc skills.');

            return;
        }

        $extraKeys = array_diff(array_keys($value), self::ALLOWED_ROOT_KEYS);
        if ($extraKeys !== []) {
            $fail('dependencies_json chứa khóa không hợp lệ: ' . implode(', ', array_map('strval', $extraKeys)) . '.');

            return;
        }

        if (array_key_exists('tools', $value) && ! $this->validateToolsSection($value['tools'], $fail)) {
            return;
        }

        if (array_key_exists('resources', $value) && ! $this->validateResourcesSection($value['resources'], $fail)) {
            return;
        }

        foreach (['knowledge_domains', 'skills'] as $listKey) {
            if (array_key_exists($listKey, $value) && ! $this->validateKeyList($value[$listKey], "dependencies_json.{$listKey}", $fail)) {
                return;
            }
        }
    }

    private function validateToolsSection(mixed $tools, Closure $fail): bool
    {
        if (! is_array($tools) || ($tools !== [] && array_is_list($tools))) {
            $fail('dependencies_json.tools phải là object gồm required, optional hoặc conditional.');

            return false;
        }

        $extraGroups = array_diff(array_keys($tools), self::ALLOWED_TOOL_GROUPS);
        if ($extraGroups !== []) {
            $fail('dependencies_json.tools chứa nhóm không hợp lệ: ' . implode(', ', array_map('strval', $extraGroups)) . '.');

            return false;
        }

        foreach (['required', 'optional'] as $group) {
            if (array_key_exists($group, $tools) && ! $this->validateKeyList($tools[$group], "dependencies_json.tools.{$group}", $fail)) {
                return false;
            }
        }

        if (array_key_exists('conditional', $tools)) {
            if (! is_array($tools['conditional']) || ! array_is_list($tools['conditional'])) {
                $fail('dependencies_json.tools.conditional phải là mảng danh sách {tool, when}.');

                return false;
            }

            foreach ($tools['conditional'] as $idx => $entry) {
                if (! is_array($entry) || array_is_list($entry)) {
                    $fail("dependencies_json.tools.conditional.{$idx} phải là object {tool, when}.");

                    return false;
                }

                $extra = array_diff(array_keys($entry), ['tool', 'when']);
                if ($extra !== []) {
                    $fail("dependencies_json.tools.conditional.{$idx} chứa thuộc tính không hợp lệ.");

                    return false;
                }

                $tool = $entry['tool'] ?? null;
                $when = $entry['when'] ?? null;
                if (! is_string($tool) || preg_match(self::KEY_PATTERN, $tool) !== 1) {
                    $fail("dependencies_json.tools.conditional.{$idx}.tool không hợp lệ.");

                    return false;
                }

                if (! is_string($when) || preg_match(self::KEY_PATTERN, $when) !== 1) {
                    $fail("dependencies_json.tools.conditional.{$idx}.when không hợp lệ.");

                    return false;
                }
            }
        }

        return true;
    }

    private function validateResourcesSection(mixed $resources, Closure $fail): bool
    {
        if (! is_array($resources) || ! array_is_list($resources)) {
            $fail('dependencies_json.resources phải là mảng danh sách {resource, operation, required}.');

            return false;
        }

        foreach ($resources as $idx => $entry) {
            if (! is_array($entry) || array_is_list($entry)) {
                $fail("dependencies_json.resources.{$idx} phải là object {resource, operation, required}.");

                return false;
            }

            $extra = array_diff(array_keys($entry), ['resource', 'operation', 'required']);
            if ($extra !== []) {
                $fail("dependencies_json.resources.{$idx} chứa thuộc tính không hợp lệ.");

                return false;
            }

            $resource = $entry['resource'] ?? null;
            $operation = $entry['operation'] ?? null;
            if (! is_string($resource) || preg_match(self::KEY_PATTERN, $resource) !== 1) {
                $fail("dependencies_json.resources.{$idx}.resource không hợp lệ.");

                return false;
            }

            if (! is_string($operation) || ! in_array($operation, self::ALLOWED_RESOURCE_OPS, true)) {
                $fail("dependencies_json.resources.{$idx}.operation chỉ nhận query, count hoặc sum.");

                return false;
            }

            if (array_key_exists('required', $entry) && ! is_bool($entry['required'])) {
                $fail("dependencies_json.resources.{$idx}.required phải là kiểu boolean.");

                return false;
            }
        }

        return true;
    }

    private function validateKeyList(mixed $items, string $path, Closure $fail): bool
    {
        if (! is_array($items) || ! array_is_list($items)) {
            $fail("{$path} phải là mảng danh sách chuỗi mã.");

            return false;
        }

        foreach ($items as $idx => $item) {
            if (! is_string($item) || preg_match(self::KEY_PATTERN, $item) !== 1) {
                $fail("{$path}.{$idx} chứa mã không hợp lệ.");

                return false;
            }
        }

        return true;
    }
}
