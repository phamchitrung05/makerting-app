<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest kiểm tra payload cho API tạo ảnh bộ phương
 * án (`POST /explorations/{pack}/generate`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): cho phép (phân quyền Spatie xử lý ở middleware route).
 * - rules(): kiểm tra danh sách `variant_ids` tùy chọn (1..7 ID không trùng).
 * =====================================================================
 */
class GenerateVisualExplorationRequest extends FormRequest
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
     * CHỨC NĂNG: Quy tắc kiểm tra dữ liệu đầu vào khi yêu cầu tạo ảnh bộ phương án.
     * INPUT : không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'variant_ids'   => ['nullable', 'array', 'min:1', 'max:7'],
            'variant_ids.*' => ['integer', 'distinct'],
        ];
    }
}
