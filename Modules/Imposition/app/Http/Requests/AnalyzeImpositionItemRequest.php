<?php

namespace Modules\Imposition\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Imposition\Enums\ImpositionBgMode;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest validate payload upload & phân tích mẫu tem
 * (`POST /api/v1/admin/imposition/projects/{project}/items/analyze`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): trả `true` (đã có middleware quyền `imposition.create`).
 * - rules(): luật kiểm tra tệp ảnh (`png/jpg/jpeg/webp <= 25MB`), `item_id`
 *   (khi phân tích lại), thông số tách nền Flood-Fill và kích thước cắt bế.
 * =====================================================================
 */
class AnalyzeImpositionItemRequest extends FormRequest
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
     * CHỨC NĂNG: Trả quy tắc kiểm tra ảnh upload hoặc tham số re-analyze mẫu tem.
     * INPUT : không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'item_id'            => ['nullable', 'integer', 'min:1'],
            'image'              => ['required_without:item_id', 'nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:25600'],
            'label'              => ['nullable', 'string', 'max:120'],
            'quantity'           => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'bg_removal_mode'    => ['nullable', 'string', Rule::in(ImpositionBgMode::values())],
            'bg_tolerance'       => ['nullable', 'integer', 'min:0', 'max:80'],
            'remove_inner_holes' => ['nullable', 'boolean'],
            'width_mm'           => ['nullable', 'numeric', 'min:5', 'max:1000'],
            'height_mm'          => ['nullable', 'numeric', 'min:5', 'max:1000'],
            'dimension_mode'     => ['nullable', 'string', Rule::in(['cut_size', 'artwork_size'])],
            'offset_mm'          => ['nullable', 'numeric', 'min:-5', 'max:15'],
            'bleed_mm'           => ['nullable', 'numeric', 'min:0', 'max:10'],
        ];
    }
}
