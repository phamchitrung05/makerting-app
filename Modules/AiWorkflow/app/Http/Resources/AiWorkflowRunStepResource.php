<?php

namespace Modules\AiWorkflow\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\AiWorkflow\Models\AiWorkflowRunStep;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa dữ liệu JSON cho `AiWorkflowRunStep`
 * phục vụ Debug & Replay từng bước trên Visual Canvas.
 * CÁC HÀM/METHOD TRONG FILE: toArray().
 * INPUT/OUTPUT CỦA CLASS (tổng thể): bước chạy → JSON, bảo toàn mã lượt AI dạng UUID.
 * =====================================================================
 *
 * @mixin AiWorkflowRunStep
 */
class AiWorkflowRunStepResource extends JsonResource
{
    /**
     * INPUT: Request và model bước chạy. OUTPUT: JSON giữ ai_execution_id dạng chuỗi hoặc null.
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'                => (int) $this->id,
            'run_id'            => (int) $this->run_id,
            'step_no'           => (int) $this->step_no,
            'node_id'           => (string) $this->node_id,
            'node_type'         => (string) $this->node_type,
            'execution_mode'    => (string) $this->execution_mode,
            'status'            => (string) $this->status,
            'input_json'        => $this->input_json ?? [],
            'output_json'       => $this->output_json ?? [],
            'edge_handle_taken' => $this->edge_handle_taken,
            'ai_execution_id'   => $this->ai_execution_id !== null && $this->ai_execution_id !== '' ? (string) $this->ai_execution_id : null,
            'duration_ms'       => (int) $this->duration_ms,
            'error_message'     => $this->error_message,
            'created_at'        => $this->created_at?->toIso8601String(),
        ];
    }
}
