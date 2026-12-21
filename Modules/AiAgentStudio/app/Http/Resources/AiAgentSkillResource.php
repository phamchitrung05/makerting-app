<?php

namespace Modules\AiAgentStudio\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa dữ liệu `AiAgentSkill` trả về cho Admin API.
 * =====================================================================
 */
class AiAgentSkillResource extends JsonResource
{
    /**
     * CHỨC NĂNG: Chuyển model `AiAgentSkill` sang mảng JSON chuẩn API.
     * INPUT: Request $request. OUTPUT: array<string, mixed>.
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'module_scope' => $this->module_scope,
            'description' => $this->description,
            'instructions' => $this->instructions,
            'files_json' => $this->files_json,
            'dependencies_json' => $this->dependencies_json,
            'mapping_mode' => $this->mappingMode(),
            'is_system' => (bool) $this->is_system,
            'is_active' => (bool) $this->is_active,
            'version' => (int) $this->version,
            'created_by' => $this->created_by,
            'updated_by' => $this->updated_by,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
