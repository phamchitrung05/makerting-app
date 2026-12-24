<?php

namespace Modules\Payment\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\PaymentReadContract;
use Modules\Order\Contracts\OrderPaymentWorkflowContract;
use Modules\Order\Contracts\PaymentLedgerGuardContract;
use Modules\Customer\Services\CustomerDeletionRegistry;
use Modules\Payment\Console\DispatchDebtWorkflowReportCommand;
use Modules\Payment\Models\Payment;
use Modules\Payment\Register\RegisterAiStudio;
use Modules\Payment\Register\RegisterAiWorkflow;
use Modules\Payment\Register\RegisterCore;
use Modules\Payment\Register\RegisterMedia;
use Modules\Payment\Services\PaymentDebtWorkflowService;
use Modules\Payment\Services\PaymentGuardService;
use Modules\Payment\Services\PaymentLookupService;
use Modules\Payment\Services\PaymentOrderWorkflowService;
use Modules\Payment\Services\PaymentReadService;
use Modules\Payment\Services\PaymentService;
use Modules\Payment\Services\PaymentSyncService;
use Nwidart\Modules\Support\ModuleServiceProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service Provider khởi động chính của module Payment.
 * =====================================================================
 *
 * Đăng ký singleton `PaymentSyncService`, `PaymentService`, bind contract
 * `PaymentLedgerGuardContract` cho `OrderService` và chạy các registrar
 * (`RegisterCore`, `RegisterMedia`) đăng ký quyền & media slot.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(): đăng ký services và bind `PaymentLedgerGuardContract`.
 * - boot(): chạy `$registrars` để đăng ký quyền `payment.*` và slot `payment.receipts`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Service Container của Laravel.
 * - OUTPUT: Module Payment sẵn sàng phục vụ API Admin & đồng bộ `Order`.
 * =====================================================================
 */
class PaymentServiceProvider extends ModuleServiceProvider
{
    /** Tên module PascalCase. */
    protected string $name = 'Payment';

    /** Tên alias chữ thường (`payment`). */
    protected string $nameLower = 'payment';

    /**
     * @var string[]
     */
    protected array $providers = [
        RouteServiceProvider::class,
    ];

    /**
     * @var list<class-string>
     */
    protected array $commands = [
        DispatchDebtWorkflowReportCommand::class,
    ];

    /**
     * @var array<int, class-string<ModuleRegistrarContract>>
     */
    protected array $registrars = [
        RegisterCore::class,
        RegisterMedia::class,
        RegisterAiStudio::class,
        RegisterAiWorkflow::class,
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký `PaymentSyncService`, `PaymentService` và bind `PaymentLedgerGuardContract`.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Bind singleton trong Container.
     * =====================================================================
     */
    public function register(): void
    {
        parent::register();

        $this->app->singleton(PaymentGuardService::class);
        $this->app->singleton(PaymentLookupService::class);
        $this->app->singleton(PaymentReadService::class);
        $this->app->singleton(PaymentReadContract::class, PaymentReadService::class);
        $this->app->singleton(PaymentSyncService::class);
        $this->app->singleton(PaymentService::class);
        $this->app->singleton(PaymentOrderWorkflowService::class);
        $this->app->singleton(PaymentDebtWorkflowService::class);

        if (interface_exists(PaymentLedgerGuardContract::class)) {
            $this->app->singleton(PaymentLedgerGuardContract::class, PaymentSyncService::class);
        }

        if (interface_exists(OrderPaymentWorkflowContract::class)) {
            $this->app->singleton(OrderPaymentWorkflowContract::class, PaymentOrderWorkflowService::class);
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Boot module và kích hoạt các Registrar quyền + media slot.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Đăng ký quyền `payment.*` vào `PermissionRegistry` và slot `payment.receipts`.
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

        if (class_exists(CustomerDeletionRegistry::class) && $this->app->bound(CustomerDeletionRegistry::class)) {
            $this->app->make(CustomerDeletionRegistry::class)->registerPurgeHandler(
                'payment',
                static function (int $customerId, array $orderIds): int {
                    $payments = Payment::query()
                        ->where(static function ($query) use ($customerId, $orderIds): void {
                            $query->where('customer_id', $customerId);
                            if ($orderIds !== []) {
                                $query->orWhereIn('order_id', $orderIds);
                            }
                        })
                        ->get(['id']);

                    foreach ($payments as $payment) {
                        $payment->delete();
                    }

                    return $payments->count();
                },
            );
        }
    }

    protected function configureSchedules(Schedule $schedule): void
    {
        $schedule->command('payment:dispatch-debt-workflow-report')
            ->dailyAt('08:30')
            ->withoutOverlapping();
    }
}
