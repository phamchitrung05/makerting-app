<?php

namespace Modules\CustomerStock\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\TableSchemaRegistryContract;
use Modules\CustomerStock\Tables\CustomerStockTableSchemaProvider;
use Modules\Identity\Registries\PermissionRegistry;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký quyền `customer_stock.*` cho module CustomerStock vào Identity.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): đăng ký 2 quyền `customer_stock.view` và `customer_stock.manage`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Service Container `$app`.
 * - OUTPUT: Đưa nhóm quyền `customer_stock` vào `PermissionRegistry`.
 * =====================================================================
 */
class RegisterCore implements ModuleRegistrarContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký quyền quản trị Kho ký gửi vào `PermissionRegistry`.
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
            $app->make(PermissionRegistry::class)->registerModule('customer_stock', [
                'label'       => 'Kho hàng ký gửi (CustomerStock)',
                'permissions' => [
                    'customer_stock.view'   => 'Xem danh sách, chi tiết lô hàng và sổ cái kho ký gửi',
                    'customer_stock.manage' => 'Kiểm kê điều chỉnh số lượng và cập nhật ghi chú kho ký gửi',
                ],
            ]);
        }

        if ($app->bound(TableSchemaRegistryContract::class)) {
            $app->make(TableSchemaRegistryContract::class)->register(new CustomerStockTableSchemaProvider());
        }
    }
}
