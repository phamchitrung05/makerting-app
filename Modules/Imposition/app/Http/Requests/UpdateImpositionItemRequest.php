<?php

namespace Modules\Imposition\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest validate dữ liệu cập nhật nhanh thông tin
 * mẫu tem (`PUT/PATCH .../projects/{project}/items/{item}`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): trả `true` (đã có middleware quyền `imposition.create`).
 * - rules(): kiểm tra `label`, `quantity`, `sort_order`.
 * =====================================================================
 */
class UpdateImpositionItemRequest extends FormRequest
{
    /**
     * CHỨC NĂNG: Cho phép tiếp tục vì route đã áp dụng middleware RBAC.
     * INPUT : không. OUTPUT: bool. SIDE EFFECT: không.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Trả tập luật kiểm tra khi đổi nhãn, số lượng hoặc thứ tự mẫu tem.
     * INPUT : không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'label'        => ['sometimes', 'string', 'max:120'],
            'quantity'     => ['sometimes', 'integer', 'min:1', 'max:1000000'],
            'sort_order'   => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'auto_preview' => ['sometimes', 'boolean'],
            'material'     => ['sometimes', 'nullable', 'string', 'max:32'],
        ];
    }
}
