<?php

namespace Modules\VisualStyle\Providers;

use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\PythonEngineClientContract;
use Modules\VisualStyle\Console\Commands\BackfillVisualStyleV2Command;
use Modules\VisualStyle\Register\RegisterAiStudio;
use Modules\VisualStyle\Register\RegisterCore;
use Modules\VisualStyle\Register\RegisterMedia;
use Modules\VisualStyle\Register\RegisterTaskCenter;
use Modules\VisualStyle\Services\VisualReferenceService;
use Modules\VisualStyle\Services\VisualStyleAggregationService;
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
 * - OUTPUT: đăng ký providers con + binding + chạy các registrar liên module.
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

        $this->app->singleton(VisualStyleSnapshotService::class);
        $this->app->singleton(VisualStyleLabService::class);
        $this->app->singleton(
            VisualStylePythonClient::class,
            fn ($app) => new VisualStylePythonClient($app->make(PythonEngineClientContract::class)),
        );
        $this->app->singleton(VisualReferenceService::class);
        $this->app->singleton(VisualStyleAggregationService::class);
        $this->app->singleton(VisualStyleVersionService::class);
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
