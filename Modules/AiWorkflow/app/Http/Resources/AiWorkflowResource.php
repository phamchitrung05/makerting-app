<?php

namespace Modules\AiWorkflow\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\AiWorkflow\Models\AiWorkflow;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa dữ liệu JSON cho `AiWorkflow`.
 * =====================================================================
 *
 * @mixin AiWorkflow
 */
class AiWorkflowResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $statusEnum = $this->resource->statusEnum();

        return [
            'id'                    => (int) $this->id,
            'code'                  => $this->code,
            'name'                  => $this->name,
            'description'           => $this->description,
            'module_scope'          => $this->module_scope,
            'trigger_type'          => $this->trigger_type,
            'trigger_config_json'   => $this->trigger_config_json,
            'graph_json'            => $this->graph_json ?? ['nodes' => [], 'edges' => []],
            'variables_schema_json' => $this->variables_schema_json,
            'settings_json'         => $this->settings_json,
            'status'                => $statusEnum->value,
            'status_label'          => $statusEnum->label(),
            'status_color'          => $statusEnum->color(),
            'published_version'     => $this->published_version ? (int) $this->published_version : null,
            'is_system'             => (bool) $this->is_system,
            'is_active'             => (bool) $this->is_active,
            'runs_count'            => isset($this->runs_count) ? (int) $this->runs_count : 0,
            'waiting_runs_count'    => isset($this->waiting_runs_count) ? (int) $this->waiting_runs_count : 0,
            'schedule_summary'      => $this->resource->getAttribute('schedule_summary'),
            'created_by'            => $this->created_by ? (int) $this->created_by : null,
            'updated_by'            => $this->updated_by ? (int) $this->updated_by : null,
            'created_at'            => $this->created_at?->toIso8601String(),
            'updated_at'            => $this->updated_at?->toIso8601String(),
        ];
    }
}
