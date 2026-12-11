<?php

namespace Modules\Product\Register;

use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Relations\Relation;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Registries\MediaSlotRegistry;
use Modules\Product\Models\Product;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký slot media của module Product vào MediaSlotRegistry.
 * =====================================================================
 *
 * Khai báo morph alias `'product'` và 2 slot media công khai:
 * - `'product.thumbnail'`: ảnh đại diện chính của sản phẩm (tối đa 1 ảnh).
 * - `'product.gallery'`  : bộ sưu tập ảnh/video trưng bày (tối đa 12 item).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): đăng ký `Relation::morphMap` và slots vào `MediaSlotRegistry`.
 * =====================================================================
 */
class RegisterMedia implements ModuleRegistrarContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký morph alias `'product'` và 2 slot media trưng bày sản phẩm.
     * =====================================================================
     * INPUT: Container $app.
     * OUTPUT: void.
     * SIDE EFFECT: cập nhật `Relation::morphMap` và `MediaSlotRegistry`.
     * =====================================================================
     */
    public function register(Container $app): void
    {
        Relation::morphMap([
            'product' => Product::class,
        ]);

        if (! class_exists(MediaSlotRegistry::class) || ! $app->bound(MediaSlotRegistry::class)) {
            return;
        }

        /** @var MediaSlotRegistry $mediaSlots */
        $mediaSlots = $app->make(MediaSlotRegistry::class);

        $mediaSlots->register('product.thumbnail', [
            'allowedKinds' => [MediaAsset::KIND_IMAGE],
            'maxItems'     => 1,
            'visibility'   => MediaAsset::VISIBILITY_PUBLIC,
            'label'        => 'Ảnh đại diện sản phẩm',
        ]);

        $mediaSlots->register('product.gallery', [
            'allowedKinds' => [MediaAsset::KIND_IMAGE, MediaAsset::KIND_VIDEO],
            'maxItems'     => 12,
            'visibility'   => MediaAsset::VISIBILITY_PUBLIC,
            'sortable'     => true,
            'label'        => 'Thư viện ảnh sản phẩm',
        ]);
    }
}
