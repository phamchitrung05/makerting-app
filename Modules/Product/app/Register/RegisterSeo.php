<?php

namespace Modules\Product\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Product\Models\Product;
use Modules\Seo\Contracts\SeoModelRegistryContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký Product vào whitelist của module SEO.
 * =====================================================================
 *
 * Kiểm tra `$app->bound(SeoModelRegistryContract::class)` để giữ phụ thuộc
 * lỏng — tắt module `Seo` thì module `Product` vẫn chạy bình thường.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): đăng ký `Product::class` vào `SeoModelRegistryContract`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `Container $app`.
 * - OUTPUT: void (cập nhật whitelist SEO cho model `Product`).
 * =====================================================================
 */
class RegisterSeo implements ModuleRegistrarContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký `Product::class` vào `SeoModelRegistryContract`.
     * =====================================================================
     * INPUT: Container $app.
     * OUTPUT: void.
     * SIDE EFFECT: ghi `Product::class` vào SEO Model Registry để hỗ trợ `/v1/admin/seo/meta`.
     * =====================================================================
     */
    public function register(Container $app): void
    {
        if (! interface_exists(SeoModelRegistryContract::class) || ! $app->bound(SeoModelRegistryContract::class)) {
            return;
        }

        $app->make(SeoModelRegistryContract::class)->register(Product::class);
    }
}
