<?php

namespace Modules\Shipping\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\TableSchemaRegistryContract;
use Modules\Identity\Registries\PermissionRegistry;
use Modules\Shipping\Tables\ShippingTableSchemaProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký quyền `shipping.*` cho module Shipping vào Identity.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): đăng ký 4 quyền `shipping.view`, `shipping.create`,
 *   `shipping.update`, `shipping.manage`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Service Container `$app`.
 * - OUTPUT: Đưa nhóm quyền `shipping` vào `PermissionRegistry`.
 * =====================================================================
 */
class RegisterCore implements ModuleRegistrarContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký nhóm quyền quản trị Vận chuyển & Xuất kho vào `PermissionRegistry`.
     * =====================================================================
     *
     * INPUT: Container $app.
     * OUTPUT: void.
     * SIDE EFFECT: Ghi danh sách quyền vào `PermissionRegistry` trong container.
     * =====================================================================
     */
    public function register(Container $app): void
    {
        if (class_exists(PermissionRegistry::class) && $app->bound(PermissionRegistry::class)) {
            $app->make(PermissionRegistry::class)->registerModule('shipping', [
                'label'       => 'Vận chuyển & Xuất kho (Shipping)',
                'permissions' => [
                    'shipping.view'   => 'Xem danh sách, chi tiết và lịch sử các đợt giao hàng',
                    'shipping.create' => 'Tạo mới phiếu xuất kho ký gửi hoặc giao đơn hàng',
                    'shipping.update' => 'Cập nhật thông tin giao hàng, cước phí và chuyển trạng thái vận chuyển',
                    'shipping.manage' => 'Xóa phiếu giao hàng và xử lý hoàn nhập kho ký gửi',
                ],
            ]);
        }

        if ($app->bound(TableSchemaRegistryContract::class)) {
            $app->make(TableSchemaRegistryContract::class)->register(new ShippingTableSchemaProvider());
        }
    }
}
