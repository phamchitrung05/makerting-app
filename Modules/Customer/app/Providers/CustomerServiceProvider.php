<?php

namespace Modules\Customer\Providers;

use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Customer\Register\RegisterCore;
use Modules\Customer\Register\RegisterMedia;
use Modules\Customer\Services\CustomerService;
use Nwidart\Modules\Support\ModuleServiceProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service Provider khởi động của module Customer.
 * =====================================================================
 *
 * Quản lý hồ sơ khách hàng CRM, phân loại qua Taxonomy, ảnh đại diện qua
 * Media và nhật ký chăm sóc nội bộ. Toàn bộ việc đăng ký sang các module
 * nền tảng được tách vào `app/Register/` theo `ModuleRegistrarContract`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(): đăng ký `CustomerService` và các provider con của module.
 * - boot(): thực thi tuần tự các lớp trong `$registrars`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : cấu hình từ `module.json` và `$name`/`$nameLower`.
 * - OUTPUT: nạp routes, migrations, config và tích hợp Registry lúc boot.
 * =====================================================================
 */
class CustomerServiceProvider extends ModuleServiceProvider
{
    /**
     * Tên module PascalCase.
     */
    protected string $name = 'Customer';

    /**
     * Tên alias chữ thường cho config/view (`customer`).
     */
    protected string $nameLower = 'customer';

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
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký binding dịch vụ của module Customer vào container.
     * =====================================================================
     *
     * INPUT:
     * - Không có.
     *
     * OUTPUT:
     * - void.
     *
     * SIDE EFFECT:
     * - Đăng ký singleton `CustomerService` và gọi `parent::register()`.
     * =====================================================================
     */
    public function register(): void
    {
        parent::register();

        $this->app->singleton(CustomerService::class);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Boot module và chạy các registrar tích hợp liên module.
     * =====================================================================
     *
     * INPUT:
     * - Không có.
     *
     * OUTPUT:
     * - void.
     *
     * SIDE EFFECT:
     * - Đăng ký Taxonomy scope `'customer'`, bộ quyền vào `PermissionRegistry`
     *   và slot `'customer.avatar'` vào `MediaSlotRegistry`.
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
