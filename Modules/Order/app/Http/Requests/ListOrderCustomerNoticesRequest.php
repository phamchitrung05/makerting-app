<?php

namespace Modules\Order\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate yêu cầu lấy danh sách tin thông báo đơn hàng (`GET customer-notices`).
 * =====================================================================
 *
 * Bắt buộc truyền đúng một trong hai tham số lọc: `order_id` (lấy mọi tin của đơn)
 * hoặc `conversation_id` (chỉ lấy các tin cần chú ý trong hội thoại).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): cho phép request đã qua middleware phân quyền `order.view`.
 * - rules(): ràng buộc đúng một trong hai `order_id` hoặc `conversation_id`.
 * - messages(): thông báo lỗi tiếng Việt.
 * =====================================================================
 */
class ListOrderCustomerNoticesRequest extends FormRequest
{
    /** CHỨC NĂNG: Cho phép đi tiếp sau khi qua middleware phân quyền route. */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Khai báo rule bắt buộc đúng một trong hai trường `order_id` hoặc `conversation_id`.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'order_id' => [
                'nullable',
                'integer',
                'min:1',
                'required_without:conversation_id',
                'prohibits:conversation_id',
            ],
            'conversation_id' => [
                'nullable',
                'integer',
                'min:1',
                'required_without:order_id',
                'prohibits:order_id',
            ],
        ];
    }

    /**
     * CHỨC NĂNG: Thông báo lỗi tiếng Việt khi thiếu hoặc truyền cả hai tham số lọc.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'order_id.required_without'        => 'Cần truyền order_id hoặc conversation_id để tra cứu tin thông báo.',
            'conversation_id.required_without' => 'Cần truyền order_id hoặc conversation_id để tra cứu tin thông báo.',
            'order_id.prohibits'               => 'Chỉ được lọc theo một trong hai: order_id hoặc conversation_id.',
            'conversation_id.prohibits'        => 'Chỉ được lọc theo một trong hai: order_id hoặc conversation_id.',
        ];
    }
}
