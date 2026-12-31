<?php

namespace Modules\Order\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate yêu cầu tra cứu danh sách hội thoại của khách (`GET customer-conversations`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): cho phép request đã qua middleware phân quyền `order.*`.
 * - rules(): kiểm tra `customer_id` và `conversation_id` là số nguyên dương tùy chọn.
 * =====================================================================
 */
class ListOrderCustomerConversationsRequest extends FormRequest
{
    /** CHỨC NĂNG: Cho phép đi tiếp sau khi qua middleware phân quyền route. */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Khai báo rule kiểm tra `customer_id` và `conversation_id`.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'customer_id'     => ['nullable', 'integer', 'min:1'],
            'conversation_id' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
