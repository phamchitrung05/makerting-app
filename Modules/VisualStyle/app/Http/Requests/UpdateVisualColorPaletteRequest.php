<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\VisualStyle\Services\Dna\VisualIngredientDnaSchemaService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra màu đã chỉnh theo danh mục DNA bảng màu.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - rules(): Giới hạn mã, tỷ lệ, cảm xúc và tên.
 * - after(): Chỉ cho phép lặp vai trò nhấn.
 * - messages(): Trả thông báo tiếng Việt.
 * - failedValidation(): Giữ câu báo tiếng Việt khi nhiều trường cùng lỗi.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Danh sách màu đã chọn, tên và cảm xúc tùy chọn.
 * - OUTPUT: Dữ liệu hợp lệ hoặc lỗi 422 theo từng trường.
 * =====================================================================
 */
class UpdateVisualColorPaletteRequest extends FormRequest
{
    /** CHỨC NĂNG: Đọc danh mục màu. INPUT: Dữ liệu sửa. OUTPUT: Luật kiểm tra. */
    public function rules(): array
    {
        $fields = app(VisualIngredientDnaSchemaService::class)->fields('color_palette');

        return [
            'title' => ['nullable', 'string', 'max:180'],
            'mood_group' => ['nullable', 'string', Rule::in($fields['mood_group']['values'])],
            'colors' => ['required', 'array', 'list', 'min:1', 'max:8'],
            'colors.*' => ['required', 'array:role,hex,ratio'],
            'colors.*.hex' => ['bail', 'required', 'string', 'regex:/^#[0-9a-f]{6}$/iD'],
            'colors.*.role' => ['required', 'string', Rule::in($fields['color_roles']['roles'])],
            'colors.*.ratio' => ['nullable', 'numeric', 'between:0,1'],
        ];
    }

    /** CHỨC NĂNG: Kiểm tra trùng mã và vai trò. INPUT: Màu hợp lệ. OUTPUT: Lỗi tại dòng trùng. */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $seen = $hexes = [];
            foreach ($this->input('colors') as $index => $color) {
                $role = $color['role'];
                $hex = strtoupper($color['hex']);
                if (isset($hexes[$hex])) {
                    $validator->errors()->add("colors.$index.hex", 'Mã màu bị trùng.');
                }
                $hexes[$hex] = true;
                if ($role !== 'accent' && isset($seen[$role])) {
                    $validator->errors()->add("colors.$index.role", 'Chỉ vai trò màu nhấn được lặp lại.');
                }
                $seen[$role] = true;
            }
        }];
    }

    /** CHỨC NĂNG: Diễn giải lỗi. INPUT: Không có. OUTPUT: Thông báo theo trường. */
    public function messages(): array
    {
        return [
            'title.string' => 'Tên bảng màu phải là chuỗi ký tự.',
            'title.max' => 'Tên bảng màu tối đa 180 ký tự.',
            'mood_group.*' => 'Nhóm cảm xúc không có trong danh mục.',
            'colors.*.hex.*' => 'Mã màu phải có dạng #RRGGBB.',
            'colors.*.role.*' => 'Vai trò màu không hợp lệ.',
            'colors.*.ratio.*' => 'Tỷ lệ màu phải là số từ 0 đến 1.',
            'colors.*.array' => 'Mỗi màu chỉ gồm vai trò, mã màu và tỷ lệ tùy chọn.',
            'colors.*.required' => 'Hãy nhập màu.',
            'colors.*' => 'Bảng màu phải gồm từ 1 đến 8 màu.',
        ];
    }

    /** CHỨC NĂNG: Dùng lỗi đầu làm thông báo. INPUT: Bộ kiểm tra. OUTPUT: Phản hồi 422 kèm mọi lỗi. */
    protected function failedValidation(Validator $validator): never
    {
        throw new HttpResponseException(BaseResponse::validation($validator->errors(), $validator->errors()->first()));
    }
}
