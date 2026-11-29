<?php

namespace Modules\AiAgentStudio\Providers;

use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\AiAgentStudio\Registries\AgentSkillRegistry;
use Modules\AiAgentStudio\Registries\AgentToolRegistry;
use Modules\AiAgentStudio\Services\AgentPresetSyncService;
use Modules\AiAgentStudio\Services\AgentSkillSyncService;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\AiAgentStudio\TaskCenter\StudioAgentTaskAdapter;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Registries\SlugRegistry;
use Modules\CoreAi\Services\LaravelAiProviderBridge;
use Modules\Identity\Registries\PermissionRegistry;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\Registries\TaskRunAdapterRegistry;
use Nwidart\Modules\Support\ModuleServiceProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service Provider khởi động của module AiAgentStudio (Tầng 3).
 * =====================================================================
 *
 * Khởi tạo Tầng 3 — Xưởng điều phối AI Agent trên nền `laravel/ai`.
 * Chịu trách nhiệm nạp config, migrations, providers con (`EventServiceProvider`,
 * `RouteServiceProvider`), đồng thời đăng ký slug alias và bộ quyền chuẩn
 * của module vào các Registry trung tâm.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register() : nạp container bindings nền của module.
 * - boot()     : đăng ký SlugRegistry (`ai_agent`) và PermissionRegistry (`agent.*`).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : module.json, config/config.php, protected $name/$nameLower.
 * - OUTPUT: đăng ký providers con + alias slug + phân quyền vào hệ thống.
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
     * =====================================================================
     * CHỨC NĂNG: Đăng ký binding dịch vụ của module vào container.
     * =====================================================================
     * INPUT: không. OUTPUT: void.
     * SIDE EFFECT: gọi parent::register().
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
     * CHỨC NĂNG: Boot module — đăng ký TaskCenter adapter, SlugRegistry và PermissionRegistry.
     * =====================================================================
     * INPUT: không. OUTPUT: void.
     * SIDE EFFECT:
     * - TaskRunAdapterRegistry nhận StudioAgentTaskAdapter (`ai_agent.run`).
     * - SlugRegistry nhận alias 'ai_agent' → AiAgent::class.
     * - PermissionRegistry nhận nhóm 'aiagentstudio' với 4 quyền agent.*.
     * =====================================================================
     */
    public function boot(): void
    {
        parent::boot();

        $this->app->make(TaskRunAdapterRegistry::class)
            ->register(new StudioAgentTaskAdapter());

        $this->app->make(SlugRegistry::class)
            ->register('ai_agent', AiAgent::class);

        $this->app->make(PermissionRegistry::class)->registerModule('aiagentstudio', [
            'label' => 'AI Agent Studio',
            'permissions' => [
                'agent.view' => 'Xem danh sách và nhật ký AI Agent',
                'agent.create' => 'Tạo mới AI Agent',
                'agent.manage' => 'Chỉnh sửa và xóa AI Agent',
                'agent.execute' => 'Chạy và thử nghiệm AI Agent',
            ],
        ]);
    }
}
