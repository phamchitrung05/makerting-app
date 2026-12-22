<?php

namespace Modules\Order\Register;

use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Relations\Relation;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Registries\MediaSlotRegistry;
use Modules\Order\Models\Order;
use Modules\Order\Models\OrderItem;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký morph map và slot Media của module `Order`.
 * =====================================================================
 *
 * Khai báo slot `order.attachments` vào `MediaSlotRegistry` dùng chung
 * bảng `media_asset_usages` để lưu tệp đính kèm đơn hàng (ảnh mẫu, file in,
 * chứng từ, nén zip/rar).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): đăng ký morphMap `'order'` và slot `order.attachments`.
 * =====================================================================
 */
class RegisterMedia implements ModuleRegistrarContract
{
    /**
     * CHỨC NĂNG: Đăng ký morph map `order` và slot `order.attachments`.
     * INPUT: Container $app. OUTPUT: void.
     */
    public function register(Container $app): void
    {
        Relation::morphMap([
            'order'      => Order::class,
            'order_item' => OrderItem::class,
        ]);

        if (! class_exists(MediaSlotRegistry::class) || ! $app->bound(MediaSlotRegistry::class)) {
            return;
        }

        /** @var MediaSlotRegistry $mediaSlots */
        $mediaSlots = $app->make(MediaSlotRegistry::class);

        $mediaSlots->register('order.attachments', [
            'allowedKinds' => [
                MediaAsset::KIND_IMAGE,
                MediaAsset::KIND_DOCUMENT,
                MediaAsset::KIND_ARCHIVE,
                MediaAsset::KIND_VIDEO,
            ],
            'maxItems'   => 20,
            'visibility' => null,
            'sortable'   => true,
            'label'      => 'Tệp đính kèm đơn hàng',
        ]);

        $mediaSlots->register('order_item.attachments', [
            'allowedKinds' => [
                MediaAsset::KIND_IMAGE,
                MediaAsset::KIND_DOCUMENT,
                MediaAsset::KIND_ARCHIVE,
                MediaAsset::KIND_VIDEO,
            ],
            'maxItems'   => 20,
            'visibility' => null,
            'sortable'   => true,
            'label'      => 'Tệp đính kèm theo từng sản phẩm',
        ]);
    }
}
