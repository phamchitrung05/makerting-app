<?php

namespace Modules\CoreAi\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Modules\CoreAi\Contracts\CoreAiEmbeddingContract;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\Contracts\CoreAiWebSearchContract;
use Modules\CoreAi\Drivers\AnthropicCompatibleDriver;
use Modules\CoreAi\Drivers\AnthropicDriver;
use Modules\CoreAi\Drivers\GeminiDriver;
use Modules\CoreAi\Drivers\OpenAiCompatibleDriver;
use Modules\CoreAi\Drivers\OpenAiDriver;
use Modules\CoreAi\Drivers\Search\SerperSearchDriver;
use Modules\CoreAi\Drivers\XpikiDriver;
use Modules\CoreAi\Models\AiProvider;
use Modules\CoreAi\Registries\AiDriverRegistry;
use Modules\CoreAi\Services\AiProviderClient;
use Modules\CoreAi\Services\CoreAiGateway;
use Modules\CoreAi\Services\ModelResolver;
use Modules\CoreAi\Settings\AiSettings;
use Modules\Identity\Registries\PermissionRegistry;
use Modules\Settings\Registries\SettingsRegistry;
use Nwidart\Modules\Support\ModuleServiceProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service Provider khởi động của module CoreAi (Tầng 1).
 * =====================================================================
 *
 * Trạm điều phối AI duy nhất (Text/Structured/Vision/Image/Audio), quản lý Providers/Models và AiRun.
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
class CoreAiServiceProvider extends ModuleServiceProvider
{
    /**
     * The name of the module.
     */
    protected string $name = 'CoreAi';

    /**
     * The lowercase version of the module name.
     */
    protected string $nameLower = 'coreai';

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
     * =====================================================================
     * CHỨC NĂNG: Đăng ký binding container của module.
     * =====================================================================
     * INPUT: không. OUTPUT: void.
     * SIDE EFFECT: singleton AiDriverRegistry + AiProviderClient.
     * =====================================================================
     */
    public function register(): void
    {
        parent::register();

        $this->app->singleton(AiDriverRegistry::class, fn () => new AiDriverRegistry());
        $this->app->singleton(AiProviderClient::class, fn () => new AiProviderClient());
        $this->app->singleton(ModelResolver::class, fn () => new ModelResolver());
        $this->app->singleton(\Modules\CoreAi\Services\LaravelAiTelemetryContext::class, fn () => new \Modules\CoreAi\Services\LaravelAiTelemetryContext());
        $this->app->singleton(
            \Modules\CoreAi\Services\LaravelAiProviderBridge::class,
            fn ($app) => new \Modules\CoreAi\Services\LaravelAiProviderBridge(
                $app->make(ModelResolver::class),
                $app->make(AiProviderClient::class),
                $app->make(\Modules\CoreAi\Services\LaravelAiTelemetryContext::class),
            )
        );

        // Cổng gọi AI duy nhất — mọi module nghiệp vụ inject contract này.
        $this->app->singleton(
            CoreAiGatewayContract::class,
            fn ($app) => new CoreAiGateway(
                $app->make(ModelResolver::class),
                $app->make(AiDriverRegistry::class),
            )
        );
        $this->app->alias(CoreAiGatewayContract::class, CoreAiGateway::class);
        $this->app->singleton(
            CoreAiEmbeddingContract::class,
            fn ($app) => $app->make(CoreAiGateway::class),
        );

        // Cổng tìm kiếm Web, Hình ảnh & Google Lens dùng chung (Tầng 1).
        $this->app->singleton(SerperSearchDriver::class, fn () => new SerperSearchDriver());
        $this->app->singleton(
            CoreAiWebSearchContract::class,
            fn ($app) => $app->make(SerperSearchDriver::class),
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Boot module — đăng ký driver + quyền coreai.
     * =====================================================================
     * INPUT: không. OUTPUT: void.
     * SIDE EFFECT:
     * - AiDriverRegistry nhận 5 driver nền (openai, anthropic, gemini,
     *   openai-compatible, anthropic-compatible). ElevenLabs chưa đăng ký
     *   (P4-03) — resolve sẽ ném unsupported cho đến khi có driver.
     * - SettingsRegistry nhận AiSettings (group 'ai') — mô hình mặc định
     *   theo loại tác vụ + ngôn ngữ nội dung.
     * - PermissionRegistry thêm 'coreai.view'/'coreai.manage'/'coreai.execute'
     *   và 'settings.ai.view'/'settings.ai.manage' cho nhóm cài đặt AI.
     * =====================================================================
     */
    public function boot(): void
    {
        parent::boot();

        /** @var AiDriverRegistry $drivers */
        $drivers = $this->app->make(AiDriverRegistry::class);
        $drivers->register(AiProvider::DRIVER_OPENAI, OpenAiDriver::class);
        $drivers->register(AiProvider::DRIVER_ANTHROPIC, AnthropicDriver::class);
        $drivers->register(AiProvider::DRIVER_GEMINI, GeminiDriver::class);
        $drivers->register(AiProvider::DRIVER_OPENAI_COMPATIBLE, OpenAiCompatibleDriver::class);
        $drivers->register(AiProvider::DRIVER_ANTHROPIC_COMPATIBLE, AnthropicCompatibleDriver::class);
        $drivers->register(AiProvider::DRIVER_XPIKI, XpikiDriver::class);

        // Nhóm cài đặt 'ai' — trang Settings › AI & Mô hình đọc/ghi qua
        // endpoint chung /api/v1/admin/settings/ai (không cần route riêng).
        /** @var SettingsRegistry $settings */
        $settings = $this->app->make(SettingsRegistry::class);
        $settings->register(AiSettings::class);

        /** @var PermissionRegistry $permissions */
        $permissions = $this->app->make(PermissionRegistry::class);
        $permissions->registerModule('coreai', [
            'label' => 'Quản lý AI',
            'permissions' => [
                'coreai.view' => 'Xem cấu hình AI providers/models/runs',
                'coreai.manage' => 'Thêm/sửa/xóa AI providers/models',
                'coreai.execute' => 'Chạy tác vụ AI (sinh nội dung/ảnh/audio)',
                'settings.ai.view' => 'Xem cài đặt mặc định AI',
                'settings.ai.manage' => 'Sửa cài đặt mặc định AI',
            ],
        ]);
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
