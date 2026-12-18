<?php

namespace Modules\Customer\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\TableSchemaRegistryContract;
use Modules\Customer\Tables\CustomerTableSchemaProvider;
use Modules\Identity\Registries\PermissionRegistry;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký bộ quyền của module Customer vào PermissionRegistry.
 * =====================================================================
 *
 * Được `CustomerServiceProvider::boot()` gọi để đăng ký 4 quyền quản trị
 * khách hàng (`customer.view`, `customer.create`, `customer.update`,
 * `customer.manage`) vào `PermissionRegistry`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): đăng ký nhóm quyền `'customer'` vào hệ thống.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Container $app.
 * - OUTPUT: void (cập nhật `PermissionRegistry`).
 * =====================================================================
 */
class RegisterCore implements ModuleRegistrarContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký nhóm quyền cho module Customer.
     * =====================================================================
     *
     * INPUT:
     * - $app: Container ứng dụng Laravel.
     *
     * OUTPUT:
     * - void.
     *
     * SIDE EFFECT:
     * - Đăng ký 4 quyền `customer.*` vào `PermissionRegistry`.
     * =====================================================================
     */
    public function register(Container $app): void
    {
        if (class_exists(PermissionRegistry::class) && $app->bound(PermissionRegistry::class)) {
            $app->make(PermissionRegistry::class)->registerModule('customer', [
                'label'       => 'Quản lý Khách hàng',
                'permissions' => [
                    'customer.view'   => 'Xem danh sách và chi tiết khách hàng',
                    'customer.create' => 'Tạo mới khách hàng',
                    'customer.update' => 'Cập nhật thông tin khách hàng',
                    'customer.manage' => 'Xóa khách hàng',
                ],
            ]);
        }

        if ($app->bound(TableSchemaRegistryContract::class)) {
            $app->make(TableSchemaRegistryContract::class)->register(new CustomerTableSchemaProvider());
        }
    }
}
