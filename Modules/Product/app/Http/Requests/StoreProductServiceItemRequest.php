<?php

namespace Modules\Product\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate dữ liệu đầu vào khi tạo mới Dịch vụ sản phẩm.
 * =====================================================================
 */
class StoreProductServiceItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name'           => ['required', 'string', 'max:191'],
            'price'          => ['required', 'numeric', 'min:0'],
            'category_ids'   => ['required', 'array', 'min:1'],
            'category_ids.*' => [
                'integer',
                Rule::exists('categories', 'id')->where(static function ($q): void {
                    $q->where(static function ($sub): void {
                        $sub->where('scope', 'product')->orWhereNull('scope');
                    });
                }),
            ],
            'is_active'  => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required'          => 'Vui lòng nhập tên dịch vụ.',
            'price.required'         => 'Vui lòng nhập tiền dịch vụ.',
            'price.numeric'          => 'Tiền dịch vụ phải là số hợp lệ.',
            'price.min'              => 'Tiền dịch vụ không được âm.',
            'category_ids.required'  => 'Vui lòng chọn ít nhất 1 danh mục áp dụng.',
            'category_ids.min'       => 'Vui lòng chọn ít nhất 1 danh mục áp dụng.',
            'category_ids.*.exists'  => 'Danh mục áp dụng không hợp lệ hoặc không thuộc nhóm sản phẩm.',
        ];
    }
}
