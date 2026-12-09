<?php

namespace Modules\Customer\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Customer\Enums\CustomerNoteType;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Serialize bản ghi nhật ký chăm sóc (`CustomerNote`) cho API/UI.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - toArray(Request $request): chuyển model `CustomerNote` thành mảng JSON chuẩn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `CustomerNote` (có thể eager load `user`) và `Request`.
 * - OUTPUT: mảng JSON hiển thị timeline chăm sóc khách hàng.
 * =====================================================================
 */
class CustomerNoteResource extends JsonResource
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Chuyển đổi `CustomerNote` thành mảng JSON chuẩn.
     * =====================================================================
     *
     * INPUT: Request $request.
     * OUTPUT: array<string, mixed>.
     * SIDE EFFECT: không ghi DB.
     * =====================================================================
     */
    public function toArray(Request $request): array
    {
        $typeEnum = CustomerNoteType::tryFrom((string) $this->type);

        return [
            'id'          => $this->id,
            'customer_id' => (int) $this->customer_id,
            'user_id'     => $this->user_id !== null ? (int) $this->user_id : null,
            'type'        => $this->type,
            'type_label'  => $typeEnum?->label() ?? $this->type,
            'content'     => $this->content,
            'is_pinned'   => (bool) $this->is_pinned,
            'user'        => $this->whenLoaded('user', fn () => $this->user === null ? null : [
                'id'    => $this->user->id,
                'name'  => $this->user->name,
                'email' => $this->user->email,
            ]),
            'created_at'  => $this->created_at?->toIso8601String(),
            'updated_at'  => $this->updated_at?->toIso8601String(),
        ];
    }
}
