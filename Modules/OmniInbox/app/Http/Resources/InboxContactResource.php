<?php

namespace Modules\OmniInbox\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: API Resource tuần tự hóa thông tin liên hệ khách hàng (`InboxContact`).
 * =====================================================================
 *
 * Dùng nhúng trong `InboxConversationResource` để hiển thị hồ sơ CRM khách hàng
 * (tên, avatar, SĐT, email, địa chỉ, ghi chú) ở cột phải Live Chat.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - toArray(Request $request): xuất mảng trường thông tin CRM của khách hàng.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Model `InboxContact` và `Request`.
 * - OUTPUT: array<string, mixed> thông tin liên hệ khách hàng.
 * =====================================================================
 */
class InboxContactResource extends JsonResource
{
    /**
     * CHỨC NĂNG: Chuyển đổi `InboxContact` thành mảng dữ liệu trả về JSON API.
     * INPUT: Request $request. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'                => $this->id,
            'inbox_channel_id'  => $this->inbox_channel_id,
            'platform'          => $this->platform,
            'external_user_id'  => $this->external_user_id,
            'display_name'      => $this->display_name,
            'avatar_url'        => $this->avatar_url,
            'phone'             => $this->phone,
            'phone_normalized'  => $this->phone_normalized,
            'email'             => $this->email,
            'address'           => $this->address,
            'notes'             => $this->notes,
            'last_seen_at'      => $this->last_seen_at?->toIso8601String(),
        ];
    }
}
