<?php

namespace Modules\Media\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Media\Console\Commands\CleanupAiPreviewsCommand;
use Modules\Media\Console\Commands\SyncMediaToGoogleDriveCommand;
use Modules\Media\Contracts\MediaUsageServiceContract;
use Modules\Media\Register\RegisterAiStudio;
use Modules\Media\Register\RegisterCore;
use Modules\Media\Register\RegisterMediaSlots;
use Modules\Media\Registries\MediaSlotRegistry;
use Modules\Media\Services\GoogleDriveStorageService;
use Modules\Media\Services\GoogleDriveSyncStore;
use Modules\Media\Services\MediaUsageService;
use Nwidart\Modules\Support\ModuleServiceProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service Provider khởi động của module Media (Tầng 1).
 * =====================================================================
 *
 * Quản lý media 2 lớp: metadata MediaAsset + file vật lý Spatie MediaLibrary
 * (collection 'library'). Cung cấp MediaSlotRegistry cho các module đăng ký
 * slot media + HasMediaSlots/HasThumbnail/HasGallery/HasVideoAsset traits.
 *
 * - register(): singleton MediaSlotRegistry.
 * - boot()    : đăng ký slot nền + nhóm quyền 'media' vào PermissionRegistry.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(): binding container.
 * - boot()    : seed registry + permission + slot mặc định.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : cấu hình module từ module.json.
 * - OUTPUT: binding + registry đã nạp slot nền + quyền.
 * =====================================================================
 */
class MediaServiceProvider extends ModuleServiceProvider
{
    /** The name of the module. */
    protected string $name = 'Media';

    /** The lowercase version of the module name. */
    protected string $nameLower = 'media';

    /**
     * Provider classes to register.
     *
     * @var string[]
     */
    protected array $commands = [
        CleanupAiPreviewsCommand::class,
        SyncMediaToGoogleDriveCommand::class,
    ];

    protected array $providers = [
        EventServiceProvider::class,
        RouteServiceProvider::class,
    ];

    /**
     * Các lớp đăng ký liên module chạy theo thứ tự trong boot().
     *
     * @var array<int, class-string<ModuleRegistrarContract>>
     */
    protected array $registrars = [
        RegisterMediaSlots::class,
        RegisterCore::class,
        RegisterAiStudio::class,
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký binding container của module
     * =====================================================================
     * INPUT: không. OUTPUT: void.
     * SIDE EFFECT: singleton MediaSlotRegistry.
     * =====================================================================
     */
    public function register(): void
    {
        parent::register();

        $this->mergeConfigFrom(__DIR__ . '/../../config/setting.php', 'settings_schemas.storage');

        $this->app->singleton(MediaSlotRegistry::class, fn () => new MediaSlotRegistry());
        $this->app->singleton(GoogleDriveStorageService::class);
        $this->app->singleton(GoogleDriveSyncStore::class);

        $this->app->singleton(
            MediaUsageServiceContract::class,
            fn ($app) => new MediaUsageService($app->make(MediaSlotRegistry::class)),
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Boot module — chạy tuần tự các lớp đăng ký trong `app/Register/`.
     * =====================================================================
     * INPUT: không. OUTPUT: void.
     * SIDE EFFECT:
     * - RegisterMediaSlots : nạp các slot mặc định vào MediaSlotRegistry.
     * - RegisterCore       : đăng ký Settings classes + quyền module 'media'.
     * - RegisterAiStudio   : đăng ký MediaQueryEntity (`studio.query_data`) & GenerateDirectAiImageTool.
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

    /**
     * Đăng ký lịch chạy định kỳ cho module Media:
     * - dọn file tạm AI preview quá TTL (mỗi giờ)
     * - đồng bộ tệp Media sang Google Drive & giải phóng local storage (mỗi 15 phút khi bật).
     */
    protected function configureSchedules(Schedule $schedule): void
    {
        $schedule->command('media:cleanup-ai-previews')
            ->hourly()
            ->withoutOverlapping();

        $schedule->command('media:sync-google-drive')
            ->everyFifteenMinutes()
            ->withoutOverlapping()
            ->runInBackground();
    }
}
