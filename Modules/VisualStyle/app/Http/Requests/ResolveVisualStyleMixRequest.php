<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Http\Requests\Concerns\ValidatesVisualColorIntent;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest validate payload cho API
 * `POST /styles/mix/resolve` (phối trộn DNA 3 lớp & chốt phiên bản).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): cho phép (kiểm soát quyền Spatie qua middleware route).
 * - rules(): kiểm tra cả ý màu nhân viên xác nhận.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Dữ liệu API.
 * - OUTPUT: Quy tắc kiểm tra `case_id`, `style_id`, `dna_sources`, `overrides`, `print_profile`.
 * =====================================================================
 */
class ResolveVisualStyleMixRequest extends FormRequest
{
    use ValidatesVisualColorIntent;

    /** CHỨC NĂNG: Luôn cho qua vì quyền đã được middleware của route kiểm tra. INPUT: Không. OUTPUT: bool. */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Quy tắc kiểm tra dữ liệu đầu vào cho `POST /styles/mix/resolve`.
     * INPUT : không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...$this->colorIntentRules(),
            'case_id'       => ['required', 'string', 'max:120'],
            'style_id'      => ['nullable', 'integer', 'exists:visual_styles,id'],
            'style_version' => ['nullable', 'integer', 'min:1'],
            'design_type'   => ['nullable', 'string', 'in:' . implode(',', VisualDesignType::values())],
            'brief_text'    => ['nullable', 'string', 'max:4000'],
            'brief'         => ['nullable', 'array'],
            'dna_sources'   => ['nullable', 'array'],
            'print_profile' => ['nullable', 'array'],
            'lock_by_user'  => ['nullable', 'boolean'],
            'persist'       => ['nullable', 'boolean'],
        ];
    }
}
