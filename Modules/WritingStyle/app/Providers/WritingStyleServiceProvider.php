<?php

namespace Modules\WritingStyle\Providers;

use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\WritingStyleProviderContract;
use Modules\WritingStyle\Register\RegisterAiStudio;
use Modules\WritingStyle\Register\RegisterCore;
use Modules\WritingStyle\Register\RegisterTaskCenter;
use Modules\WritingStyle\Services\CoreWritingStyleProvider;
use Modules\WritingStyle\Services\DnaBlueprintService;
use Modules\WritingStyle\Services\WritingProfileSnapshotService;
use Nwidart\Modules\Support\ModuleServiceProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service Provider khởi động của module WritingStyle (Tầng 2).
 * =====================================================================
 *
 * Quản lý nạp cấu hình (`config/config.php`, `config/dna_blueprint.php`),
 * bind các service lõi (DnaBlueprintService) và chạy tuần tự danh sách
 * `$registrars` trong `app/Register/` để tích hợp với Core, Taxonomy,
 * Identity, TaskCenter và AiAgentStudio theo chuẩn `ModuleRegistrarContract`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(): gọi parent::register() và bind singleton DnaBlueprintService.
 * - boot()    : nạp tài nguyên module và thực thi các lớp `$registrars`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : cấu hình module từ module.json và `config/`.
 * - OUTPUT: đăng ký provider con, singleton services và registry liên module.
 * =====================================================================
 */
class WritingStyleServiceProvider extends ModuleServiceProvider
{
    /**
     * Tên module PascalCase.
     */
    protected string $name = 'WritingStyle';

    /**
     * Tên alias chữ thường cho config/view (`writingstyle`).
     */
    protected string $nameLower = 'writingstyle';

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
        RegisterTaskCenter::class,
        RegisterAiStudio::class,
    ];

    /**
     * CHỨC NĂNG: Đăng ký binding dịch vụ lõi của module vào container.
     * INPUT: không. OUTPUT: void.
     * SIDE EFFECT: đăng ký singleton DnaBlueprintService.
     */
    public function register(): void
    {
        parent::register();

        $this->app->singleton(DnaBlueprintService::class);
        $this->app->singleton(WritingProfileSnapshotService::class);
        $this->app->singleton(WritingStyleProviderContract::class, CoreWritingStyleProvider::class);
    }

    /**
     * CHỨC NĂNG: Khởi động module và chạy các lớp đăng ký liên module.
     * INPUT: không. OUTPUT: void.
     * SIDE EFFECT: đăng ký Slug, Taxonomy, Permissions, TaskCenter Adapters & AI Studio.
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
