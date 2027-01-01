<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Http\Requests\Concerns\ValidatesVisualColorIntent;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest validate payload cho API `POST /styles/match`
 * (tìm kiếm & xếp hạng Top 3 Visual Style 3 kiểu cho Playground & Agent).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): cho phép (kiểm soát quyền Spatie qua middleware route).
 * - rules(): kiểm tra cả ý màu nhân viên xác nhận.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Dữ liệu API.
 * - OUTPUT: Quy tắc kiểm tra kiểu dữ liệu brief, ảnh tham khảo, design_type, overrides, print_profile.
 * =====================================================================
 */
class MatchVisualStyleRequest extends FormRequest
{
    use ValidatesVisualColorIntent;

    /** CHỨC NĂNG: Luôn cho qua vì quyền đã được middleware của route kiểm tra. INPUT: Không. OUTPUT: bool. */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Quy tắc kiểm tra dữ liệu đầu vào cho `POST /styles/match`.
     * INPUT : không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...$this->colorIntentRules(),
            'case_id'            => ['nullable', 'string', 'max:120'],
            'query_text'         => ['nullable', 'string', 'max:4000'],
            'brief_text'         => ['nullable', 'string', 'max:4000'],
            'query_reference_id' => ['nullable', 'integer', 'min:1'],
            'design_type'        => ['nullable', 'string', 'in:' . implode(',', VisualDesignType::values())],
            'print_profile'      => ['nullable', 'array'],
            'top_k'              => ['nullable', 'integer', 'min:1', 'max:3'],
            'persist'            => ['nullable', 'boolean'],
        ];
    }
}
