<?php

namespace Modules\VisualStyle\Providers;

use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\PythonEngineClientContract;
use Modules\CoreAi\Contracts\CoreAiEmbeddingContract;
use Modules\VisualStyle\Console\Commands\BackfillVisualStyleV2Command;
use Modules\VisualStyle\Console\Commands\EvaluateVisualColorIntentCommand;
use Modules\VisualStyle\Console\Commands\ReanalyzeVisualIngredientsCommand;
use Modules\VisualStyle\Console\Commands\RunVisualStyleBenchmarkCommand;
use Modules\VisualStyle\Console\Commands\SyncVisualIngredientVectorsCommand;
use Modules\VisualStyle\Drivers\Pinterest\PinterestV5ApiClient;
use Modules\VisualStyle\Drivers\Pinterest\PinterestV5OAuthClient;
use Modules\VisualStyle\Register\RegisterAiStudio;
use Modules\VisualStyle\Register\RegisterCore;
use Modules\VisualStyle\Register\RegisterMedia;
use Modules\VisualStyle\Register\RegisterTaskCenter;
use Modules\VisualStyle\Services\Benchmark\VisualStyleBenchmarkService;
use Modules\VisualStyle\Services\Benchmark\VisualStyleConstraintAuditor;
use Modules\VisualStyle\Services\Benchmark\VisualStylePilotDatasetService;
use Modules\VisualStyle\Services\Dna\VisualIngredientDnaBridge;
use Modules\VisualStyle\Services\Dna\VisualStyleLabResultMapper;
use Modules\VisualStyle\Services\Embedding\VisualContentScrubber;
use Modules\VisualStyle\Services\Embedding\VisualIngredientVectorSyncService;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingService;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingTextBuilder;
use Modules\VisualStyle\Services\Exploration\CustomerVisualTasteService;
use Modules\VisualStyle\Services\Exploration\VisualExplorationMatrixBuilder;
use Modules\VisualStyle\Services\Exploration\VisualExplorationPackService;
use Modules\VisualStyle\Services\Exploration\VisualExplorationPromptCompiler;
use Modules\VisualStyle\Services\Exploration\VisualExplorationSelectionService;
use Modules\VisualStyle\Services\Feedback\VisualMatchFeedbackService;
use Modules\VisualStyle\Services\Governance\VisualStyleAutoSelectPolicyService;
use Modules\VisualStyle\Services\Governance\VisualStyleVariantProposalService;
use Modules\VisualStyle\Services\Ingredients\ApprovedDesignIngestionService;
use Modules\VisualStyle\Services\Ingredients\DesignIngredientQueryBuilder;
use Modules\VisualStyle\Services\Ingredients\PinterestBoardSyncService;
use Modules\VisualStyle\Services\Ingredients\PinterestPinSyncService;
use Modules\VisualStyle\Services\Ingredients\VisualIngredientAutoDescribeService;
use Modules\VisualStyle\Services\Ingredients\VisualIngredientDiscoveryService;
use Modules\VisualStyle\Services\Ingredients\VisualIngredientImageDownloader;
use Modules\VisualStyle\Services\Ingredients\VisualIngredientImportService;
use Modules\VisualStyle\Services\Ingredients\VisualIngredientMetadataService;
use Modules\VisualStyle\Services\Matching\VisualBriefSignalParser;
use Modules\VisualStyle\Services\Matching\VisualIngredientMatcherService;
use Modules\VisualStyle\Services\Matching\VisualStyleMatchScorer;
use Modules\VisualStyle\Services\Matching\VisualStyleMatchService;
use Modules\VisualStyle\Services\Mixing\VisualColorRoleResolver;
use Modules\VisualStyle\Services\Mixing\VisualStyleMixGuard;
use Modules\VisualStyle\Services\Mixing\VisualStyleMixLayerMerger;
use Modules\VisualStyle\Services\Mixing\VisualStyleMixResolverService;
use Modules\VisualStyle\Services\VisualReferenceService;
use Modules\VisualStyle\Services\VisualStyleAggregationService;
use Modules\VisualStyle\Services\VisualStyleCrudService;
use Modules\VisualStyle\Services\VisualStyleLabService;
use Modules\VisualStyle\Services\VisualStylePythonClient;
use Modules\VisualStyle\Services\VisualStyleSnapshotService;
use Modules\VisualStyle\Services\VisualStyleVersionService;
use Nwidart\Modules\Support\ModuleServiceProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service Provider khởi động của module VisualStyle (Tầng 2).
 * =====================================================================
 *
 * Giải mã ảnh thành DNA nhiếp ảnh 5 nhóm + góc chụp, cung cấp hồ sơ
 * phong cách cho AI Agent điều phối sinh ảnh và lưu thẳng vào Modules/Media.
 * Toàn bộ việc đăng ký sang các module khác được tách gọn vào thư mục
 * `Modules/VisualStyle/app/Register/` theo chuẩn `ModuleRegistrarContract`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(): đăng ký binding snapshot & lab service của module.
 * - boot()    : thực thi danh sách `$registrars` trong `app/Register/`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : cấu hình module từ module.json và protected $name/$nameLower.
 * - OUTPUT: Đăng ký provider, các lệnh Artisan gồm giải mã lại chất liệu, binding và registrar liên module.
 * =====================================================================
 */
class VisualStyleServiceProvider extends ModuleServiceProvider
{
    /**
     * Tên module PascalCase.
     */
    protected string $name = 'VisualStyle';

    /**
     * Tên alias chữ thường cho config/view (`visualstyle`).
     */
    protected string $nameLower = 'visualstyle';

    /**
     * Danh sách provider con của module.
     *
     * @var string[]
     */
    protected array $providers = [
        EventServiceProvider::class,
        RouteServiceProvider::class,
    ];

    /** @var list<class-string> */
    protected array $commands = [
        BackfillVisualStyleV2Command::class,
        EvaluateVisualColorIntentCommand::class,
        ReanalyzeVisualIngredientsCommand::class,
        RunVisualStyleBenchmarkCommand::class,
        SyncVisualIngredientVectorsCommand::class,
    ];

    /**
     * Danh sách các lớp đăng ký liên module trong `app/Register/`.
     *
     * @var array<int, class-string<ModuleRegistrarContract>>
     */
    protected array $registrars = [
        RegisterCore::class,
        RegisterMedia::class,
        RegisterTaskCenter::class,
        RegisterAiStudio::class,
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký binding nội bộ của module vào container.
     * =====================================================================
     * INPUT: không. OUTPUT: void.
     * SIDE EFFECT: đăng ký singleton VisualStyleSnapshotService & VisualStyleLabService.
     * =====================================================================
     */
    public function register(): void
    {
        parent::register();

        $this->mergeConfigFrom(__DIR__ . '/../../config/setting.php', 'settings_schemas.pinterest');

        $this->app->singleton(VisualStyleSnapshotService::class);
        $this->app->singleton(VisualStyleLabResultMapper::class);
        $this->app->singleton(VisualStyleLabService::class);
        $this->app->singleton(
            VisualStylePythonClient::class,
            fn ($app) => new VisualStylePythonClient($app->make(PythonEngineClientContract::class)),
        );
        $this->app->singleton(VisualContentScrubber::class);
        $this->app->singleton(VisualStyleEmbeddingTextBuilder::class);
        $this->app->singleton(
            VisualStyleEmbeddingService::class,
            fn ($app) => new VisualStyleEmbeddingService(
                textBuilder: $app->make(VisualStyleEmbeddingTextBuilder::class),
                embeddingGateway: $app->bound(CoreAiEmbeddingContract::class) ? $app->make(CoreAiEmbeddingContract::class) : null,
                pythonClient: $app->make(VisualStylePythonClient::class),
            ),
        );
        $this->app->singleton(
            VisualReferenceService::class,
            fn ($app) => new VisualReferenceService(
                pythonClient: $app->make(VisualStylePythonClient::class),
                embeddingService: $app->make(VisualStyleEmbeddingService::class),
            ),
        );
        $this->app->singleton(
            VisualStyleCrudService::class,
            fn ($app) => new VisualStyleCrudService(
                embeddingService: $app->make(VisualStyleEmbeddingService::class),
            ),
        );
        $this->app->singleton(VisualStyleAggregationService::class);
        $this->app->singleton(
            VisualStyleVersionService::class,
            fn ($app) => new VisualStyleVersionService(
                embeddingService: $app->make(VisualStyleEmbeddingService::class),
            ),
        );
        $this->app->singleton(VisualBriefSignalParser::class);
        $this->app->singleton(
            VisualStyleMatchScorer::class,
            fn ($app) => new VisualStyleMatchScorer(
                parser: $app->make(VisualBriefSignalParser::class),
                embeddingService: $app->make(VisualStyleEmbeddingService::class),
                textBuilder: $app->make(VisualStyleEmbeddingTextBuilder::class),
            ),
        );
        $this->app->singleton(
            VisualStyleMatchService::class,
            fn ($app) => new VisualStyleMatchService(
                parser: $app->make(VisualBriefSignalParser::class),
                scorer: $app->make(VisualStyleMatchScorer::class),
            ),
        );
        $this->app->singleton(VisualColorRoleResolver::class);
        $this->app->singleton(VisualStyleMixGuard::class);
        $this->app->singleton(VisualIngredientDnaBridge::class);
        $this->app->singleton(
            VisualStyleMixLayerMerger::class,
            fn ($app) => new VisualStyleMixLayerMerger(
                guard: $app->make(VisualStyleMixGuard::class),
                colorRoles: $app->make(VisualColorRoleResolver::class),
                bridge: $app->make(VisualIngredientDnaBridge::class),
            ),
        );
        $this->app->singleton(
            VisualStyleMixResolverService::class,
            fn ($app) => new VisualStyleMixResolverService(
                parser: $app->make(VisualBriefSignalParser::class),
                guard: $app->make(VisualStyleMixGuard::class),
                merger: $app->make(VisualStyleMixLayerMerger::class),
            ),
        );
        $this->app->singleton(
            VisualStylePilotDatasetService::class,
            fn ($app) => new VisualStylePilotDatasetService(
                parser: $app->make(VisualBriefSignalParser::class),
                embeddingService: $app->make(VisualStyleEmbeddingService::class),
            ),
        );
        $this->app->singleton(VisualStyleConstraintAuditor::class);
        $this->app->singleton(VisualMatchFeedbackService::class);
        $this->app->singleton(VisualStyleAutoSelectPolicyService::class);
        $this->app->singleton(VisualStyleVariantProposalService::class);
        $this->app->singleton(DesignIngredientQueryBuilder::class);
        $this->app->singleton(VisualIngredientAutoDescribeService::class);
        $this->app->singleton(VisualIngredientVectorSyncService::class);
        $this->app->singleton(VisualIngredientImageDownloader::class);
        $this->app->singleton(VisualIngredientImportService::class);
        $this->app->singleton(VisualIngredientDiscoveryService::class);
        $this->app->singleton(VisualIngredientMetadataService::class);
        $this->app->singleton(ApprovedDesignIngestionService::class);
        $this->app->singleton(PinterestV5OAuthClient::class);
        $this->app->singleton(PinterestV5ApiClient::class);
        $this->app->singleton(PinterestPinSyncService::class);
        $this->app->singleton(PinterestBoardSyncService::class);
        $this->app->singleton(VisualIngredientMatcherService::class);
        $this->app->singleton(VisualExplorationMatrixBuilder::class);
        $this->app->singleton(VisualExplorationPromptCompiler::class);
        $this->app->singleton(VisualExplorationPackService::class);
        $this->app->singleton(CustomerVisualTasteService::class);
        $this->app->singleton(VisualExplorationSelectionService::class);
        $this->app->singleton(
            VisualStyleBenchmarkService::class,
            fn ($app) => new VisualStyleBenchmarkService(
                datasetService: $app->make(VisualStylePilotDatasetService::class),
                parser: $app->make(VisualBriefSignalParser::class),
                matchService: $app->make(VisualStyleMatchService::class),
                mixService: $app->make(VisualStyleMixResolverService::class),
                embeddingService: $app->make(VisualStyleEmbeddingService::class),
                textBuilder: $app->make(VisualStyleEmbeddingTextBuilder::class),
                auditor: $app->make(VisualStyleConstraintAuditor::class),
            ),
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Boot module — chạy tuần tự các lớp đăng ký trong `app/Register/`.
     * =====================================================================
     * INPUT: không. OUTPUT: void.
     * SIDE EFFECT: đăng ký tích hợp sang Core, Taxonomy, Identity, Media,
     *              TaskCenter và AiAgentStudio.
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
