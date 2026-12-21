<?php

namespace Modules\OmniInbox\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Customer\Contracts\CustomerOrderSummaryContract;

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
            'notes'                => $this->notes,
            'customer_id'          => $this->customer_id !== null ? (int) $this->customer_id : null,
            'customer_linked_at'   => $this->customer_linked_at?->toIso8601String(),
            'customer_link_source' => $this->customer_link_source,
            'customer'             => $this->whenLoaded('customer', function () {
                $customer = $this->customer;
                if ($customer === null) {
                    return null;
                }

                $metrics = $this->resource->getAttribute('customer_order_summary');
                if (! is_array($metrics) && (bool) $this->resource->getAttribute('include_customer_order_summary')) {
                    if (app()->bound(CustomerOrderSummaryContract::class)) {
                        $metrics = app(CustomerOrderSummaryContract::class)->summaryForCustomer((int) $customer->id);
                    }
                }

                return [
                    'id'           => (int) $customer->id,
                    'name'         => (string) $customer->name,
                    'brand_name'   => $customer->brand_name,
                    'phone'        => (string) ($customer->phone ?? ''),
                    'address'      => $customer->address,
                    'note'         => $customer->note,
                    'is_active'    => (bool) $customer->is_active,
                    'last_order'   => $customer->last_order?->toIso8601String(),
                    'orders_count' => is_array($metrics) ? (int) ($metrics['orders_count'] ?? 0) : null,
                    'total_spent'  => is_array($metrics) ? (float) ($metrics['total_spent'] ?? 0) : null,
                ];
            }),
            'last_seen_at'         => $this->last_seen_at?->toIso8601String(),
        ];
    }
}
