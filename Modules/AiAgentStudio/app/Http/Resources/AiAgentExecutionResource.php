<?php

namespace Modules\AiAgentStudio\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\TaskCenter\Models\AiUsageLog;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa dữ liệu `AiAgentExecution` trả về cho Admin API.
 * =====================================================================
 * Bao gồm trạng thái, kết quả văn bản/JSON, vết gọi tool (`tool_trace_json`),
 * liên kết `ai_run_id`/`task_run_id`/`conversation_id` và thống kê token/chi phí
 * từ `ai_usage_logs` (nếu đã phát sinh).
 * =====================================================================
 */
class AiAgentExecutionResource extends JsonResource
{
    /**
     * CHỨC NĂNG: Chuyển model `AiAgentExecution` sang mảng JSON chuẩn API.
     * INPUT: Request $request. OUTPUT: array<string, mixed>.
     */
    public function toArray(Request $request): array
    {
        $usageLog = $this->relationLoaded('usageLog')
            ? $this->usageLog
            : ($this->ai_run_id ? AiUsageLog::query()->where('ai_run_id', $this->ai_run_id)->first() : null);

        return [
            'id' => $this->id,
            'ai_agent_id' => $this->ai_agent_id,
            'agent' => $this->whenLoaded('agent', fn () => $this->agent ? [
                'id' => $this->agent->id,
                'code' => $this->agent->code,
                'name' => $this->agent->name,
                'module_scope' => $this->agent->module_scope,
            ] : null),
            'conversation_id' => $this->conversation_id,
            'ai_run_id' => $this->ai_run_id,
            'task_run_id' => $this->task_run_id,
            'initiated_by' => $this->initiated_by,
            'channel_group_id' => $this->channel_group_id,
            'status' => $this->status,
            'input_summary' => $this->input_summary,
            'has_compiled_prompt' => array_key_exists('has_compiled_prompt', $this->resource->getAttributes())
                ? (bool) $this->resource->getAttribute('has_compiled_prompt')
                : ! empty($this->compiled_prompt_json),
            'compiled_prompt_json' => $this->when(
                array_key_exists('compiled_prompt_json', $this->resource->getAttributes()),
                fn () => $this->compiled_prompt_json,
            ),
            'output_text' => $this->output_text,
            'output_data_json' => $this->output_data_json,
            'tool_trace_json' => $this->tool_trace_json ?? [],
            'error_code' => $this->error_code,
            'error_message' => $this->error_message,
            'usage' => $usageLog ? [
                'provider' => $usageLog->provider,
                'model' => $usageLog->model,
                'capability' => $usageLog->capability,
                'input_units' => (int) $usageLog->input_units,
                'output_units' => (int) $usageLog->output_units,
                'estimated_cost_usd' => $usageLog->estimated_cost_usd !== null
                    ? (float) $usageLog->estimated_cost_usd
                    : null,
            ] : null,
            'started_at' => $this->started_at?->toISOString(),
            'completed_at' => $this->completed_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
