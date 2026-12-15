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

        return [
            'id'              => (int) $this->id,
            'name'            => $this->name,
            'phone'           => (string) ($this->phone ?? ''),
            'address'         => $this->address,
            'note'            => $this->note,
            'is_active'       => (bool) $this->is_active,
            'last_order'      => $this->last_order?->toIso8601String(),
            'created_at'      => $this->created_at?->toIso8601String(),
            'avatar_media_id' => $avatarAsset ? (int) $avatarAsset->id : null,
            'avatar_url'      => $avatarDto ? ($avatarDto->conversions['thumb'] ?? $avatarDto->url) : null,
            'orders_count'    => isset($this->orders_count)
                ? (int) $this->orders_count
                : ($this->resource->relationLoaded('orders') ? $this->orders->count() : 0),
            'total_spent'     => isset($this->total_spent) ? round((float) $this->total_spent, 2) : 0.0,
            'orders'          => $this->whenLoaded('orders', fn (): array => $this->orders->map(static function ($order): array {
                $statusEnum = $order->statusEnum();
                $payEnum = $order->paymentStatusEnum();

                return [
                    'id'                   => (int) $order->id,
                    'order_code'           => $order->order_code,
                    'status'               => $statusEnum->value,
                    'status_label'         => $statusEnum->label(),
                    'status_color'         => $statusEnum->color(),
                    'payment_status'       => $payEnum->value,
                    'payment_status_label' => $payEnum->label(),
                    'payment_status_color' => $payEnum->color(),
                    'total_amount'         => (float) $order->total_amount,
                    'paid_amount'          => (float) $order->paid_amount,
                    'items_count'          => $order->relationLoaded('items')
                        ? $order->items->count()
                        : $order->items()->count(),
                    'created_at'           => $order->created_at?->toIso8601String(),
                ];
            })->values()->all()),
        ];
    }
}
