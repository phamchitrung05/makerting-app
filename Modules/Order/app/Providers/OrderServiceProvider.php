<?php

namespace Modules\Order\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Modules\Core\Contracts\ConversationOrderSummaryContract;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Customer\Contracts\CustomerOrderSummaryContract;
use Modules\Customer\Models\Customer;
use Modules\Order\Console\PrepareOrderCustomerNoticesCommand;
use Modules\Order\Console\ScanOrderWorkflowTriggersCommand;
use Modules\Order\Console\SendOrderDebtAlertCommand;
use Modules\Order\Models\Order;
use Modules\Order\Register\RegisterAiStudio;
use Modules\Order\Register\RegisterAiWorkflow;
use Modules\Order\Register\RegisterCore;
use Modules\Order\Register\RegisterMedia;
use Modules\Order\Services\ConversationOrderSummaryService;
use Modules\Order\Services\OrderCustomerSummaryService;
use Modules\Order\Services\OrderService;
use Modules\Order\Services\OrderWorkflowTriggerService;
use Nwidart\Modules\Support\ModuleServiceProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service Provider khởi động của module Order.
 * =====================================================================
 */
class OrderServiceProvider extends ModuleServiceProvider
{
    /** Tên module PascalCase. */
    protected string $name = 'Order';

    /** Tên alias chữ thường (`order`). */
    protected string $nameLower = 'order';

    /**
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
        ScanOrderWorkflowTriggersCommand::class,
        PrepareOrderCustomerNoticesCommand::class,
        SendOrderDebtAlertCommand::class,
    ];

    /**
     * @var array<int, class-string<ModuleRegistrarContract>>
     */
    protected array $registrars = [
        RegisterCore::class,
        RegisterAiStudio::class,
        RegisterAiWorkflow::class,
        RegisterMedia::class,
    ];

    public function register(): void
    {
        parent::register();

        $this->mergeConfigFrom(__DIR__ . '/../../config/setting.php', 'settings_schemas.order_notices');

        $this->app->singleton(OrderService::class);
        $this->app->singleton(OrderWorkflowTriggerService::class);
        $this->app->singleton(CustomerOrderSummaryContract::class, OrderCustomerSummaryService::class);
        $this->app->singleton(ConversationOrderSummaryContract::class, ConversationOrderSummaryService::class);
    }

    public function boot(): void
    {
        parent::boot();

        Customer::resolveRelationUsing('orders', static function (Customer $customer) {
            return $customer->hasMany(Order::class, 'customer_id')->latest('id');
        });

        foreach ($this->registrars as $registrarClass) {
            /** @var ModuleRegistrarContract $registrar */
            $registrar = new $registrarClass();
            $registrar->register($this->app);
        }
    }

    /**
     * CHỨC NĂNG: Khai báo lịch chạy định kỳ cho các lệnh nền của module Order.
     * INPUT: Schedule $schedule. OUTPUT: void.
     */
    protected function configureSchedules(Schedule $schedule): void
    {
        $schedule->command('order:scan-workflow-triggers')
            ->hourly()
            ->withoutOverlapping();

        $schedule->command('order:prepare-customer-notices')
            ->everyMinute()
            ->withoutOverlapping();

        $schedule->command('order:send-debt-alert')
            ->dailyAt('10:00')
            ->timezone('Asia/Ho_Chi_Minh')
            ->withoutOverlapping();
    }
}
