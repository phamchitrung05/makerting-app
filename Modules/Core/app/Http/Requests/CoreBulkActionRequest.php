<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate input cho API thực thi thao tác hàng loạt (Bulk Action).
 * =====================================================================
 *
 * Endpoint: POST /api/v1/admin/core/tables/{scope}/bulk
 * Body: { action, ids: [1, 2, ...], payload: { ... } }
 * =====================================================================
 */
class CoreBulkActionRequest extends FormRequest
{
    /**
     * CHỨC NĂNG: Cho phép request đi qua (phân quyền chi tiết được kiểm tra tại Controller theo `action`).
     * INPUT : không có. OUTPUT: true.
     * SIDE EFFECT: không có.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Quy tắc validate cho payload bulk action (tối đa 100 ID không trùng, nguyên dương).
     * INPUT : không có. OUTPUT: array rules Laravel.
     * SIDE EFFECT: không có; 422 ValidationException nếu vi phạm.
     */
    public function rules(): array
    {
        return [
            'action'  => ['required', 'string', 'max:64', 'regex:/^[a-z0-9_-]+$/'],
            'ids'     => ['required', 'array', 'min:1', 'max:100'],
            'ids.*'   => ['required', 'integer', 'min:1', 'distinct'],
            'payload' => ['nullable', 'array'],
        ];
    }

    /**
     * CHỨC NĂNG: Thông báo lỗi tiếng Việt dễ hiểu cho các ràng buộc phổ biến.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'action.required' => 'Vui lòng chọn thao tác hàng loạt cần thực hiện.',
            'action.regex'    => 'Mã thao tác hàng loạt không hợp lệ.',
            'ids.required'    => 'Vui lòng chọn ít nhất một bản ghi.',
            'ids.array'       => 'Danh sách ID bản ghi không hợp lệ.',
            'ids.min'         => 'Vui lòng chọn ít nhất một bản ghi.',
            'ids.max'         => 'Chỉ được xử lý tối đa 100 bản ghi mỗi lần.',
            'ids.*.integer'   => 'ID bản ghi phải là số nguyên dương.',
            'ids.*.min'       => 'ID bản ghi phải là số nguyên dương.',
            'ids.*.distinct'  => 'Danh sách ID bản ghi không được trùng lặp.',
            'payload.array'   => 'Dữ liệu bổ sung (payload) không hợp lệ.',
        ];
    }
}
