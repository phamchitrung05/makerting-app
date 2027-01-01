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
 * CHỨC NĂNG FILE: Dùng chung luật kiểm tra màu cho gợi ý, lưu và sửa bảng.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - colorRules(), colorMessages(): Khai báo luật và thông báo cho từng danh sách.
 * - checkDuplicates(): Kiểm tra mã và vai trò trùng trong cùng bảng.
 * - failedValidation(): Trả lỗi đầu tiên cùng các lỗi chi tiết.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Danh sách màu có vai trò và tỷ lệ tùy chọn.
 * - OUTPUT: Dữ liệu hợp lệ hoặc lỗi 422 bằng tiếng Việt.
 * =====================================================================
 */
abstract class ValidateVisualPaletteColorsRequest extends FormRequest
{
    protected const HEX = 'regex:/^#[0-9a-f]{6}$/iD';

    /** CHỨC NĂNG: Giới hạn màu. INPUT: Tên danh sách. OUTPUT: Luật theo danh mục bảng màu. */
    protected function colorRules(string $key): array
    {
        $fields = app(VisualIngredientDnaSchemaService::class)->fields('color_palette');

        return [
            $key => ['required', 'array', 'list', 'min:1', 'max:8'],
            "$key.*" => ['required', 'array:role,hex,ratio'],
            "$key.*.hex" => ['bail', 'required', 'string', self::HEX],
            "$key.*.role" => ['required', 'string', Rule::in($fields['color_roles']['roles'])],
            "$key.*.ratio" => ['nullable', 'numeric', 'between:0,1'],
        ];
    }

    /** CHỨC NĂNG: Kiểm tra từng bảng độc lập. INPUT: Bộ kiểm tra, tên bảng. OUTPUT: Lỗi ở dòng trùng. */
    protected function checkDuplicates(Validator $validator, string $key): void
    {
        $seen = $hexes = [];
        foreach ($this->input($key) as $index => $color) {
            $role = $color['role'];
            $hex = strtoupper($color['hex']);
            if (isset($hexes[$hex])) {
                $validator->errors()->add("$key.$index.hex", 'Mã màu bị trùng.');
            }
            $hexes[$hex] = true;
            if ($role !== 'accent' && isset($seen[$role])) {
                $validator->errors()->add("$key.$index.role", 'Chỉ vai trò màu nhấn được lặp lại.');
            }
            $seen[$role] = true;
        }
    }

    /** CHỨC NĂNG: Diễn giải lỗi. INPUT: Tên danh sách. OUTPUT: Thông báo theo trường. */
    protected function colorMessages(string $key): array
    {
        return [
            "$key.*.hex.*" => 'Mã màu phải có dạng #RRGGBB.',
            "$key.*.role.*" => 'Vai trò màu không hợp lệ.',
            "$key.*.ratio.*" => 'Tỷ lệ màu phải là số từ 0 đến 1.',
            "$key.*.array" => 'Mỗi màu chỉ gồm vai trò, mã màu và tỷ lệ tùy chọn.',
            "$key.*.required" => 'Hãy nhập màu.',
            "$key.*" => $key === 'source_colors' ? 'Hãy gửi từ 1 đến 8 màu gốc.' : 'Bảng màu phải gồm từ 1 đến 8 màu.',
        ];
    }

    /** CHỨC NĂNG: Dùng lỗi đầu làm thông báo. INPUT: Bộ kiểm tra. OUTPUT: Phản hồi 422 kèm mọi lỗi. */
    protected function failedValidation(Validator $validator): never
    {
        throw new HttpResponseException(BaseResponse::validation($validator->errors(), $validator->errors()->first()));
    }
}
