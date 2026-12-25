<?php

namespace Modules\Imposition\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Imposition\Models\ImpositionSheetPreset;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: API Resource biến đổi Model `ImpositionSheetPreset`
 * sang payload JSON ổn định cho Frontend Vuexy & tab Cài đặt phôi in.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - toArray(): ánh xạ thông số kích thước, lề, `safe_box`, dấu bon và profile `.plt`.
 *
 * @mixin ImpositionSheetPreset
 * =====================================================================
 */
class SheetPresetResource extends JsonResource
{
    /**
     * CHỨC NĂNG: Định dạng bản ghi `ImpositionSheetPreset` sang mảng JSON nhất quán.
     * INPUT : Request $request. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'                    => (int) $this->id,
            'name'                  => (string) $this->name,
            'code'                  => (string) $this->code,
            'width_mm'              => (float) $this->width_mm,
            'height_mm'             => (float) $this->height_mm,
            'margin_top_mm'         => (float) $this->margin_top_mm,
            'margin_right_mm'       => (float) $this->margin_right_mm,
            'margin_bottom_mm'      => (float) $this->margin_bottom_mm,
            'margin_left_mm'        => (float) $this->margin_left_mm,
            'safe_box_json'         => $this->safe_box_json,
            'default_gap_mm'        => (float) $this->default_gap_mm,
            'template_pdf_path'     => $this->template_pdf_path,
            'template_plt_path'     => $this->template_plt_path,
            'has_template_pdf'      => ! empty($this->template_pdf_path),
            'has_template_plt'      => ! empty($this->template_plt_path),
            'marks_json'            => $this->marks_json ?? [],
            'plt_profile_json'      => $this->plt_profile_json ?? [],
            'cut_layer_config_json' => $this->cut_layer_config_json ?? [],
            'is_default'            => (bool) $this->is_default,
            'is_active'             => (bool) $this->is_active,
            'created_at'            => $this->created_at?->toIso8601String(),
            'updated_at'            => $this->updated_at?->toIso8601String(),
        ];
    }
}
