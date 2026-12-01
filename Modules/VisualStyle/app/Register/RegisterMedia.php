<?php

namespace Modules\VisualStyle\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Registries\MediaSlotRegistry;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký các slot Media của VisualStyle vào MediaSlotRegistry.
 * =====================================================================
 *
 * Khai báo slot `'visual_style.reference'` (1 ảnh tham chiếu public) để
 * kiểm soát loại tệp, số lượng và quyền hiển thị khi gắn ảnh mẫu DNA.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): kiểm tra an toàn và đăng ký slot media.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Container $app.
 * - OUTPUT: void (ghi slot 'visual_style.reference' vào MediaSlotRegistry).
 * =====================================================================
 */
class RegisterMedia implements ModuleRegistrarContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký slot 'visual_style.reference' vào MediaSlotRegistry.
     * =====================================================================
     * INPUT: Container $app. OUTPUT: void.
     * SIDE EFFECT: cập nhật MediaSlotRegistry nếu module Media đang bật.
     */
    public function register(Container $app): void
    {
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
