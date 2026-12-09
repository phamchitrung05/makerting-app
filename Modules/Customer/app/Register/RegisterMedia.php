<?php

namespace Modules\Customer\Register;

use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Relations\Relation;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Customer\Models\Customer;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Registries\MediaSlotRegistry;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký slot media của module Customer vào MediaSlotRegistry.
 * =====================================================================
 *
 * Khai báo morph alias `'customer'` và slot `'customer.avatar'` (1 ảnh đại diện
 * public) để lưu ảnh đại diện khách hàng qua bảng đa hình `media_asset_usages`
 * mà không làm thay đổi schema 8 cột của bảng `customers`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): đăng ký morphMap và slot `'customer.avatar'`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Container $app.
 * - OUTPUT: void (cập nhật `Relation::morphMap` và `MediaSlotRegistry`).
 * =====================================================================
 */
class RegisterMedia implements ModuleRegistrarContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký morph alias `'customer'` và slot `'customer.avatar'`.
     * =====================================================================
     *
     * INPUT:
     * - $app: Container ứng dụng Laravel.
     *
     * OUTPUT:
     * - void.
     *
     * SIDE EFFECT:
     * - Ghi alias `'customer'` vào `Relation::morphMap` và đăng ký slot vào `MediaSlotRegistry`.
     * =====================================================================
     */
    public function register(Container $app): void
    {
        Relation::morphMap([
            'customer' => Customer::class,
        ]);

        if (! class_exists(MediaSlotRegistry::class) || ! $app->bound(MediaSlotRegistry::class)) {
            return;
        }

        /** @var MediaSlotRegistry $mediaSlots */
        $mediaSlots = $app->make(MediaSlotRegistry::class);
        $mediaSlots->register('customer.avatar', [
            'allowedKinds' => [MediaAsset::KIND_IMAGE],
            'maxItems'     => 1,
            'visibility'   => MediaAsset::VISIBILITY_PUBLIC,
            'label'        => 'Ảnh đại diện khách hàng',
        ]);
    }
}
