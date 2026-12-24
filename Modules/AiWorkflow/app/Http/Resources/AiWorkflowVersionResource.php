<?php

namespace Modules\AiWorkflow\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\AiWorkflow\Models\AiWorkflowVersion;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa dữ liệu JSON cho `AiWorkflowVersion`.
 * =====================================================================
 *
 * @mixin AiWorkflowVersion
 */
class AiWorkflowVersionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'                    => (int) $this->id,
            'workflow_id'           => (int) $this->workflow_id,
            'version'               => (int) $this->version,
            'name'                  => $this->name,
            'trigger_type'          => $this->trigger_type,
            'trigger_config_json'   => $this->trigger_config_json,
            'graph_json'            => $this->graph_json ?? ['nodes' => [], 'edges' => []],
            'variables_schema_json' => $this->variables_schema_json,
            'settings_json'         => $this->settings_json,
            'checksum'              => $this->checksum,
            'change_note'           => $this->change_note,
            'published_by'          => $this->published_by ? (int) $this->published_by : null,
            'published_at'          => $this->published_at?->toIso8601String(),
            'created_at'            => $this->created_at?->toIso8601String(),
        ];
    }
}
