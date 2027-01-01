<?php

namespace Modules\VisualStyle\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Media\DTOs\MediaItemDto;
use Modules\VisualStyle\Enums\VisualExplorationAngle;
use Modules\VisualStyle\Enums\VisualExplorationVariantStatus;
use Modules\VisualStyle\Models\VisualExplorationVariant;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Resource chuẩn hóa dữ liệu JSON cho 1 biến thể phương
 * án (`VisualExplorationVariant`), kèm Style nền và ảnh đã sinh.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - toArray(): xuất JSON gồm dải màu và cảnh báo của bản phối đã nạp cùng phương án.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Biến thể và quan hệ đã nạp → dữ liệu thẻ phương án.
 * =====================================================================
 *
 * @mixin VisualExplorationVariant
 */
class VisualExplorationVariantResource extends JsonResource
{
    /**
     * CHỨC NĂNG: Chuyển model `VisualExplorationVariant` sang mảng JSON API.
     * INPUT : Request $request. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $angleKey = $this->angle_key instanceof VisualExplorationAngle
            ? $this->angle_key->value
            : (string) ($this->angle_key ?? '');

        $statusEnum = $this->status instanceof VisualExplorationVariantStatus
            ? $this->status
            : VisualExplorationVariantStatus::tryFrom((string) $this->status);

        $style = null;
        if ($this->relationLoaded('style') && $this->style !== null) {
            $style = [
                'id'   => (int) $this->style->id,
                'name' => (string) $this->style->name,
            ];
        }

        $image = null;
        if ($this->relationLoaded('mediaAsset') && $this->mediaAsset !== null) {
            $dto = MediaItemDto::fromModel($this->mediaAsset);
            $image = [
                'id'           => $dto->id,
                'url'          => $dto->url,
                'thumb_url'    => $dto->conversions['thumb'] ?? $dto->url,
                'featured_url' => $dto->conversions['featured'] ?? $dto->url,
            ];
        }

        $dnaSources = is_array($this->dna_sources_json) ? $this->dna_sources_json : [];

        return [
            'id'            => (int) $this->id,
            'slot_code'     => (string) $this->slot_code,
            'label'         => (string) ($this->label ?? ''),
            'angle_key'     => $angleKey,
            'style'         => $style,
            'dna_sources'   => (object) $dnaSources,
            'rationale'     => (string) ($this->rationale_text ?? ''),
            'palette_hex'   => $this->relationLoaded('mix') ? ($this->mix?->resolved_dna_json['color_mood']['palette_hex'] ?? []) : [],
            'warnings'      => $this->relationLoaded('mix') ? ($this->mix?->warnings_json ?? []) : [],
            'prompt'        => (string) ($this->compiled_prompt_text ?? ''),
            'status'        => $statusEnum?->value ?? (string) $this->status,
            'status_label'  => $statusEnum?->label() ?? '',
            'error_message' => $this->error_message !== null ? (string) $this->error_message : null,
            'is_selected'   => (bool) $this->is_selected,
            'image'         => $image,
        ];
    }
}
