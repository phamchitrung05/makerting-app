<?php

namespace Modules\Payment\Register;

use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Relations\Relation;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Registries\MediaSlotRegistry;
use Modules\Payment\Models\Payment;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký morph map và slot Media của module `Payment`.
 * =====================================================================
 *
 * Khai báo morph `'payment' => Payment::class` và slot `payment.receipts`
 * vào `MediaSlotRegistry` dùng chung bảng `media_asset_usages` để lưu ảnh
 * bill chuyển khoản, phiếu thu hoặc chứng từ hoàn tiền.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): đăng ký morphMap `'payment'` và slot `payment.receipts`.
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
     * CHỨC NĂNG: Đăng ký morph map `payment` và slot `payment.receipts`.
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
            'payment' => Payment::class,
        ]);

        if (! class_exists(MediaSlotRegistry::class) || ! $app->bound(MediaSlotRegistry::class)) {
            return;
        }

        /** @var MediaSlotRegistry $mediaSlots */
        $mediaSlots = $app->make(MediaSlotRegistry::class);

        $mediaSlots->register('payment.receipts', [
            'allowedKinds' => [
                MediaAsset::KIND_IMAGE,
                MediaAsset::KIND_DOCUMENT,
            ],
            'maxItems'   => 10,
            'visibility' => null,
            'sortable'   => true,
            'label'      => 'Ảnh bill chuyển khoản & chứng từ thanh toán',
        ]);
    }
}
