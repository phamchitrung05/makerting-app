<?php

namespace Modules\Customer\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Customer\Models\Customer;
use Modules\Identity\Registries\PermissionRegistry;
use Modules\Taxonomy\Registries\TaxonomyRegistry;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký tích hợp nền của module Customer vào Taxonomy
 * và PermissionRegistry.
 * =====================================================================
 *
 * Được `CustomerServiceProvider::boot()` gọi để đăng ký alias morph
 * `'customer' => Customer::class` vào `TaxonomyRegistry` và bộ quyền CRM
 * vào `PermissionRegistry`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): đăng ký TaxonomyRegistry và PermissionRegistry.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Container $app.
 * - OUTPUT: void (cập nhật registry nền tương ứng).
 * =====================================================================
 */
class RegisterCore implements ModuleRegistrarContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký scope taxonomy và nhóm quyền cho module Customer.
     * =====================================================================
     *
     * INPUT:
     * - $app: Container ứng dụng Laravel.
     *
     * OUTPUT:
     * - void.
     *
     * SIDE EFFECT:
     * - Đăng ký `'customer'` vào `TaxonomyRegistry` và 4 quyền `customer.*`
     *   vào `PermissionRegistry`.
     * =====================================================================
     */
    public function register(Container $app): void
    {
        if (class_exists(TaxonomyRegistry::class) && $app->bound(TaxonomyRegistry::class)) {
            $app->make(TaxonomyRegistry::class)->register('customer', Customer::class);
        }

        if (class_exists(PermissionRegistry::class) && $app->bound(PermissionRegistry::class)) {
            $app->make(PermissionRegistry::class)->registerModule('customer', [
                'label'       => 'Quản lý Khách hàng',
                'permissions' => [
                    'customer.view'   => 'Xem danh sách và chi tiết khách hàng',
                    'customer.create' => 'Tạo mới khách hàng và ghi chú chăm sóc',
                    'customer.update' => 'Cập nhật thông tin khách hàng',
                    'customer.manage' => 'Xóa hoặc khôi phục khách hàng',
                ],
            ]);
        }
    }
}
