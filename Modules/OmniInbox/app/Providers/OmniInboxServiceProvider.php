<?php

namespace Modules\OmniInbox\Providers;

use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\OmniInbox\Drivers\FacebookMessengerDriver;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\OmniInbox\Register\RegisterAiStudio;
use Modules\OmniInbox\Register\RegisterCore;
use Modules\OmniInbox\Register\RegisterTaskCenter;
use Modules\OmniInbox\Services\ChannelTokenService;
use Modules\OmniInbox\Services\InboundMessageIngestService;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Nwidart\Modules\Support\ModuleServiceProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service Provider khởi động module OmniInbox (Tầng 3).
 * =====================================================================
 */
class OmniInboxServiceProvider extends ModuleServiceProvider
{
    protected string $name = 'OmniInbox';

    protected string $nameLower = 'omniinbox';

    protected array $providers = [
        EventServiceProvider::class,
        RouteServiceProvider::class,
    ];

    /** @var array<int, class-string<ModuleRegistrarContract>> */
    protected array $registrars = [
        RegisterCore::class,
        RegisterAiStudio::class,
        RegisterTaskCenter::class,
    ];

    public function register(): void
    {
        parent::register();

        $this->app->singleton(InboxDriverManager::class, function ($app): InboxDriverManager {
            $manager = new InboxDriverManager();
            $manager->register($app->make(FacebookMessengerDriver::class));

            return $manager;
        });

        $this->app->singleton(\Modules\OmniInbox\Services\OmniInboxConfigService::class);
        $this->app->singleton(ChannelTokenService::class);
        $this->app->singleton(InboundMessageIngestService::class);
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
}
