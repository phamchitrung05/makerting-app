<?php

namespace Modules\Inventory\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate request nhập kho hàng loạt nhiều SKU trong 1 lần.
 * =====================================================================
 */
class BulkImportInventoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'items'                     => ['required', 'array', 'min:1', 'max:100'],
            'items.*.inventory_item_id' => ['required', 'integer', 'distinct', 'exists:inventory_items,id'],
            'items.*.quantity'          => ['required', 'integer', 'min:1', 'max:100000000'],
            'note'                      => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'items.required'                     => 'Vui lòng chọn ít nhất 1 SKU để nhập kho.',
            'items.min'                          => 'Vui lòng chọn ít nhất 1 SKU để nhập kho.',
            'items.max'                          => 'Mỗi đợt nhập kho hàng loạt tối đa 100 SKU.',
            'items.*.inventory_item_id.required' => 'Thiếu thông tin SKU cần nhập kho.',
            'items.*.inventory_item_id.distinct' => 'Không được chọn trùng SKU trong cùng đợt nhập kho.',
            'items.*.inventory_item_id.exists'   => 'Một hoặc nhiều SKU không tồn tại trong hệ thống tồn kho.',
            'items.*.quantity.required'          => 'Vui lòng nhập số lượng nhập kho cho từng SKU.',
            'items.*.quantity.integer'           => 'Số lượng nhập kho phải là số nguyên.',
            'items.*.quantity.min'               => 'Số lượng nhập kho phải lớn hơn 0.',
            'items.*.quantity.max'               => 'Số lượng nhập kho vượt quá giới hạn cho phép.',
            'note.max'                           => 'Ghi chú tối đa 500 ký tự.',
        ];
    }
}
