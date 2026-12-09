<?php

namespace Modules\Customer\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Customer\Models\Customer;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuyển đổi Model `Customer` thành JSON cho API Admin.
 * =====================================================================
 *
 * Trả về chính xác 8 trường của bảng `customers`: `id`, `name`, `phone`,
 * `address`, `note`, `is_active`, `last_order`, `created_at`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - toArray(Request $request): chuẩn hóa payload trả về frontend Vue.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Model `Customer` và HTTP `Request`.
 * - OUTPUT: Mảng dữ liệu JSON gồm 8 cột chuẩn hóa.
 * =====================================================================
 *
 * @mixin Customer
 */
class CustomerResource extends JsonResource
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Định dạng payload JSON cho một bản ghi `Customer`.
     * =====================================================================
     *
     * INPUT: Request $request.
     * OUTPUT: array<string, mixed>.
     * SIDE EFFECT: không.
     * =====================================================================
     */
    public function toArray(Request $request): array
    {
        return [
            'id'         => (int) $this->id,
            'name'       => $this->name,
            'phone'      => (string) ($this->phone ?? ''),
            'address'    => $this->address,
            'note'       => $this->note,
            'is_active'  => (bool) $this->is_active,
            'last_order' => $this->last_order?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
