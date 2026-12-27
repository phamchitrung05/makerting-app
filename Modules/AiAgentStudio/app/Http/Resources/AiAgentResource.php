<?php

namespace Modules\AiAgentStudio\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa dữ liệu `AiAgent` trả về cho Admin API.
 * =====================================================================
 * Chỉ xuất metadata an toàn của provider/model (không bao giờ lộ api_key),
 * kèm `slug`, `enabled_tools_json` sạch, cờ `has_structured_output` và
 * số lượt thực thi `executions_count`.
 * =====================================================================
 */
class AiAgentResource extends JsonResource
{
    /**
     * CHỨC NĂNG: Chuyển model `AiAgent` sang mảng JSON chuẩn API.
     * INPUT: Request $request. OUTPUT: array<string, mixed>.
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'slug' => $this->slug_text,
            'module_scope' => $this->module_scope,
            'description' => $this->description,
            'system_prompt' => $this->system_prompt,
            'ai_provider_id' => $this->ai_provider_id,
            'ai_model_id' => $this->ai_model_id,
            'writing_profile_id' => $this->writing_profile_id ? (int) $this->writing_profile_id : null,
            'temperature' => (float) $this->temperature,
            'max_steps' => (int) $this->max_steps,
            'max_tokens' => (int) $this->max_tokens,
            'enabled_tools_json' => $this->enabledTools(),
            'enabled_skills_json' => $this->enabledSkills(),
            'allowed_knowledge_domains_json' => $this->allowedKnowledgeDomains(),
            'allowed_query_entities_json' => $this->allowedQueryEntities(),
            'output_schema_json' => $this->output_schema_json,
            'has_structured_output' => $this->hasStructuredOutput(),
            'is_system' => (bool) $this->is_system,
            'is_active' => (bool) $this->is_active,
            'scenarios_enabled' => (bool) $this->scenarios_enabled,
            'version' => (int) $this->version,
            'executions_count' => $this->whenCounted('executions'),
            'provider' => $this->whenLoaded('provider', fn () => $this->provider ? [
                'id' => $this->provider->id,
                'key' => $this->provider->key,
                'name' => $this->provider->name,
                'driver' => $this->provider->driver,
                'is_active' => (bool) $this->provider->is_active,
            ] : null),
            'model' => $this->whenLoaded('model', fn () => $this->model ? [
                'id' => $this->model->id,
                'remote_model_id' => $this->model->remote_model_id,
                'label' => $this->model->label,
                'capabilities' => $this->model->capabilities(),
            ] : null),
            'created_by' => $this->created_by,
            'updated_by' => $this->updated_by,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
