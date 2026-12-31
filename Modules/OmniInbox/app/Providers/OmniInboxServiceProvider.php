<?php

namespace Modules\OmniInbox\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Modules\Core\Contracts\ConversationCustomerResolverContract;
use Modules\Core\Contracts\ConversationMessengerContract;
use Modules\Core\Contracts\OwnerRoomMessengerContract;
use Modules\Customer\Contracts\CustomerInboxLinkContract;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\OmniInbox\Ai\Rules\AgentRuleAssembler;
use Modules\OmniInbox\Ai\Rules\BossDirectiveRule;
use Modules\OmniInbox\Ai\Rules\ContactExtractionRule;
use Modules\OmniInbox\Ai\Rules\ConversationClosureRule;
use Modules\OmniInbox\Ai\Rules\FirstReplyGreetingRule;
use Modules\OmniInbox\Ai\Rules\GroupChatBehaviorRule;
use Modules\OmniInbox\Ai\Rules\ReplyQuoteRule;
use Modules\OmniInbox\Ai\Rules\SalesPolicyRule;
use Modules\OmniInbox\Console\LinkCustomersCommand;
use Modules\OmniInbox\Console\RestoreZcaSessionsCommand;
use Modules\OmniInbox\Drivers\FacebookMessengerDriver;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\OmniInbox\Drivers\ZaloOaDriver;
use Modules\OmniInbox\Drivers\ZaloPersonalDriver;
use Modules\OmniInbox\Jobs\EnsureZcaSessionsJob;
use Modules\OmniInbox\Jobs\RefreshChannelTokensJob;
use Modules\OmniInbox\Register\RegisterAiStudio;
use Modules\OmniInbox\Register\RegisterAiWorkflow;
use Modules\OmniInbox\Register\RegisterCore;
use Modules\OmniInbox\Register\RegisterMedia;
use Modules\OmniInbox\Register\RegisterTaskCenter;
use Modules\OmniInbox\Services\ChannelTokenService;
use Modules\OmniInbox\Services\ConversationMessengerService;
use Modules\OmniInbox\Services\CustomerInboxLinkService;
use Modules\OmniInbox\Services\Executive\OwnerRoomMessengerService;
use Modules\OmniInbox\Services\InboundMessageIngestService;
use Modules\OmniInbox\Services\InboxConversationCustomerResolver;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Nwidart\Modules\Support\ModuleServiceProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service Provider khởi động module OmniInbox (Tầng 3).
 * =====================================================================
 *
 * Đăng ký các singleton lõi (`InboxDriverManager`, `OmniInboxConfigService`,
 * `ChannelTokenService`, `InboundMessageIngestService`), kích hoạt driver
 * `FacebookMessengerDriver`, nạp sub-providers (`EventServiceProvider`,
 * `RouteServiceProvider`) và chạy bộ registrars (`RegisterCore`, `RegisterAiStudio`,
 * `RegisterTaskCenter`) khi `boot()`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(): đăng ký các singleton dịch vụ và `InboxDriverManager`.
 * - boot(): khởi chạy các registrar tích hợp Core/AiAgentStudio/TaskCenter.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Laravel Application container và danh sách `$registrars`.
 * - OUTPUT: Binding dịch vụ & đăng ký tích hợp liên module hoàn chỉnh.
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

    /** @var list<class-string> */
    protected array $commands = [
        RestoreZcaSessionsCommand::class,
        LinkCustomersCommand::class,
    ];

    /** @var array<int, class-string<ModuleRegistrarContract>> */
    protected array $registrars = [
        RegisterCore::class,
        RegisterAiStudio::class,
        RegisterAiWorkflow::class,
        RegisterMedia::class,
        RegisterTaskCenter::class,
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký các singleton dịch vụ cốt lõi của OmniInbox vào container.
     * =====================================================================
     *
     * INPUT:
     * - Không có.
     *
     * OUTPUT:
     * - void.
     *
     * SIDE EFFECT:
     * - Bind singleton `InboxDriverManager` (đã nạp `FacebookMessengerDriver`),
     *   `OmniInboxConfigService`, `ChannelTokenService`, `InboundMessageIngestService`,
     *   `ConversationCustomerResolverContract`, `ConversationMessengerContract`
     *   và `OwnerRoomMessengerContract`.
     * =====================================================================
     */
    public function register(): void
    {
        parent::register();

        $this->app->singleton(InboxDriverManager::class, function ($app): InboxDriverManager {
            $manager = new InboxDriverManager();
            $manager->register($app->make(FacebookMessengerDriver::class));
            $manager->register($app->make(ZaloOaDriver::class));
            $manager->register($app->make(ZaloPersonalDriver::class));

            return $manager;
        });

        $this->app->singleton(\Modules\OmniInbox\Services\OmniInboxConfigService::class);
        $this->app->singleton(ChannelTokenService::class);
        $this->app->singleton(InboundMessageIngestService::class);
        $this->app->singleton(ConversationCustomerResolverContract::class, InboxConversationCustomerResolver::class);
        $this->app->singleton(ConversationMessengerContract::class, ConversationMessengerService::class);
        $this->app->singleton(OwnerRoomMessengerContract::class, OwnerRoomMessengerService::class);
        if (interface_exists(CustomerInboxLinkContract::class)) {
            $this->app->singleton(CustomerInboxLinkContract::class, CustomerInboxLinkService::class);
        }

        $this->app->singleton(AgentRuleAssembler::class, function ($app): AgentRuleAssembler {
            return new AgentRuleAssembler([
                $app->make(BossDirectiveRule::class),
                $app->make(SalesPolicyRule::class),
                $app->make(FirstReplyGreetingRule::class),
                $app->make(ReplyQuoteRule::class),
                $app->make(GroupChatBehaviorRule::class),
                $app->make(ConversationClosureRule::class),
                $app->make(ContactExtractionRule::class),
            ]);
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi động module và chạy toàn bộ `ModuleRegistrarContract`.
     * =====================================================================
     *
     * INPUT:
     * - Không có.
     *
     * OUTPUT:
     * - void.
     *
     * SIDE EFFECT:
     * - Gọi lần lượt `RegisterCore`, `RegisterAiStudio`, `RegisterTaskCenter`.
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
     * =====================================================================
     * CHỨC NĂNG: Đăng ký lịch chạy tự động (Scheduler) cho module OmniInbox.
     * =====================================================================
     *
     * INPUT:
     * - $schedule: Illuminate\Console\Scheduling\Schedule.
     *
     * OUTPUT:
     * - void.
     *
     * SIDE EFFECT:
     * - Chạy `RefreshChannelTokensJob` mỗi giờ để gia hạn token Zalo OA (25h) trước khi hết hạn.
     * =====================================================================
     */
    protected function configureSchedules(Schedule $schedule): void
    {
        $schedule->job(RefreshChannelTokensJob::class)
            ->hourly()
            ->withoutOverlapping();

        $schedule->job(EnsureZcaSessionsJob::class)
            ->everyMinute()
            ->withoutOverlapping();
    }
}
