<?php

namespace Modules\VisualStyle\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Media\Contracts\VisualReferenceImageResolverContract;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Registries\MediaSlotRegistry;
use Modules\VisualStyle\Services\Imaging\VisualReferenceGenerationResolver;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký tích hợp của VisualStyle (Tầng 2) vào Media (Tầng 1):
 * - Gắn `VisualReferenceGenerationResolver` cho `VisualReferenceImageResolverContract`
 *   để `media.generate_image` nạp đa ảnh cắt `crop_rect` kèm vai trò đúng chiều kiến trúc.
 * - Khai báo slot `'visual_style.reference'` vào `MediaSlotRegistry`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): đăng ký resolver ảnh tham chiếu và slot media.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Container $app.
 * - OUTPUT: void (đăng ký contract resolver và slot 'visual_style.reference').
 * =====================================================================
 */
class RegisterMedia implements ModuleRegistrarContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký `VisualReferenceImageResolverContract` và slot
     *            `'visual_style.reference'` vào module Media.
     * =====================================================================
     * INPUT: Container $app. OUTPUT: void.
     * SIDE EFFECT: đăng ký singleton resolver và cập nhật MediaSlotRegistry nếu Media đang bật.
     */
    public function register(Container $app): void
    {
        if (interface_exists(VisualReferenceImageResolverContract::class)) {
            $app->singleton(VisualReferenceImageResolverContract::class, VisualReferenceGenerationResolver::class);
        }

        if (! class_exists(MediaSlotRegistry::class) || ! $app->bound(MediaSlotRegistry::class)) {
            return;
        }

        /** @var MediaSlotRegistry $mediaSlots */
        $mediaSlots = $app->make(MediaSlotRegistry::class);
        $mediaSlots->register('visual_style.reference', [
            'allowedKinds' => [MediaAsset::KIND_IMAGE],
            'maxItems' => 1,
            'visibility' => MediaAsset::VISIBILITY_PUBLIC,
            'label' => 'Ảnh tham chiếu DNA',
        ]);
    }
}
