<?php

namespace Modules\Customer\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Registries\MediaSlotRegistry;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký slot media của module Customer vào MediaSlotRegistry.
 * =====================================================================
 *
 * Khai báo slot `'customer.avatar'` (1 ảnh đại diện public) để kiểm soát
 * định dạng ảnh, số lượng tối đa và quyền truy cập khi gắn avatar khách hàng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): kiểm tra và đăng ký slot `'customer.avatar'`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Container $app.
 * - OUTPUT: void (ghi slot `'customer.avatar'` vào `MediaSlotRegistry`).
 * =====================================================================
 */
class RegisterMedia implements ModuleRegistrarContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký slot `'customer.avatar'` vào MediaSlotRegistry.
     * =====================================================================
     *
     * INPUT:
     * - $app: Container ứng dụng Laravel.
     *
     * OUTPUT:
     * - void.
     *
     * SIDE EFFECT:
     * - Cập nhật `MediaSlotRegistry` nếu module Media đang khả dụng.
     * =====================================================================
     */
    public function register(Container $app): void
    {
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
