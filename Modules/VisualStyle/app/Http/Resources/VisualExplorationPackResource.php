<?php

namespace Modules\VisualStyle\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\VisualStyle\Enums\VisualExplorationPackStatus;
use Modules\VisualStyle\Enums\VisualExplorationStrategy;
use Modules\VisualStyle\Models\VisualExplorationPack;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Resource chuẩn hóa dữ liệu JSON cho 1 bộ phương án phối
 * đa phương án (`VisualExplorationPack`) cùng danh sách biến thể.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - toArray(): xuất JSON chuẩn theo hợp đồng giao diện phối đa phương án.
 * =====================================================================
 *
 * @mixin VisualExplorationPack
 */
class VisualExplorationPackResource extends JsonResource
{
    /**
     * CHỨC NĂNG: Chuyển model `VisualExplorationPack` sang mảng JSON API.
     * INPUT : Request $request. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $strategyEnum = $this->strategy instanceof VisualExplorationStrategy
            ? $this->strategy
            : VisualExplorationStrategy::tryFrom((string) $this->strategy);

        $statusEnum = $this->status instanceof VisualExplorationPackStatus
            ? $this->status
            : VisualExplorationPackStatus::tryFrom((string) $this->status);

        $printProfile = is_array($this->print_profile_json) ? $this->print_profile_json : [];

        return [
            'id'                  => (int) $this->id,
            'case_id'             => (string) $this->case_id,
            'customer_id'         => $this->customer_id !== null ? (int) $this->customer_id : null,
            'design_type'         => (string) ($this->design_type ?? ''),
            'brief_text'          => (string) ($this->brief_text ?? ''),
            'print_profile'       => (object) $printProfile,
            'strategy'            => $strategyEnum?->value ?? (string) $this->strategy,
            'strategy_label'      => $strategyEnum?->label() ?? '',
            'variant_count'       => (int) $this->variant_count,
            'aspect_ratio'        => (string) ($this->aspect_ratio ?? ''),
            'image_model_id'      => $this->image_model_id !== null ? (int) $this->image_model_id : null,
            'status'              => $statusEnum?->value ?? (string) $this->status,
            'status_label'        => $statusEnum?->label() ?? '',
            'selected_variant_id' => $this->selected_variant_id !== null ? (int) $this->selected_variant_id : null,
            'selected_feedback'   => $this->selected_feedback !== null ? (string) $this->selected_feedback : null,
            'selected_at'         => $this->selected_at?->toIso8601String(),
            'estimated_cost_usd'  => (float) ($this->estimated_cost_usd ?? 0),
            'task_run_id'         => $this->task_run_id !== null ? (string) $this->task_run_id : null,
            'created_at'          => $this->created_at?->toIso8601String(),
            'variants'            => $this->relationLoaded('variants')
                ? VisualExplorationVariantResource::collection($this->variants)->resolve($request)
                : [],
        ];
    }
}
