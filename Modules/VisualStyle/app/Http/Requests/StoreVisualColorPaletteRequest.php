<?php

namespace Modules\VisualStyle\Http\Requests;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra bảng màu mới cùng nguồn ảnh tùy chọn.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - rules(), messages(): Bổ sung kiểm tra nguồn vào luật sửa màu.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Màu đã chốt, tối đa một nguồn ảnh.
 * - OUTPUT: Dữ liệu tạo bảng hoặc lỗi 422.
 * =====================================================================
 */
class StoreVisualColorPaletteRequest extends UpdateVisualColorPaletteRequest
{
    /** CHỨC NĂNG: Kiểm tra nguồn ảnh. INPUT: Dữ liệu tạo bảng. OUTPUT: Luật kiểm tra. */
    public function rules(): array
    {
        return parent::rules() + [
            'media_asset_id' => ['nullable', 'integer', 'exists:media_assets,id', 'prohibits:source_reference_id'],
            'source_reference_id' => ['nullable', 'integer', 'exists:visual_references,id'],
            'text' => ['prohibited'],
        ];
    }

    /** CHỨC NĂNG: Báo lỗi chọn nguồn. INPUT: Không có. OUTPUT: Thông báo tiếng Việt. */
    public function messages(): array
    {
        return parent::messages() + [
            'integer' => 'Mã ảnh hoặc chất liệu phải là số nguyên.',
            'media_asset_id.exists' => 'Ảnh đã chọn không tồn tại.',
            'source_reference_id.exists' => 'Chất liệu nguồn không tồn tại.',
            'media_asset_id.prohibits' => 'Chỉ chọn một ảnh hoặc một chất liệu nguồn.',
            'text.prohibited' => 'Hãy gửi danh sách màu đã chọn để lưu bảng màu.',
        ];
    }
}
