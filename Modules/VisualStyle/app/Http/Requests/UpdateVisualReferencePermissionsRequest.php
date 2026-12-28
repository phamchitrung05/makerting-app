<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest validate cập nhật quyền sử dụng ảnh tham
 * chiếu (`PATCH /api/v1/admin/visual-style/visual-references/{reference}/permissions`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): trả `true` (quyền kiểm soát bởi middleware route).
 * - rules(): luật kiểm tra `usage_scope`, `allow_image_gen_ref`, `revoke`, `source_note`.
 * =====================================================================
 */
class UpdateVisualReferencePermissionsRequest extends FormRequest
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
     * CHỨC NĂNG: Trả luật validation cho thao tác đổi phạm vi quyền hoặc thu hồi ảnh tham chiếu.
     * INPUT : không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'usage_scope'         => ['sometimes', 'string', Rule::in(VisualReferenceUsageScope::values())],
            'allow_image_gen_ref' => ['sometimes', 'boolean'],
            'revoke'              => ['sometimes', 'boolean'],
            'source_note'         => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }
}
