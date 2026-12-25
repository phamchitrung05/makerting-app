<?php

namespace Modules\Product\Providers;

use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\ProductServiceDirectoryContract;
use Modules\Core\Contracts\SheetPricingDirectoryContract;
use Modules\Product\Register\RegisterAiStudio;
use Modules\Product\Register\RegisterCore;
use Modules\Product\Register\RegisterMedia;
use Modules\Product\Register\RegisterSeo;
use Modules\Product\Services\ProductService;
use Modules\Product\Services\ProductServiceDirectoryService;
use Modules\Product\Services\ProductServiceItemService;
use Modules\Product\Services\SheetPricingDirectoryService;
use Nwidart\Modules\Support\ModuleServiceProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service Provider khởi động của module Product.
 * =====================================================================
 *
 * Đăng ký dịch vụ `ProductService` và chạy tuần tự các lớp registrar
 * (`RegisterCore`, `RegisterMedia`, `RegisterSeo`, `RegisterAiStudio`) để tích hợp lỏng
 * quyền truy cập, slug, taxonomy, media slots, SEO whitelist và AI tools.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(): đăng ký singleton `ProductService` và provider con.
 * - boot(): thực thi các lớp trong `$registrars`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : cấu hình `module.json` và `$name`/`$nameLower`.
 * - OUTPUT: nạp routes, migrations, config và registry của Product.
 * =====================================================================
 */
class ProductServiceProvider extends ModuleServiceProvider
{
    /** Tên module PascalCase. */
    protected string $name = 'Product';

    /** Tên alias chữ thường (`product`). */
    protected string $nameLower = 'product';

    /**
     * Danh sách provider con của module.
     *
     * @var string[]
     */
    protected array $providers = [
        EventServiceProvider::class,
        RouteServiceProvider::class,
    ];

    /**
     * Danh sách các lớp đăng ký liên module trong `app/Register/`.
     *
     * @var array<int, class-string<ModuleRegistrarContract>>
     */
    protected array $registrars = [
        RegisterCore::class,
        RegisterMedia::class,
        RegisterSeo::class,
        RegisterAiStudio::class,
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký binding dịch vụ của module Product vào container.
     * =====================================================================
     * INPUT: không. OUTPUT: void.
     * SIDE EFFECT: đăng ký singleton `ProductService` và provider con.
     * =====================================================================
     */
    public function register(): void
    {
        parent::register();

        $this->app->singleton(ProductService::class);
        $this->app->singleton(ProductServiceItemService::class);
        $this->app->singleton(ProductServiceDirectoryContract::class, ProductServiceDirectoryService::class);
        $this->app->singleton(SheetPricingDirectoryContract::class, SheetPricingDirectoryService::class);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Boot module và chạy tuần tự các registrar tích hợp.
     * =====================================================================
     * INPUT: không. OUTPUT: void.
     * SIDE EFFECT: đăng ký permissions, morphMap, media slots và AI tools.
     * =====================================================================
     */
    public function boot(): void
    {
        parent::boot();

        foreach ($this->registrars as $registrarClass) {
            /** @var ModuleRegistrarContract $registrar */
            $registrar = new $registrarClass();
            $registrar->register($this->app);
        }
    }
}
