<?php

namespace Modules\Inventory\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate request nhập kho / xuất kho / kiểm kê / cập nhật ngưỡng tồn kho.
 * =====================================================================
 */
class InventoryActionRequest extends FormRequest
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
        if ($this->routeIs('*.threshold')) {
            return [
                'low_stock_threshold' => ['required', 'integer', 'min:0', 'max:1000000'],
            ];
        }

        if ($this->routeIs('*.adjust')) {
            return [
                'on_hand_qty' => ['required', 'integer', 'min:0', 'max:100000000'],
                'note'        => ['required', 'string', 'max:500'],
            ];
        }

        return [
            'quantity' => ['required', 'integer', 'min:1', 'max:100000000'],
            'note'     => ['nullable', 'string', 'max:500'],
        ];
    }
}
