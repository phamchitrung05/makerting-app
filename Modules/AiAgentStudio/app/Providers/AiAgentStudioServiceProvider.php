<?php

namespace Modules\AiAgentStudio\Providers;

use Modules\AiAgentStudio\Register\RegisterCore;
use Modules\AiAgentStudio\Register\RegisterTaskCenter;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\AiAgentStudio\Registries\AgentSkillRegistry;
use Modules\AiAgentStudio\Registries\AgentToolRegistry;
use Modules\AiAgentStudio\Services\AgentPresetSyncService;
use Modules\AiAgentStudio\Services\AgentSkillSyncService;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\CoreAi\Services\LaravelAiProviderBridge;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Nwidart\Modules\Support\ModuleServiceProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service Provider khởi động của module AiAgentStudio (Tầng 3).
 * =====================================================================
 *
 * Khởi tạo Tầng 3 — Xưởng điều phối AI Agent trên nền `laravel/ai`.
 * Toàn bộ việc đăng ký tích hợp sang các module khác (TaskCenter, Slug,
 * Permission) được tách sạch vào thư mục `app/Register/` theo chuẩn
 * `ModuleRegistrarContract`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register() : nạp container bindings nền của module.
 * - boot()     : thực thi danh sách `$registrars` trong `app/Register/`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : module.json, config/config.php, protected $name/$nameLower.
 * - OUTPUT: đăng ký providers con + bindings + chạy các registrar liên module.
 * =====================================================================
 */
class AiAgentStudioServiceProvider extends ModuleServiceProvider
{
    /**
     * Tên module PascalCase.
     */
    protected string $name = 'AiAgentStudio';

    /**
     * Tên alias chữ thường cho config/view (`aiagentstudio`).
     */
    protected string $nameLower = 'aiagentstudio';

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
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký binding dịch vụ của module vào container.
     * =====================================================================
     * INPUT: không. OUTPUT: void.
     * SIDE EFFECT: đăng ký singletons cho Tool/Skill/Preset Registry & Runner.
     * =====================================================================
     */
    public function register(): void
    {
        parent::register();

        $this->app->singleton(AgentToolRegistry::class, fn () => new AgentToolRegistry());
        $this->app->alias(AgentToolRegistry::class, AgentToolRegistryContract::class);

        $this->app->singleton(AgentSkillRegistry::class, fn () => new AgentSkillRegistry());
        $this->app->alias(AgentSkillRegistry::class, AgentSkillRegistryContract::class);

        $this->app->singleton(AgentPresetRegistry::class, fn () => new AgentPresetRegistry());
        $this->app->singleton(
            AgentPresetSyncService::class,
            fn ($app) => new AgentPresetSyncService($app->make(AgentPresetRegistry::class))
        );
        $this->app->singleton(
            AgentSkillSyncService::class,
            fn ($app) => new AgentSkillSyncService($app->make(AgentSkillRegistryContract::class))
        );

        $this->app->singleton(
            AgentStudioRunner::class,
            fn ($app) => new AgentStudioRunner(
                $app->make(LaravelAiProviderBridge::class),
                $app->make(AgentToolRegistryContract::class),
                $app->make(TaskTrackerContract::class),
                $app->make(AgentSkillRegistryContract::class),
            )
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Boot module — chạy tuần tự các lớp đăng ký trong `app/Register/`.
     * =====================================================================
     * INPUT: không. OUTPUT: void.
     * SIDE EFFECT: đăng ký tích hợp sang Core, Identity và TaskCenter.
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
