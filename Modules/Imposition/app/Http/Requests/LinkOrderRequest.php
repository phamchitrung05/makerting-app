<?php

namespace Modules\Imposition\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest validate payload gắn/gỡ liên kết đơn hàng
 * (`POST .../projects/{project}/link-order`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): trả `true` (RBAC kiểm soát ở tầng route).
 * - rules(): kiểm tra `order_id` (`nullable|integer|min:1`, giữ liên kết lỏng 1 chiều).
 * =====================================================================
 */
class LinkOrderRequest extends FormRequest
{
    /**
     * CHỨC NĂNG: Cho phép tiếp tục vì route đã có middleware kiểm tra quyền.
     * INPUT : không. OUTPUT: bool. SIDE EFFECT: không.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Kiểm tra `order_id` dạng số nguyên dương hoặc `null` (gỡ liên kết).
     * INPUT : không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'order_id' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
