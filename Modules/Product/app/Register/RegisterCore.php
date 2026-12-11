<?php

namespace Modules\Product\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Registries\SlugRegistry;
use Modules\Identity\Registries\PermissionRegistry;
use Modules\Product\Models\Product;
use Modules\Taxonomy\Registries\TaxonomyRegistry;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký quyền, slug và taxonomy cho module Product.
 * =====================================================================
 *
 * Được `ProductServiceProvider::boot()` gọi để kết nối lỏng với các module
 * hạ tầng Tầng 0–1 (Identity, Core, Taxonomy) mà không tạo phụ thuộc vòng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): đăng ký `PermissionRegistry`, `SlugRegistry`
 *   và `TaxonomyRegistry`.
 * =====================================================================
 */
class RegisterCore implements ModuleRegistrarContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký quyền `product.*` và morph alias `'product'` vào hệ thống.
     * =====================================================================
     * INPUT: Container $app.
     * OUTPUT: void.
     * SIDE EFFECT: cập nhật `PermissionRegistry`, `SlugRegistry`, `TaxonomyRegistry`.
     * =====================================================================
     */
    public function register(Container $app): void
    {
        if (class_exists(PermissionRegistry::class) && $app->bound(PermissionRegistry::class)) {
            $app->make(PermissionRegistry::class)->registerModule('product', [
                'label'       => 'Quản lý Sản phẩm',
                'permissions' => [
                    'product.view'   => 'Xem danh sách và chi tiết sản phẩm',
                    'product.create' => 'Tạo mới sản phẩm',
                    'product.update' => 'Cập nhật thông tin sản phẩm',
                    'product.manage' => 'Xóa sản phẩm',
                ],
            ]);
        }

        if (class_exists(SlugRegistry::class) && $app->bound(SlugRegistry::class)) {
            $app->make(SlugRegistry::class)->register('product', Product::class);
        }

        if (class_exists(TaxonomyRegistry::class) && $app->bound(TaxonomyRegistry::class)) {
            $app->make(TaxonomyRegistry::class)->register('product', Product::class);
        }
    }
}
