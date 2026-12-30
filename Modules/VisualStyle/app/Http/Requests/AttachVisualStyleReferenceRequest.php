<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\VisualStyle\Enums\VisualReferenceRole;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra dữ liệu đầu vào khi gắn ảnh tham chiếu vào Style.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE: authorize(), rules().
 * =====================================================================
 */
class AttachVisualStyleReferenceRequest extends FormRequest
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
            'visual_reference_id' => ['required', 'integer', 'exists:visual_references,id'],
            'role'                => ['nullable', 'string', 'in:' . implode(',', VisualReferenceRole::values())],
            'allowed_traits'      => ['nullable', 'array'],
            'allowed_traits.*'    => ['string'],
            'is_negative_example' => ['nullable', 'boolean'],
            'review_state'        => ['nullable', 'string', 'in:pending,approved,rejected'],
            'sort_order'          => ['nullable', 'integer', 'min:0'],
            'note'                => ['nullable', 'string', 'max:1000'],
        ];
    }
}
