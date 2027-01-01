<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Modules\Core\Http\Responses\BaseResponse;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra nguồn xem trước bảng màu.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - rules(), messages(): Kiểm tra nguồn và báo lỗi tiếng Việt.
 * - failedValidation(): Giữ câu báo tiếng Việt khi nhiều trường cùng lỗi.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Mã màu, liên kết Color Hunt, mã ảnh hoặc chất liệu.
 * - OUTPUT: Đúng một nguồn hoặc lỗi 422.
 * =====================================================================
 */
class PreviewVisualColorPaletteRequest extends FormRequest
{
    /** CHỨC NĂNG: Giới hạn nguồn. INPUT: Dữ liệu xem trước. OUTPUT: Luật kiểm tra. */
    public function rules(): array
    {
        return [
            'text' => ['required_without_all:media_asset_id,source_reference_id', 'nullable', 'string', 'max:1000', 'prohibits:media_asset_id,source_reference_id'],
            'media_asset_id' => ['nullable', 'integer', 'exists:media_assets,id', 'prohibits:source_reference_id'],
            'source_reference_id' => ['nullable', 'integer', 'exists:visual_references,id'],
        ];
    }

    /** CHỨC NĂNG: Báo lỗi nhập liệu. INPUT: Không có. OUTPUT: Câu báo theo luật. */
    public function messages(): array
    {
        return [
            'text.required_without_all' => 'Hãy chọn đúng một nguồn màu.',
            'text.string' => 'Hãy nhập mã màu hoặc liên kết Color Hunt.',
            'text.max' => 'Nội dung màu tối đa 1000 ký tự.',
            'prohibits' => 'Hãy chọn đúng một nguồn màu.',
            'integer' => 'Mã ảnh hoặc chất liệu phải là số nguyên.',
            'media_asset_id.exists' => 'Ảnh đã chọn không tồn tại.',
            'source_reference_id.exists' => 'Chất liệu nguồn không tồn tại.',
        ];
    }

    /** CHỨC NĂNG: Dùng lỗi đầu làm thông báo. INPUT: Bộ kiểm tra. OUTPUT: Phản hồi 422 kèm mọi lỗi. */
    protected function failedValidation(Validator $validator): never
    {
        throw new HttpResponseException(BaseResponse::validation($validator->errors(), $validator->errors()->first()));
    }
}
