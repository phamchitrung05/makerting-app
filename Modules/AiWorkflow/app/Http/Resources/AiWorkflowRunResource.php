<?php

namespace Modules\AiWorkflow\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\AiWorkflow\Models\AiWorkflowRun;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa dữ liệu JSON cho `AiWorkflowRun` (kèm `steps`
 * nếu đã eager-load).
 * =====================================================================
 *
 * @mixin AiWorkflowRun
 */
class AiWorkflowRunResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $statusEnum = $this->resource->statusEnum();

        return [
            'id'                 => (int) $this->id,
            'workflow_id'        => (int) $this->workflow_id,
            'workflow_version'   => (int) $this->workflow_version,
            'correlation_type'   => (string) $this->correlation_type,
            'correlation_id'     => $this->correlation_id ? (int) $this->correlation_id : null,
            'status'             => $statusEnum->value,
            'status_label'       => $statusEnum->label(),
            'status_color'       => $statusEnum->color(),
            'is_active'          => $statusEnum->isActive(),
            'current_node_id'    => $this->current_node_id,
            'state_json'         => $this->state_json ?? [],
            'missing_slots_json' => $this->missing_slots_json ?? [],
            'reminder_count'     => (int) $this->reminder_count,
            'timeout_at'         => $this->timeout_at?->toIso8601String(),
            'timeout_handle'     => $this->timeout_handle,
            'is_sandbox'         => (bool) $this->is_sandbox,
            'is_shadow'          => (bool) $this->is_shadow,
            'run_mode'           => $this->is_sandbox ? 'sandbox' : ($this->is_shadow ? 'shadow' : 'live'),
            'steps_count'        => isset($this->steps_count) ? (int) $this->steps_count : ($this->relationLoaded('steps') ? $this->steps->count() : 0),
            'steps'              => $this->whenLoaded('steps', fn () => AiWorkflowRunStepResource::collection($this->steps)->resolve($request)),
            'started_at'         => $this->started_at?->toIso8601String(),
            'last_activity_at'   => $this->last_activity_at?->toIso8601String(),
            'completed_at'       => $this->completed_at?->toIso8601String(),
            'last_error'         => $this->last_error,
            'created_at'         => $this->created_at?->toIso8601String(),
            'updated_at'         => $this->updated_at?->toIso8601String(),
        ];
    }
}
