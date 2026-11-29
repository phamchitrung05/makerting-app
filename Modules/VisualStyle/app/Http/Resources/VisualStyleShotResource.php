<?php

namespace Modules\VisualStyle\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Serialize một góc chụp (VisualStyleShot) cho API/UI.
 * =====================================================================
 *
 * Chuyển model VisualStyleShot thành cấu trúc JSON thống nhất gồm code,
 * tên, mô tả, override composition/camera, prompt_suffix, tỷ lệ gợi ý
 * và trạng thái hoạt động.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - toArray(): Serialize thuộc tính shot sang mảng JSON.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : VisualStyleShot và Request.
 * - OUTPUT: array chuẩn cho BaseResponse.
 * =====================================================================
 */
class VisualStyleShotResource extends JsonResource
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Chuyển VisualStyleShot thành mảng trả về API
     * =====================================================================
     *
     * INPUT:
     * - Request $request
     *
     * OUTPUT:
     * - array thông tin shot đầy đủ
     *
     * SIDE EFFECT:
     * - Chỉ đọc thuộc tính model; không ghi DB.
     *
     * EXCEPTION/TRANSACTION:
     * - Không mở transaction.
     * =====================================================================
     */
    public function toArray(Request $request): array
    {
        return [
            'id'                        => $this->id,
            'visual_style_id'           => $this->visual_style_id,
            'code'                      => $this->code,
            'name'                      => $this->name,
            'description'               => $this->description,
            'composition_override_json' => $this->composition_override_json,
            'camera_override_json'      => $this->camera_override_json,
            'prompt_suffix'             => $this->prompt_suffix,
            'suggested_aspect_ratio'    => $this->suggested_aspect_ratio,
            'sort_order'                => $this->sort_order,
            'is_active'                 => (bool) $this->is_active,
            'created_at'                => $this->created_at?->toIso8601String(),
            'updated_at'                => $this->updated_at?->toIso8601String(),
        ];
    }
}
