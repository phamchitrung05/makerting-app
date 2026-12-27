<?php

namespace Modules\AiAgentStudio\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\AiAgentStudio\Models\AiScenario;

/**
 * @mixin AiScenario
 */
class AiScenarioResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id'                    => (int) $this->id,
            'code'                  => (string) $this->code,
            'knowledge_domain'      => (string) $this->knowledge_domain,
            'title'                 => (string) $this->title,
            'trigger_summary'       => (string) $this->trigger_summary,
            'signals'               => is_array($this->signals_json) ? array_values($this->signals_json) : [],
            'exclusions'            => is_array($this->exclusions_json) ? array_values($this->exclusions_json) : [],
            'do_guidelines'         => (string) $this->do_guidelines,
            'dont_guidelines'       => $this->dont_guidelines,
            'examples'              => is_array($this->examples_json) ? array_values($this->examples_json) : [],
            'counter_examples'      => is_array($this->counter_examples_json) ? array_values($this->counter_examples_json) : [],
            'status'                => $this->status?->value ?? 'draft',
            'status_label'          => $this->status?->label() ?? '',
            'status_color'          => $this->status?->color() ?? 'secondary',
            'active_version_number' => (int) $this->active_version_number,
            'source_cluster_run_id' => $this->source_cluster_run_id,
            'source_cluster_label'  => $this->source_cluster_label,
            'distinct_box_count'    => (int) $this->distinct_box_count,
            'dynamic_price_risk'    => (bool) $this->dynamic_price_risk,
            'agent_ids'             => $this->whenLoaded('agentBindings', fn () => $this->agentBindings
                ->where('is_enabled', true)
                ->pluck('ai_agent_id')
                ->map(static fn ($id): int => (int) $id)
                ->values()
                ->all()),
            'versions'              => $this->whenLoaded('versions', fn () => $this->versions->map(static fn ($v): array => [
                'id'             => (int) $v->id,
                'version_number' => (int) $v->version_number,
                'change_note'    => $v->change_note,
                'created_at'     => $v->created_at?->toIso8601String(),
            ])->values()->all()),
            'episodes'              => $this->whenLoaded('episodes', fn () => $this->episodes->take(10)->map(static fn ($e): array => [
                'id'                     => (int) $e->id,
                'conversation_id'        => $e->conversation_id,
                'context_before'         => (string) $e->context_before,
                'signals'                => is_array($e->signals_json) ? array_values($e->signals_json) : [],
                'observed_action'        => $e->observed_action,
                'staff_response_excerpt' => $e->staff_response_excerpt,
                'outcome'                => (string) $e->outcome,
                'was_staff_corrected'    => (bool) $e->was_staff_corrected,
            ])->values()->all()),
            'episodes_count'        => $this->episodes_count !== null ? (int) $this->episodes_count : null,
            'approved_at'           => $this->approved_at?->toIso8601String(),
            'created_at'            => $this->created_at?->toIso8601String(),
            'updated_at'            => $this->updated_at?->toIso8601String(),
        ];
    }
}
