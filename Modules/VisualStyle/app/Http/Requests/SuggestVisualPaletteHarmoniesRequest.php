<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Contracts\Validation\Validator;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra bảng màu và hai màu chính trước khi gợi ý kiểu phối.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - rules(), messages(): Kiểm tra số lượng, định dạng và báo lỗi tiếng Việt.
 * - after(): Chặn trùng màu trong từng danh sách.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Bảng gốc và cặp màu chính tùy chọn, có thể nằm ngoài bảng.
 * - OUTPUT: Dữ liệu gợi ý hoặc lỗi 422.
 * =====================================================================
 */
final class SuggestVisualPaletteHarmoniesRequest extends ValidateVisualPaletteColorsRequest
{
    /** CHỨC NĂNG: Giới hạn cặp chính. INPUT: Dữ liệu gợi ý. OUTPUT: Luật cho hai danh sách. */
    public function rules(): array
    {
        return $this->colorRules('colors') + [
            'mains' => ['sometimes', 'required', 'array', 'list', 'size:2'],
            'mains.*' => ['bail', 'required', 'string', self::HEX],
        ];
    }

    /** CHỨC NĂNG: So mã không phân biệt hoa thường. INPUT: Dữ liệu đúng dạng. OUTPUT: Lỗi trùng nếu có. */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $this->checkDuplicates($validator, 'colors');
            $mains = $this->input('mains');
            if ($mains !== null && strcasecmp($mains[0], $mains[1]) === 0) {
                $validator->errors()->add('mains', 'Hai màu chính phải khác nhau.');
            }
        }];
    }

    /** CHỨC NĂNG: Diễn giải lỗi. INPUT: Không có. OUTPUT: Câu báo tiếng Việt. */
    public function messages(): array
    {
        return $this->colorMessages('colors') + [
            'mains.*.*' => 'Mã màu chính phải có dạng #RRGGBB.',
            'mains.*' => 'Hãy chọn đúng hai màu chính.',
        ];
    }
}
