<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest kiểm tra payload cho API chốt phương án
 * (`POST /explorations/{pack}/select`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): cho phép (phân quyền Spatie xử lý ở middleware route).
 * - rules(): kiểm tra `variant_id`, `feedback` và `hybrid_sections`.
 * =====================================================================
 */
class SelectVisualExplorationVariantRequest extends FormRequest
{
    /**
     * CHỨC NĂNG: Cho phép request đi qua FormRequest (quyền kiểm tra tại middleware).
     * INPUT : không. OUTPUT: bool. SIDE EFFECT: không.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Quy tắc kiểm tra dữ liệu đầu vào khi chốt phương án (kèm ghép nhóm DNA).
     * INPUT : không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'variant_id'        => ['required', 'integer'],
            'feedback'          => ['nullable', 'string', 'max:2000'],
            'hybrid_sections'   => ['nullable', 'array', 'max:8'],
            'hybrid_sections.*' => ['required', 'string', 'max:4'],
        ];
    }
}
