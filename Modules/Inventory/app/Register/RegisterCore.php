<?php

namespace Modules\Inventory\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\TableSchemaRegistryContract;
use Modules\Identity\Registries\PermissionRegistry;
use Modules\Inventory\Tables\InventoryTableSchemaProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký quyền `inventory.*` vào `PermissionRegistry`.
 * =====================================================================
 */
class RegisterCore implements ModuleRegistrarContract
{
    public function register(Container $app): void
    {
        if (class_exists(PermissionRegistry::class) && $app->bound(PermissionRegistry::class)) {
            $app->make(PermissionRegistry::class)->registerModule('inventory', [
                'label'       => 'Tồn kho xưởng (Inventory)',
                'permissions' => [
                    'inventory.view'   => 'Xem danh sách tồn kho, giữ chỗ đơn hàng và sổ cái biến động',
                    'inventory.manage' => 'Nhập kho, xuất nội bộ, kiểm kê điều chỉnh và đặt ngưỡng cảnh báo',
                ],
            ]);
        }

        if ($app->bound(TableSchemaRegistryContract::class)) {
            $app->make(TableSchemaRegistryContract::class)->register(new InventoryTableSchemaProvider());
        }
    }
}
