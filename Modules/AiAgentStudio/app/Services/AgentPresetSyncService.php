<?php

namespace Modules\AiAgentStudio\Services;

use Modules\AiAgentStudio\Contracts\AgentPresetContract;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đồng bộ Agent Preset từ Registry vào bảng `ai_agents`.
 * =====================================================================
 *
 * Bảo vệ tinh chỉnh của Admin trên Frontend:
 * - Nếu `code` chưa có trong `ai_agents` → tạo mới với `is_system = true`.
 * - Nếu `code` đã tồn tại và `$overwriteCustomized = false` → giữ nguyên
 *   `name`, `system_prompt`, `ai_provider_id`, `ai_model_id`, `temperature`,
 *   `max_steps`, `max_tokens`, `enabled_tools_json` mà Admin đã chỉnh; chỉ
 *   đảm bảo `is_system = true` và điền `output_schema_json` nếu đang trống.
 * - Khi Admin bấm "Khôi phục mặc định" (`$overwriteCustomized = true`) →
 *   đưa toàn bộ cấu hình về đúng định nghĩa Preset và tăng `version`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - syncAll() : đồng bộ toàn bộ Preset trong AgentPresetRegistry.
 * - syncOne() : đồng bộ 1 Preset cụ thể.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : AgentPresetRegistry + cờ `$overwriteCustomized`.
 * - OUTPUT: thống kê `{created, updated, skipped, total}` hoặc `AiAgent`.
 * =====================================================================
 */
class AgentPresetSyncService
{
    public function __construct(
        protected AgentPresetRegistry $registry,
    ) {}

    /**
     * CHỨC NĂNG: Đồng bộ toàn bộ Preset đã đăng ký vào bảng `ai_agents`.
     * INPUT: bool $overwriteCustomized (mặc định false — bảo vệ cấu hình Admin).
     * OUTPUT: array{created: int, updated: int, skipped: int, total: int}.
     * SIDE EFFECT: INSERT/UPDATE bảng `ai_agents`.
     */
    public function syncAll(bool $overwriteCustomized = false): array
    {
        $created = 0;
        $updated = 0;
        $skipped = 0;

        foreach ($this->registry->all() as $preset) {
            $exists = AiAgent::query()->where('code', $preset->code())->exists();
            $agent = $this->syncOne($preset, $overwriteCustomized);

            if (! $exists) {
                $created++;
            } elseif ($agent->wasChanged()) {
                $updated++;
            } else {
                $skipped++;
            }
        }

        return [
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'total' => $created + $updated + $skipped,
        ];
    }

    /**
     * CHỨC NĂNG: Đồng bộ 1 Preset vào bảng `ai_agents`.
     * INPUT: AgentPresetContract $preset, bool $overwriteCustomized.
     * OUTPUT: AiAgent bản ghi sau khi đồng bộ.
     * SIDE EFFECT: INSERT hoặc UPDATE `ai_agents`.
     */
    public function syncOne(AgentPresetContract $preset, bool $overwriteCustomized = false): AiAgent
    {
        $def = $preset->definition();
        $code = trim($preset->code());
        $existing = AiAgent::query()->where('code', $code)->first();

        $defaults = [
            'code' => $code,
            'name' => (string) ($def['name'] ?? $code),
            'module_scope' => $preset->moduleScope() ?: AiAgent::SCOPE_GENERAL,
            'description' => $def['description'] ?? null,
            'system_prompt' => (string) ($def['system_prompt'] ?? ''),
            'temperature' => (float) ($def['temperature'] ?? config('aiagentstudio.default_temperature', 0.40)),
            'max_steps' => (int) ($def['max_steps'] ?? config('aiagentstudio.default_max_steps', 6)),
            'max_tokens' => (int) ($def['max_tokens'] ?? config('aiagentstudio.default_max_tokens', 4096)),
            'enabled_tools_json' => is_array($def['enabled_tools_json'] ?? null) ? array_values($def['enabled_tools_json']) : [],
            'enabled_skills_json' => is_array($def['enabled_skills_json'] ?? null) ? array_values($def['enabled_skills_json']) : [],
            'allowed_knowledge_domains_json' => is_array($def['allowed_knowledge_domains_json'] ?? null) ? array_values($def['allowed_knowledge_domains_json']) : null,
            'allowed_query_entities_json' => is_array($def['allowed_query_entities_json'] ?? null) ? array_values($def['allowed_query_entities_json']) : null,
            'output_schema_json' => is_array($def['output_schema_json'] ?? null) ? $def['output_schema_json'] : null,
            'is_system' => true,
            'is_active' => (bool) ($def['is_active'] ?? true),
        ];

        if ($existing === null) {
            return AiAgent::create(array_merge($defaults, ['version' => 1]));
        }

        if ($overwriteCustomized) {
            $existing->fill($defaults);
            $existing->version = ((int) $existing->version) + 1;
            $existing->save();

            return $existing;
        }

        $dirty = false;
        if (! $existing->is_system) {
            $existing->is_system = true;
            $dirty = true;
        }

        if ($existing->output_schema_json === null && $defaults['output_schema_json'] !== null) {
            $existing->output_schema_json = $defaults['output_schema_json'];
            $dirty = true;
        }

        if ($existing->enabled_skills_json === null && $defaults['enabled_skills_json'] !== []) {
            $existing->enabled_skills_json = $defaults['enabled_skills_json'];
            $dirty = true;
        }

        if ($existing->allowed_knowledge_domains_json === null && $defaults['allowed_knowledge_domains_json'] !== null) {
            $existing->allowed_knowledge_domains_json = $defaults['allowed_knowledge_domains_json'];
            $dirty = true;
        }

        if ($existing->allowed_query_entities_json === null && $defaults['allowed_query_entities_json'] !== null) {
            $existing->allowed_query_entities_json = $defaults['allowed_query_entities_json'];
            $dirty = true;
        }

        if ($dirty) {
            $existing->save();
        }

        return $existing;
    }
}
