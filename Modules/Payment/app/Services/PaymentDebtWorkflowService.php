<?php

namespace Modules\Payment\Services;

use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Models\Order;
use Modules\Payment\Register\RegisterAiWorkflow;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ tổng hợp công nợ từ đơn hàng/thanh toán và kích
 * hoạt các quy trình `AiWorkflow` báo cáo công nợ cho Chủ shop (Task W10).
 * =====================================================================
 */
class PaymentDebtWorkflowService
{
    /**
     * Tổng hợp nhanh bức tranh công nợ các đơn hàng đã hoàn thành nhưng chưa thu đủ.
     *
     * @return array<string, mixed>
     */
    public function buildDebtSummary(int $topLimit = 20): array
    {
        $unpaidOrders = Order::query()
            ->with('customer:id,name,phone,brand_name')
            ->where('status', OrderStatus::Completed->value)
            ->where('payment_status', '!=', OrderPaymentStatus::Paid->value)
            ->whereRaw('total_amount > paid_amount')
            ->orderByDesc('total_amount')
            ->get();

        $totalUnpaidAmount = 0.0;
        $items = [];

        foreach ($unpaidOrders as $order) {
            $unpaid = max(0.0, (float) $order->total_amount - (float) $order->paid_amount);
            $totalUnpaidAmount += $unpaid;

            if (count($items) < $topLimit) {
                $items[] = [
                    'order_id'       => (int) $order->id,
                    'order_code'     => (string) $order->order_code,
                    'customer_name'  => $order->customer?->name ?? 'Khách lẻ',
                    'customer_phone' => $order->customer?->phone,
                    'total_amount'   => (float) $order->total_amount,
                    'paid_amount'    => (float) $order->paid_amount,
                    'unpaid_amount'  => $unpaid,
                    'completed_at'   => $order->completed_at?->toIso8601String(),
                ];
            }
        }

        return [
            'total_unpaid_orders' => $unpaidOrders->count(),
            'total_unpaid_amount' => round($totalUnpaidAmount, 2),
            'top_debtors'         => $items,
            'generated_at'        => now()->toIso8601String(),
        ];
    }

    /**
     * Kích hoạt các quy trình `payment.debt_report_scheduled` kèm snapshot công nợ mới nhất.
     *
     * @return array{debt_summary: array<string, mixed>, dispatched: int, runs: list<array<string, mixed>>}
     */
    public function dispatchDebtSummaryReport(?int $userId = null): array
    {
        $summary = $this->buildDebtSummary();

        if (! app()->bound(WorkflowDispatcherContract::class)) {
            return ['debt_summary' => $summary, 'dispatched' => 0, 'runs' => []];
        }

        $message = sprintf(
            'Tổng hợp công nợ ngày %s: có %d đơn hoàn thành chưa thu đủ với tổng dư nợ %sđ.',
            now()->format('d/m/Y'),
            $summary['total_unpaid_orders'],
            number_format((float) $summary['total_unpaid_amount'], 0, ',', '.'),
        );

        /** @var WorkflowDispatcherContract $dispatcher */
        $dispatcher = app(WorkflowDispatcherContract::class);
        $runs = $dispatcher->dispatchByTrigger(
            triggerType: RegisterAiWorkflow::TRIGGER_DEBT_REPORT_SCHEDULED,
            correlationType: 'payment_debt_report',
            correlationId: (int) now()->format('Ymd'),
            payload: ['debt_summary' => $summary],
            messageText: $message,
            userId: $userId,
            skipIfActiveRun: true,
        );

        return [
            'debt_summary' => $summary,
            'dispatched'   => count($runs),
            'runs'         => $runs,
        ];
    }
}
