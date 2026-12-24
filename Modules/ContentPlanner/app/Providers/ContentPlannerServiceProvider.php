<?php

namespace Modules\ContentPlanner\Providers;

use Modules\ContentPlanner\Register\RegisterAiWorkflow;
use Modules\ContentPlanner\Services\CampaignWorkflowDispatcherService;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Nwidart\Modules\Support\ModuleServiceProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service Provider khởi động của module ContentPlanner (Tầng 3).
 * =====================================================================
 *
 * Lập lịch chiến dịch nội dung đa kênh: Campaigns, plan slots, calendar và dispatch tự động.
 *
 * Provider do nwidart/laravel-modules sinh và quản lý: gom các provider con
 * (Event, Route) và là nơi đăng ký binding, registry, event listener của module.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(): đăng ký binding container của module
 * - provides(): danh sách service provider cung cấp
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : cấu hình module từ module.json và protected $name/$nameLower
 * - OUTPUT: đăng ký providers con và binding vào container khi boot
 * =====================================================================
 */
class ContentPlannerServiceProvider extends ModuleServiceProvider
{
    /**
     * The name of the module.
     */
    protected string $name = 'ContentPlanner';

    /**
     * The lowercase version of the module name.
     */
    protected string $nameLower = 'contentplanner';

    /**
     * Command classes to register.
     *
     * @var string[]
     */
    // protected array $commands = [];

    /**
     * Provider classes to register.
     *
     * @var string[]
     */
    protected array $providers = [
        EventServiceProvider::class,
        RouteServiceProvider::class,
    ];

    /**
     * @var array<int, class-string<ModuleRegistrarContract>>
     */
    protected array $registrars = [
        RegisterAiWorkflow::class,
    ];

    public function register(): void
    {
        parent::register();

        $this->app->singleton(CampaignWorkflowDispatcherService::class);
    }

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
     * Define module schedules.
     * 
     * @param $schedule
     */
    // protected function configureSchedules(Schedule $schedule): void
    // {
    //     $schedule->command('inspire')->hourly();
    // }
}
