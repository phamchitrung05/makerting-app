<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;
use Modules\VisualStyle\Services\Dna\VisualIngredientDnaSchemaService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra màu đã chỉnh theo danh mục DNA bảng màu.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - rules(): Kiểm tra màu, kiểu phối, màu gốc, cảm xúc và tên.
 * - after(): Chặn trùng và kiểm tra vai trò khi chọn kiểu phối.
 * - messages(): Trả thông báo tiếng Việt.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Màu đã chọn, kiểu phối kèm màu gốc, tên và cảm xúc tùy chọn.
 * - OUTPUT: Dữ liệu hợp lệ hoặc lỗi 422 theo từng trường.
 * =====================================================================
 */
class UpdateVisualColorPaletteRequest extends ValidateVisualPaletteColorsRequest
{
    /** CHỨC NĂNG: Đọc danh mục màu. INPUT: Dữ liệu sửa. OUTPUT: Luật kiểm tra. */
    public function rules(): array
    {
        $fields = app(VisualIngredientDnaSchemaService::class)->fields('color_palette');

        $source = $this->input('harmony') !== null ? $this->colorRules('source_colors') : [];

        return $this->colorRules('colors') + $source + [
            'title' => ['nullable', 'string', 'max:180'],
            'mood_group' => ['nullable', 'string', Rule::in($fields['mood_group']['values'])],
            'harmony' => ['nullable', 'string', Rule::in($fields['harmony']['values'])],
        ];
    }

    /** CHỨC NĂNG: Kiểm tra vai trò và mã trùng. INPUT: Hai bảng đúng dạng. OUTPUT: Lỗi theo trường. */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $this->checkDuplicates($validator, 'colors');
            if ($this->input('harmony') !== null) {
                $this->checkDuplicates($validator, 'source_colors');
                if (array_diff(['primary', 'secondary'], array_column($this->input('colors'), 'role'))) {
                    $validator->errors()->add('colors', 'Bảng phối phải có màu chủ đạo và màu phụ.');
                }
            }
        }];
    }

    /** CHỨC NĂNG: Diễn giải lỗi. INPUT: Không có. OUTPUT: Thông báo theo trường. */
    public function messages(): array
    {
        return $this->colorMessages('colors') + $this->colorMessages('source_colors') + [
            'title.string' => 'Tên bảng màu phải là chuỗi ký tự.',
            'title.max' => 'Tên bảng màu tối đa 180 ký tự.',
            'mood_group.*' => 'Nhóm cảm xúc không có trong danh mục.',
            'harmony.*' => 'Kiểu phối màu không hợp lệ.',
        ];
    }
}
