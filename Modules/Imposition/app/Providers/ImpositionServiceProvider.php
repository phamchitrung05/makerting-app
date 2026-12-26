<?php

namespace Modules\Imposition\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Imposition\Console\Commands\CleanupImpositionTempFilesCommand;
use Modules\Imposition\Register\RegisterAiStudio;
use Modules\Imposition\Register\RegisterIdentity;
use Modules\Imposition\Register\RegisterTaskCenter;
use Modules\Imposition\Services\ImpositionEngineClient;
use Modules\Imposition\Services\ImpositionExportService;
use Modules\Imposition\Services\ImpositionPresetService;
use Modules\Imposition\Services\ImpositionProjectService;
use Modules\Imposition\Services\ImpositionQuoteService;
use Modules\Imposition\Services\ImpositionStorageService;
use Nwidart\Modules\Support\ModuleServiceProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service Provider khởi động module Imposition (Tầng 3).
 * =====================================================================
 *
 * Quản lý phôi khổ giấy & bon máy bế (`imposition_sheet_presets`), phiên
 * bình file (`imposition_projects`), mẫu tem (`imposition_items`), xuất
 * file sản xuất qua Queue `TaskCenter` và dọn file tạm định kỳ hằng ngày.
 * Tuân thủ phụ thuộc 1 chiều tuyệt đối.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(): đăng ký singleton cho toàn bộ services nội bộ của Imposition.
 * - boot(): nạp module và chạy tuần tự `RegisterIdentity`, `RegisterAiStudio`, `RegisterTaskCenter`.
 * - configureSchedules(): lập lịch hằng ngày chạy `imposition:cleanup-temp`.
 * =====================================================================
 */
class ImpositionServiceProvider extends ModuleServiceProvider
{
    protected string $name = 'Imposition';

    protected string $nameLower = 'imposition';

    /** @var string[] */
    protected array $providers = [
        RouteServiceProvider::class,
    ];

    /** @var list<class-string> */
    protected array $commands = [
        CleanupImpositionTempFilesCommand::class,
    ];

    /** @var array<int, class-string<ModuleRegistrarContract>> */
    protected array $registrars = [
        RegisterIdentity::class,
        RegisterAiStudio::class,
        RegisterTaskCenter::class,
    ];

    /**
     * CHỨC NĂNG: Đăng ký các service singleton của module `Imposition` vào IoC container.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: gắn singleton binding trong container.
     */
    public function register(): void
    {
        parent::register();

        $this->mergeConfigFrom(__DIR__ . '/../../config/setting.php', 'settings_schemas.imposition');

        $this->app->singleton(ImpositionEngineClient::class);
        $this->app->singleton(ImpositionStorageService::class);
        $this->app->singleton(ImpositionPresetService::class);
        $this->app->singleton(ImpositionQuoteService::class);
        $this->app->singleton(ImpositionProjectService::class);
        $this->app->singleton(ImpositionExportService::class);
    }

    /**
     * CHỨC NĂNG: Khởi động module và chạy toàn bộ lớp tự đăng ký (`Register/*`) vào tầng dưới.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: đăng ký phân quyền Spatie, AI Tool và TaskCenter adapter.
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

    /**
     * CHỨC NĂNG: Lập lịch hằng ngày lúc 03:30 tự động dọn phiên bình nháp/lỗi chưa gắn đơn hàng quá hạn.
     * INPUT : Schedule $schedule. OUTPUT: void. SIDE EFFECT: đăng ký cron schedule hệ thống.
     */
    protected function configureSchedules(Schedule $schedule): void
    {
        $schedule->command('imposition:cleanup-temp')
            ->dailyAt('03:30')
            ->withoutOverlapping();
    }
}
