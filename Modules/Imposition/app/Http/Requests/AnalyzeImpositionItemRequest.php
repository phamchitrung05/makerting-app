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
            'item_id'             => ['nullable', 'integer', 'min:1'],
            'image'               => ['required_without:item_id', 'nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:25600'],
            'mask_image'          => ['nullable', 'file', 'mimes:png', 'max:10240'],
            'label'               => ['nullable', 'string', 'max:120'],
            'quantity'            => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'bg_removal_mode'     => ['nullable', 'string', Rule::in(ImpositionBgMode::values())],
            'bg_tolerance'        => ['nullable', 'integer', 'min:0', 'max:80'],
            'bg_seed_color'       => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'bg_seed_point'       => ['nullable', 'array', 'size:2'],
            'bg_seed_point.*'     => ['numeric', 'min:0', 'max:1'],
            'remove_inner_holes'  => ['nullable', 'boolean'],
            'border_mm'           => ['nullable', 'numeric', 'min:0', 'max:10'],
            'border_color'        => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'border_size_mode'    => ['nullable', 'string', Rule::in(['keep_size', 'expand'])],
            'width_mm'            => ['nullable', 'numeric', 'min:5', 'max:1000'],
            'height_mm'           => ['nullable', 'numeric', 'min:5', 'max:1000'],
            'dimension_mode'      => ['nullable', 'string', Rule::in(['cut_size', 'artwork_size', 'fit_box'])],
            'cut_shape'           => ['nullable', 'string', Rule::in(['auto', 'circle', 'rectangle', 'ellipse', 'freeform'])],
            'cut_mode'            => ['nullable', 'string', Rule::in(['single_outer', 'split_objects'])],
            'offset_mm'           => ['nullable', 'numeric', 'min:-5', 'max:20'],
            'bleed_mm'            => ['nullable', 'numeric', 'min:0', 'max:10'],
            'close_gap_mm'        => ['nullable', 'numeric', 'min:0', 'max:10'],
            'bezier_error_mm'     => ['nullable', 'numeric', 'min:0.03', 'max:2'],
            'min_island_area_mm2' => ['nullable', 'numeric', 'min:0', 'max:25'],
            'min_neck_mm'         => ['nullable', 'numeric', 'min:0', 'max:10'],
            'auto_preview'        => ['nullable', 'boolean'],
            'material'            => ['nullable', 'string', 'max:32'],
        ];
    }
}
