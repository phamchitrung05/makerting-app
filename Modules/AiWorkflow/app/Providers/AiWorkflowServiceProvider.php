<?php

namespace Modules\AiWorkflow\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Modules\AiWorkflow\Console\InstallSystemWorkflowsCommand;
use Modules\AiWorkflow\Console\ProcessWorkflowTimeoutsCommand;
use Modules\AiWorkflow\Console\RunScheduledWorkflowsCommand;
use Modules\AiWorkflow\Register\RegisterAiStudio;
use Modules\AiWorkflow\Register\RegisterCore;
use Modules\AiWorkflow\Register\RegisterTaskCenter;
use Modules\AiWorkflow\Registries\SystemWorkflowRegistry;
use Modules\AiWorkflow\Registries\WorkflowChannelResponderRegistry;
use Modules\AiWorkflow\Registries\WorkflowNodeRegistry;
use Modules\AiWorkflow\Registries\WorkflowTriggerRegistry;
use Modules\AiWorkflow\Services\AiWorkflowRunService;
use Modules\AiWorkflow\Services\AiWorkflowService;
use Modules\AiWorkflow\Services\AiWorkflowVersionService;
use Modules\AiWorkflow\Services\Engine\WorkflowDispatcherService;
use Modules\AiWorkflow\Services\Engine\WorkflowEntryGuardEvaluator;
use Modules\AiWorkflow\Services\Engine\WorkflowGraphRunner;
use Modules\AiWorkflow\Services\Engine\WorkflowRunStateManager;
use Modules\AiWorkflow\Services\Engine\WorkflowStateInterpolator;
use Modules\AiWorkflow\Services\Expression\SafeExpressionEvaluator;
use Modules\AiWorkflow\Services\Graph\WorkflowGraphNavigator;
use Modules\AiWorkflow\Services\Graph\WorkflowGraphValidator;
use Modules\AiWorkflow\Services\Intent\TechnicalNoiseFilter;
use Modules\AiWorkflow\Services\Intent\WorkflowIntentClassifierService;
use Modules\AiWorkflow\Services\Nodes\AgentStepNodeExecutor;
use Modules\AiWorkflow\Services\Nodes\AiRouterNodeExecutor;
use Modules\AiWorkflow\Services\Nodes\AiToolActionNodeExecutor;
use Modules\AiWorkflow\Services\Nodes\CollectBriefNodeExecutor;
use Modules\AiWorkflow\Services\Nodes\ConditionNodeExecutor;
use Modules\AiWorkflow\Services\Nodes\FollowupWaitNodeExecutor;
use Modules\AiWorkflow\Services\Nodes\HandoffEscalateNodeExecutor;
use Modules\AiWorkflow\Services\Nodes\Support\AgentStepResumeClassifier;
use Modules\AiWorkflow\Services\Nodes\Support\BriefSlotGate;
use Modules\AiWorkflow\Services\Nodes\Support\ChannelPersonaPromptResolver;
use Modules\AiWorkflow\Services\Nodes\Support\WorkflowToolInvocationRunner;
use Modules\AiWorkflow\Services\Nodes\ToolActionNodeExecutor;
use Modules\AiWorkflow\Services\Nodes\TriggerNodeExecutor;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\SystemWorkflowRegistryContract;
use Modules\Core\Contracts\WorkflowChannelResponderRegistryContract;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\Core\Contracts\WorkflowNodeRegistryContract;
use Modules\Core\Contracts\WorkflowTriggerRegistryContract;
use Modules\Core\Contracts\WorkflowTurnClassifierContract;
use Nwidart\Modules\Support\ModuleServiceProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service Provider khởi động module AiWorkflow (Tầng 3.5).
 * =====================================================================
 *
 * Quản lý định nghĩa quy trình trực quan (`ai_workflows`), bản chụp phiên bản
 * bất biến (`ai_workflow_versions`), trạng thái thực thi (`ai_workflow_runs`)
 * và nhật ký từng bước (`ai_workflow_run_steps`).
 *
 * Không import trực tiếp Model hay Service của Tầng 4 (`OmniInbox`, `Order`, `Blog`...).
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(), boot(), configureSchedules().
 * INPUT/OUTPUT CỦA CLASS (tổng thể): container/lịch Laravel → singleton, node và tác vụ định kỳ.
 */
class AiWorkflowServiceProvider extends ModuleServiceProvider
{
    /** Tên module PascalCase. */
    protected string $name = 'AiWorkflow';

    /** Tên alias chữ thường cho config/view (`aiworkflow`). */
    protected string $nameLower = 'aiworkflow';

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
     * @var list<class-string>
     */
    protected array $commands = [
        ProcessWorkflowTimeoutsCommand::class,
        RunScheduledWorkflowsCommand::class,
        InstallSystemWorkflowsCommand::class,
    ];

    /**
     * Danh sách các lớp đăng ký liên module trong `app/Register/`.
     *
     * @var array<int, class-string<ModuleRegistrarContract>>
     */
    protected array $registrars = [
        RegisterCore::class,
        RegisterAiStudio::class,
        RegisterTaskCenter::class,
    ];

    /** INPUT: Container ứng dụng. OUTPUT: Singleton dịch vụ và chín executor được đăng ký. */
    public function register(): void
    {
        parent::register();

        $this->app->singleton(WorkflowTriggerRegistry::class);
        $this->app->singleton(WorkflowTriggerRegistryContract::class, WorkflowTriggerRegistry::class);
        $this->app->singleton(WorkflowChannelResponderRegistry::class);
        $this->app->singleton(WorkflowChannelResponderRegistryContract::class, WorkflowChannelResponderRegistry::class);
        $this->app->singleton(SystemWorkflowRegistryContract::class, SystemWorkflowRegistry::class);
        $this->app->singleton(WorkflowRunStateManager::class);
        $this->app->singleton(WorkflowStateInterpolator::class);
        $this->app->singleton(WorkflowToolInvocationRunner::class);
        $this->app->singleton(SafeExpressionEvaluator::class);
        $this->app->singleton(BriefSlotGate::class);
        $this->app->singleton(TechnicalNoiseFilter::class);
        $this->app->singleton(WorkflowIntentClassifierService::class);
        $this->app->alias(WorkflowIntentClassifierService::class, WorkflowTurnClassifierContract::class);
        $this->app->singleton(ChannelPersonaPromptResolver::class);
        $this->app->singleton(AgentStepResumeClassifier::class);
        $this->app->singleton(WorkflowGraphValidator::class);
        $this->app->singleton(AiWorkflowVersionService::class);
        $this->app->singleton(AiWorkflowService::class);

        $this->app->singleton(WorkflowNodeRegistry::class, function ($app): WorkflowNodeRegistry {
            $registry = new WorkflowNodeRegistry();
            $registry->register($app->make(TriggerNodeExecutor::class));
            $registry->register($app->make(AiRouterNodeExecutor::class));
            $registry->register($app->make(CollectBriefNodeExecutor::class));
            $registry->register($app->make(ConditionNodeExecutor::class));
            $registry->register($app->make(ToolActionNodeExecutor::class));
            $registry->register($app->make(AiToolActionNodeExecutor::class));
            $registry->register($app->make(AgentStepNodeExecutor::class));
            $registry->register($app->make(FollowupWaitNodeExecutor::class));
            $registry->register($app->make(HandoffEscalateNodeExecutor::class));

            return $registry;
        });
        $this->app->singleton(WorkflowNodeRegistryContract::class, WorkflowNodeRegistry::class);

        $this->app->singleton(WorkflowGraphNavigator::class);
        $this->app->singleton(WorkflowEntryGuardEvaluator::class);
        $this->app->singleton(WorkflowGraphRunner::class);
        $this->app->singleton(WorkflowDispatcherService::class);
        $this->app->singleton(AiWorkflowRunService::class);
        $this->app->singleton(WorkflowDispatcherContract::class, WorkflowDispatcherService::class);
    }

    /** INPUT: Container ứng dụng. OUTPUT: Module được khởi động; SIDE EFFECT: đăng ký liên module. */
    public function boot(): void
    {
        parent::boot();

        foreach ($this->registrars as $registrarClass) {
            /** @var ModuleRegistrarContract $registrar */
            $registrar = new $registrarClass();
            $registrar->register($this->app);
        }
    }

    /** INPUT: Bộ lập lịch Laravel. OUTPUT: Lịch timeout và cron có khóa chống trùng. */
    protected function configureSchedules(Schedule $schedule): void
    {
        $schedule->command('ai-workflow:process-timeouts')
            ->everyMinute()
            ->withoutOverlapping();

        // Hết hạn khóa sau 5 phút: lệnh bị dừng ngang thì lịch 10:00 không bị treo tới hôm sau.
        $schedule->command('ai-workflow:run-scheduled')
            ->everyMinute()
            ->withoutOverlapping(5);
    }
}
