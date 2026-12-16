<?php

namespace Modules\Shipping\Register;

use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Relations\Relation;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Registries\MediaSlotRegistry;
use Modules\Shipping\Models\Shipment;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký morph map và slot Media của module `Shipping`.
 * =====================================================================
 *
 * Khai báo morph `'shipment' => Shipment::class` và slot `shipping.proofs`
 * vào `MediaSlotRegistry` dùng chung bảng `media_asset_usages` để lưu ảnh
 * kiện hàng, tem vận đơn hoặc biên bản ký nhận của từng đợt giao.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): đăng ký morphMap `'shipment'` và slot `shipping.proofs`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Service Container `$app`.
 * - OUTPUT: MorphMap & MediaSlot sẵn sàng phục vụ `HasMediaSlots`.
 * =====================================================================
 */
class RegisterMedia implements ModuleRegistrarContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký morph map `shipment` và slot `shipping.proofs`.
     * =====================================================================
     *
     * INPUT: Container $app.
     * OUTPUT: void.
     * SIDE EFFECT: Ghi cấu hình slot vào `MediaSlotRegistry` và `Relation::morphMap`.
     * =====================================================================
     */
    public function register(Container $app): void
    {
        Relation::morphMap([
            'shipment' => Shipment::class,
        ]);

        if (! class_exists(MediaSlotRegistry::class) || ! $app->bound(MediaSlotRegistry::class)) {
            return;
        }

        /** @var MediaSlotRegistry $mediaSlots */
        $mediaSlots = $app->make(MediaSlotRegistry::class);

        $mediaSlots->register('shipping.proofs', [
            'allowedKinds' => [
                MediaAsset::KIND_IMAGE,
                MediaAsset::KIND_DOCUMENT,
            ],
            'maxItems'   => 10,
            'visibility' => null,
            'sortable'   => true,
            'label'      => 'Ảnh kiện hàng & biên bản ký nhận',
        ]);
    }
}
