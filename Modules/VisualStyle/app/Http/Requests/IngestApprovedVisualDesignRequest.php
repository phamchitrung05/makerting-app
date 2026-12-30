<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\VisualStyle\Enums\VisualDesignType;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra dữ liệu đầu vào khi nạp mẫu khách đã chốt.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE: authorize(), rules().
 * =====================================================================
 */
class IngestApprovedVisualDesignRequest extends FormRequest
{
    /** CHỨC NĂNG: Luôn cho qua vì quyền đã được middleware của route kiểm tra. */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Trả bộ luật kiểm tra dữ liệu.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'media_asset_id'            => ['required', 'integer', 'exists:media_assets,id'],
            'order_id'                  => ['nullable', 'integer', 'min:1'],
            'title'                     => ['nullable', 'string', 'max:180'],
            'source_note'               => ['nullable', 'string', 'max:2000'],
            'tags'                      => ['nullable', 'array'],
            'tags.*'                    => ['string', 'max:60'],
            'design_type'               => ['nullable', 'string', 'in:' . implode(',', VisualDesignType::values())],
            'analyze_sync'              => ['nullable', 'boolean'],
            'auto_create_draft_style'   => ['nullable', 'boolean'],
            'auto_attach_matched_style' => ['nullable', 'boolean'],
            'draft_style_name'          => ['nullable', 'string', 'max:180'],
            'force'                     => ['nullable', 'boolean'],
        ];
    }
}
