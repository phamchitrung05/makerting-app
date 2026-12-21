<?php

namespace Modules\AiAgentStudio\Providers;

use Modules\AiAgentStudio\Ai\Presets\CentralAssistantPreset;
use Modules\AiAgentStudio\Ai\Skills\CentralAssistantSkill;
use Modules\AiAgentStudio\Ai\Tools\AggregateDataTool;
use Modules\AiAgentStudio\Ai\Tools\DelegateToAgentTool;
use Modules\AiAgentStudio\Ai\Tools\DescribeResourceTool;
use Modules\AiAgentStudio\Ai\Tools\ExecutiveSummaryTool;
use Modules\AiAgentStudio\Ai\Tools\ListResourcesTool;
use Modules\AiAgentStudio\Ai\Tools\QuerySystemDataTool;
use Modules\AiAgentStudio\Ai\Tools\SaveStudioKnowledgeTool;
use Modules\AiAgentStudio\Ai\Tools\SearchStudioKnowledgeTool;
use Modules\AiAgentStudio\Ai\Tools\SystemHealthCheckTool;
use Modules\AiAgentStudio\Ai\Train\StudioKnowledgeExtractor;
use Modules\AiAgentStudio\Ai\Train\StudioNaturalTrainer;
use Modules\AiAgentStudio\Ai\Train\StudioTrainCommandExecutor;
use Modules\AiAgentStudio\Ai\Train\StudioTrainCommandParser;
use Modules\AiAgentStudio\Contracts\StudioKnowledgeRepositoryContract;
use Modules\AiAgentStudio\Contracts\StudioTrainerContract;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\AiAgentStudio\Register\RegisterCore;
use Modules\AiAgentStudio\Register\RegisterTaskCenter;
use Modules\AiAgentStudio\Registries\AgentDispatchRegistry;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\AiAgentStudio\Registries\AgentSkillRegistry;
use Modules\AiAgentStudio\Registries\AgentToolRegistry;
use Modules\AiAgentStudio\Registries\QueryableEntityRegistry;
use Modules\AiAgentStudio\Registries\ReportMetricRegistry;
use Modules\AiAgentStudio\Services\AgentPresetSyncService;
use Modules\AiAgentStudio\Services\AgentSkillSyncService;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\AiAgentStudio\Services\AiAgentLifecycleService;
use Modules\AiAgentStudio\Services\Delegation\AgentDelegationExecutor;
use Modules\AiAgentStudio\Services\Delegation\AgentDelegationPolicy;
use Modules\AiAgentStudio\Services\GenericTools\AggregateExecutor;
use Modules\AiAgentStudio\Services\GenericTools\CursorCodec;
use Modules\AiAgentStudio\Services\GenericTools\DateRangeResolver;
use Modules\AiAgentStudio\Services\GenericTools\FilterValidator;
use Modules\AiAgentStudio\Services\GenericTools\GenericToolConfig;
use Modules\AiAgentStudio\Services\GenericTools\ResourceCatalogService;
use Modules\AiAgentStudio\Services\GenericTools\TypedQueryExecutor;
use Modules\AiAgentStudio\Services\Knowledge\StudioKnowledgePayloadHydrator;
use Modules\AiAgentStudio\Services\Knowledge\StudioKnowledgeScorer;
use Modules\AiAgentStudio\Services\Query\StudioDataQueryExecutor;
use Modules\AiAgentStudio\Services\Report\ExecutiveSummaryExecutor;
use Modules\AiAgentStudio\Services\Skills\SkillDependencyValidator;
use Modules\AiAgentStudio\Services\Skills\SkillImpactAnalyzer;
use Modules\AiAgentStudio\Services\Skills\SkillReadinessResolver;
use Modules\AiAgentStudio\Services\Skills\SkillRuntimeLoader;
use Modules\AiAgentStudio\Services\Skills\SkillVersionService;
use Modules\AiAgentStudio\Services\StudioKnowledgeRepository;
use Modules\AiAgentStudio\Services\StudioPiiAnonymizer;
use Modules\Core\Contracts\AgentDispatchRegistryContract;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\Contracts\ReportMetricRegistryContract;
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

        $delegatableConfigPath = module_path($this->name, 'config/delegatable_agents.php');
        if (is_file($delegatableConfigPath)) {
            $this->mergeConfigFrom($delegatableConfigPath, 'aiagentstudio.delegatable_agents');
        }

        $genericToolsConfigPath = module_path($this->name, 'config/generic_tools.php');
        if (is_file($genericToolsConfigPath)) {
            $this->mergeConfigFrom($genericToolsConfigPath, 'aiagentstudio.generic_tools');
        }

        $skillsConfigPath = module_path($this->name, 'config/skills.php');
        if (is_file($skillsConfigPath)) {
            $this->mergeConfigFrom($skillsConfigPath, 'aiagentstudio.skills');
        }

        $this->app->singleton(AgentDispatchRegistry::class, fn () => new AgentDispatchRegistry());
        $this->app->alias(AgentDispatchRegistry::class, AgentDispatchRegistryContract::class);
        $this->app->singleton(AgentDelegationPolicy::class, fn () => new AgentDelegationPolicy());
        $this->app->singleton(
            AgentDelegationExecutor::class,
            fn ($app) => new AgentDelegationExecutor(
                $app->make(AgentDispatchRegistryContract::class),
                $app->make(AgentDelegationPolicy::class),
            )
        );

        $this->app->singleton(AgentToolRegistry::class, fn () => new AgentToolRegistry());
        $this->app->alias(AgentToolRegistry::class, AgentToolRegistryContract::class);

        $this->app->singleton(QueryableEntityRegistry::class, fn () => new QueryableEntityRegistry());
        $this->app->alias(QueryableEntityRegistry::class, QueryableEntityRegistryContract::class);

        $this->app->singleton(GenericToolConfig::class, fn () => new GenericToolConfig());
        $this->app->singleton(DateRangeResolver::class, fn () => new DateRangeResolver());
        $this->app->singleton(CursorCodec::class, fn () => new CursorCodec());
        $this->app->singleton(
            FilterValidator::class,
            fn ($app) => new FilterValidator(
                $app->make(GenericToolConfig::class),
                $app->make(DateRangeResolver::class),
            )
        );
        $this->app->singleton(
            ResourceCatalogService::class,
            fn ($app) => new ResourceCatalogService(
                $app->make(QueryableEntityRegistryContract::class),
                $app->make(GenericToolConfig::class),
            )
        );
        $this->app->singleton(
            TypedQueryExecutor::class,
            fn ($app) => new TypedQueryExecutor(
                $app->make(FilterValidator::class),
                $app->make(CursorCodec::class),
                $app->make(GenericToolConfig::class),
            )
        );
        $this->app->singleton(
            AggregateExecutor::class,
            fn ($app) => new AggregateExecutor(
                $app->make(QueryableEntityRegistryContract::class),
                $app->make(FilterValidator::class),
                $app->make(GenericToolConfig::class),
            )
        );

        $this->app->singleton(
            StudioDataQueryExecutor::class,
            fn ($app) => new StudioDataQueryExecutor(
                $app->make(QueryableEntityRegistryContract::class),
                $app->make(TypedQueryExecutor::class),
            )
        );

        $this->app->singleton(ReportMetricRegistry::class, fn () => new ReportMetricRegistry());
        $this->app->alias(ReportMetricRegistry::class, ReportMetricRegistryContract::class);

        $this->app->singleton(
            ExecutiveSummaryExecutor::class,
            fn ($app) => new ExecutiveSummaryExecutor(
                $app->make(ReportMetricRegistryContract::class),
            )
        );

        $this->app->singleton(AgentSkillRegistry::class, fn () => new AgentSkillRegistry());
        $this->app->alias(AgentSkillRegistry::class, AgentSkillRegistryContract::class);

        $this->app->singleton(AgentPresetRegistry::class, fn () => new AgentPresetRegistry());
        $this->app->singleton(
            AgentPresetSyncService::class,
            fn ($app) => new AgentPresetSyncService($app->make(AgentPresetRegistry::class))
        );
        $this->app->singleton(SkillVersionService::class, fn () => new SkillVersionService());
        $this->app->singleton(
            AgentSkillSyncService::class,
            fn ($app) => new AgentSkillSyncService(
                $app->make(AgentSkillRegistryContract::class),
                $app->make(SkillVersionService::class),
            )
        );
        $this->app->singleton(
            SkillDependencyValidator::class,
            fn ($app) => new SkillDependencyValidator(
                $app->make(AgentToolRegistryContract::class),
                $app->make(QueryableEntityRegistryContract::class),
                $app->make(AgentSkillRegistryContract::class),
            )
        );
        $this->app->singleton(
            SkillReadinessResolver::class,
            fn ($app) => new SkillReadinessResolver(
                $app->make(AgentToolRegistryContract::class),
                $app->make(QueryableEntityRegistryContract::class),
                $app->make(SkillDependencyValidator::class),
                $app->make(AgentSkillRegistryContract::class),
            )
        );
        $this->app->singleton(
            SkillImpactAnalyzer::class,
            fn ($app) => new SkillImpactAnalyzer(
                $app->make(SkillReadinessResolver::class),
            )
        );
        $this->app->singleton(
            SkillRuntimeLoader::class,
            fn ($app) => new SkillRuntimeLoader(
                $app->make(SkillReadinessResolver::class),
                $app->make(AgentSkillRegistryContract::class),
            )
        );

        $this->app->singleton(StudioPiiAnonymizer::class, fn () => new StudioPiiAnonymizer());
        $this->app->singleton(StudioKnowledgeScorer::class, fn () => new StudioKnowledgeScorer());
        $this->app->singleton(
            StudioKnowledgePayloadHydrator::class,
            fn ($app) => new StudioKnowledgePayloadHydrator(
                $app->make(StudioPiiAnonymizer::class),
                $app->make(StudioKnowledgeScorer::class),
            )
        );
        $this->app->singleton(
            StudioKnowledgeRepository::class,
            fn ($app) => new StudioKnowledgeRepository(
                $app->make(StudioPiiAnonymizer::class),
                $app->make(StudioKnowledgeScorer::class),
                $app->make(StudioKnowledgePayloadHydrator::class),
            )
        );
        $this->app->alias(StudioKnowledgeRepository::class, StudioKnowledgeRepositoryContract::class);
        $this->app->singleton(AiAgentLifecycleService::class, fn () => new AiAgentLifecycleService());

        $this->app->singleton(
            AgentStudioRunner::class,
            fn ($app) => new AgentStudioRunner(
                $app->make(LaravelAiProviderBridge::class),
                $app->make(AgentToolRegistryContract::class),
                $app->make(TaskTrackerContract::class),
                $app->make(AgentSkillRegistryContract::class),
                $app->make(StudioKnowledgeRepositoryContract::class),
                $app->make(QueryableEntityRegistryContract::class),
                $app->make(SkillRuntimeLoader::class),
            )
        );

        $this->app->singleton(StudioTrainCommandParser::class, fn () => new StudioTrainCommandParser());
        $this->app->singleton(
            StudioKnowledgeExtractor::class,
            fn ($app) => new StudioKnowledgeExtractor(
                $app->make(CoreAiGatewayContract::class),
            )
        );
        $this->app->singleton(
            StudioTrainCommandExecutor::class,
            fn ($app) => new StudioTrainCommandExecutor(
                $app->make(StudioKnowledgeExtractor::class),
                $app->make(StudioKnowledgeRepositoryContract::class),
                $app->make(AgentStudioRunner::class),
            )
        );
        $this->app->singleton(
            StudioNaturalTrainer::class,
            fn ($app) => new StudioNaturalTrainer(
                $app->make(StudioKnowledgeExtractor::class),
                $app->make(StudioKnowledgeRepositoryContract::class),
                $app->make(AgentStudioRunner::class),
                $app->make(StudioTrainCommandExecutor::class),
            )
        );
        $this->app->alias(StudioNaturalTrainer::class, StudioTrainerContract::class);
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

        if ($this->app->bound(AgentToolRegistryContract::class)) {
            /** @var AgentToolRegistryContract $toolRegistry */
            $toolRegistry = $this->app->make(AgentToolRegistryContract::class);
            $toolRegistry->register(new QuerySystemDataTool(
                $this->app->bound(StudioDataQueryExecutor::class)
                    ? $this->app->make(StudioDataQueryExecutor::class)
                    : null
            ));
            $toolRegistry->register(new ListResourcesTool(
                $this->app->bound(ResourceCatalogService::class)
                    ? $this->app->make(ResourceCatalogService::class)
                    : null
            ));
            $toolRegistry->register(new DescribeResourceTool(
                $this->app->bound(ResourceCatalogService::class)
                    ? $this->app->make(ResourceCatalogService::class)
                    : null
            ));
            $toolRegistry->register(new AggregateDataTool(
                $this->app->bound(AggregateExecutor::class)
                    ? $this->app->make(AggregateExecutor::class)
                    : null
            ));
            $toolRegistry->register(new ExecutiveSummaryTool(
                $this->app->bound(ExecutiveSummaryExecutor::class)
                    ? $this->app->make(ExecutiveSummaryExecutor::class)
                    : null
            ));
            $toolRegistry->register(new SearchStudioKnowledgeTool());
            $toolRegistry->register(new SaveStudioKnowledgeTool());
            $toolRegistry->register(new SystemHealthCheckTool());
            $toolRegistry->register(new DelegateToAgentTool(
                $this->app->bound(AgentDelegationExecutor::class)
                    ? $this->app->make(AgentDelegationExecutor::class)
                    : null
            ));
        }

        if ($this->app->bound(AgentSkillRegistryContract::class)) {
            /** @var AgentSkillRegistryContract $skillRegistry */
            $skillRegistry = $this->app->make(AgentSkillRegistryContract::class);
            $skillRegistry->register(new CentralAssistantSkill());
        }

        if ($this->app->bound(AgentPresetRegistry::class)) {
            /** @var AgentPresetRegistry $presetRegistry */
            $presetRegistry = $this->app->make(AgentPresetRegistry::class);
            $presetRegistry->register(new CentralAssistantPreset());
        }

        foreach ($this->registrars as $registrarClass) {
            /** @var ModuleRegistrarContract $registrar */
            $registrar = new $registrarClass();
            $registrar->register($this->app);
        }
    }
}
