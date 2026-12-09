<?php

namespace Modules\Customer\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Customer\Enums\CustomerSource;
use Modules\Customer\Enums\CustomerStatus;
use Modules\Customer\Enums\CustomerType;
use Modules\Media\DTOs\MediaItemDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Serialize hồ sơ khách hàng (`Customer`) kèm quan hệ cho API/UI.
 * =====================================================================
 *
 * Xuất đầy đủ thông tin CRM, nhãn enum tiếng Việt, ảnh đại diện `avatar_media`
 * (qua `MediaItemDto`), nhân viên phụ trách, nhóm kênh, danh mục/thẻ và số lượng
 * nhật ký chăm sóc khi được eager load.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - toArray(Request $request): serialize model `Customer` và các quan hệ đã nạp.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `Customer` và `Request`.
 * - OUTPUT: array chuẩn phục vụ `BaseResponse`.
 * =====================================================================
 */
class CustomerResource extends JsonResource
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Serialize hồ sơ khách hàng và các quan hệ đã eager load.
     * =====================================================================
     *
     * INPUT: Request $request.
     * OUTPUT: array<string, mixed>.
     * SIDE EFFECT: chỉ đọc thuộc tính/quan hệ đã nạp; không ghi DB.
     * =====================================================================
     */
    public function toArray(Request $request): array
    {
        $typeEnum = CustomerType::tryFrom((string) $this->customer_type);
        $statusEnum = CustomerStatus::tryFrom((string) $this->status);
        $sourceEnum = CustomerSource::tryFrom((string) $this->source);

        return [
            'id'                   => $this->id,
            'code'                 => $this->code,
            'customer_type'        => $this->customer_type,
            'customer_type_label'  => $typeEnum?->label() ?? $this->customer_type,
            'name'                 => $this->name,
            'company_name'         => $this->company_name,
            'tax_code'             => $this->tax_code,
            'phone'                => $this->phone,
            'email'                => $this->email,
            'address'              => $this->address,
            'city'                 => $this->city,
            'source'               => $this->source,
            'source_label'         => $sourceEnum?->label() ?? $this->source,
            'status'               => $this->status,
            'status_label'         => $statusEnum?->label() ?? $this->status,
            'status_color'         => $statusEnum?->color() ?? 'secondary',
            'gender'               => $this->gender,
            'birthday'             => $this->birthday?->format('Y-m-d'),
            'assigned_user_id'     => $this->assigned_user_id,
            'assigned_user'        => $this->whenLoaded('assignedUser', fn () => $this->assignedUser === null ? null : [
                'id'    => $this->assignedUser->id,
                'name'  => $this->assignedUser->name,
                'email' => $this->assignedUser->email,
            ]),
            'channel_group_id'     => $this->channel_group_id,
            'channel_group'        => $this->whenLoaded('channelGroup', fn () => $this->channelGroup === null ? null : [
                'id'    => $this->channelGroup->id,
                'name'  => $this->channelGroup->name,
                'code'  => $this->channelGroup->code,
                'color' => $this->channelGroup->color,
            ]),
            'avatar_media_id'      => $this->avatar_media_id,
            'avatar_media'         => $this->whenLoaded('avatarMedia', function () {
                if ($this->avatarMedia === null) {
                    return null;
                }

                $dto = MediaItemDto::fromModel($this->avatarMedia);

                return [
                    'id'          => $dto->id,
                    'kind'        => $dto->kind,
                    'visibility'  => $dto->visibility,
                    'title'       => $dto->title,
                    'alt_text'    => $dto->altText,
                    'url'         => $dto->url,
                    'thumb_url'   => $dto->conversions['thumb'] ?? $dto->url,
                    'conversions' => $dto->conversions,
                ];
            }),
            'notes'                => $this->notes,
            'metadata_json'        => $this->metadata_json,
            'last_contacted_at'    => $this->last_contacted_at?->toIso8601String(),
            'categories'           => $this->whenLoaded('categories', fn () => $this->categories->map(static fn ($c) => [
                'id'   => $c->id,
                'name' => $c->name,
                'slug' => $c->slug,
            ])->values()),
            'tags'                 => $this->whenLoaded('tags', fn () => $this->tags->map(static fn ($t) => [
                'id'   => $t->id,
                'name' => $t->name,
                'slug' => $t->slug,
            ])->values()),
            'customer_notes'       => $this->whenLoaded(
                'customerNotes',
                fn () => CustomerNoteResource::collection($this->customerNotes)->resolve($request),
            ),
            'customer_notes_count' => $this->whenCounted('customerNotes'),
            'created_by'           => $this->created_by,
            'updated_by'           => $this->updated_by,
            'created_at'           => $this->created_at?->toIso8601String(),
            'updated_at'           => $this->updated_at?->toIso8601String(),
            'deleted_at'           => $this->deleted_at?->toIso8601String(),
        ];
    }
}
