<?php

namespace Modules\Customer\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Customer\Models\Customer;
use Modules\Media\DTOs\MediaItemDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuyển đổi Model `Customer` thành JSON cho API Admin.
 * =====================================================================
 *
 * Trả về 8 trường của bảng `customers` (`id`, `name`, `phone`, `address`,
 * `note`, `is_active`, `last_order`, `created_at`) kèm ảnh đại diện đa hình
 * (`avatar_media_id`, `avatar_url`) từ slot `'customer.avatar'`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - toArray(Request $request): chuẩn hóa payload trả về frontend Vue.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Model `Customer` và HTTP `Request`.
 * - OUTPUT: Mảng dữ liệu JSON phục vụ CRUD Customer.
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
        $usage = $this->resource->relationLoaded('avatarUsage')
            ? $this->avatarUsage
            : $this->avatarUsage()->with('mediaAsset.media')->first();

        $avatarAsset = $usage?->mediaAsset;
        $avatarDto = $avatarAsset ? MediaItemDto::fromModel($avatarAsset) : null;

        $activeOrdersCount = isset($this->active_orders_count) ? (int) $this->active_orders_count : 0;
        $linkedChatsCount = isset($this->linked_chats_count) ? (int) $this->linked_chats_count : 0;
        $canDelete = $activeOrdersCount === 0 && $linkedChatsCount === 0;
        $deleteBlockedReason = match (true) {
            $activeOrdersCount > 0 => 'Khách hàng đang có đơn hàng hoạt động (chưa hủy hoặc chưa hoàn thành/đã giao).',
            $linkedChatsCount > 0  => 'Khách hàng đang liên kết với box chat.',
            default                => null,
        };

        return [
            'id'                    => (int) $this->id,
            'name'                  => $this->name,
            'brand_name'            => $this->brand_name,
            'phone'                 => (string) ($this->phone ?? ''),
            'address'               => $this->address,
            'note'                  => $this->note,
            'is_active'             => (bool) $this->is_active,
            'last_order'            => $this->last_order?->toIso8601String(),
            'created_at'            => $this->created_at?->toIso8601String(),
            'avatar_media_id'       => $avatarAsset ? (int) $avatarAsset->id : null,
            'avatar_url'            => $avatarDto ? ($avatarDto->conversions['thumb'] ?? $avatarDto->url) : null,
            'orders_count'          => isset($this->orders_count)
                ? (int) $this->orders_count
                : 0,
            'active_orders_count'   => $activeOrdersCount,
            'linked_chats_count'    => $linkedChatsCount,
            'can_delete'            => $canDelete,
            'delete_blocked_reason' => $deleteBlockedReason,
            'total_spent'           => isset($this->total_spent) ? round((float) $this->total_spent, 2) : 0.0,
            'orders'                => $this->when(
                array_key_exists('recent_orders_payload', $this->resource->getAttributes()),
                fn (): array => (array) $this->resource->getAttribute('recent_orders_payload'),
            ),
        ];
    }
}
