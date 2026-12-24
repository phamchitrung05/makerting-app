<?php

namespace Modules\Order\Services;

use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Models\Order;
use Modules\Order\Register\RegisterAiWorkflow;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ quét định kỳ các đơn nháp quá hạn xác nhận
 * (`order.draft_unconfirmed_after_xh`) và đơn hoàn thành còn công nợ
 * (`order.completed_unpaid`) để kích hoạt `AiWorkflow` qua Core Contract.
 * =====================================================================
 */
class OrderWorkflowTriggerService
{
    /**
     * Quét các đơn hàng `status = draft` tạo quá `$hoursThreshold` giờ chưa xác nhận.
     *
     * @return array{scanned: int, dispatched: int, runs: list<array<string, mixed>>}
     */
    public function scanDraftUnconfirmedOrders(int $hoursThreshold = 24, int $limit = 50, ?int $userId = null): array
    {
        if (! app()->bound(WorkflowDispatcherContract::class)) {
            return ['scanned' => 0, 'dispatched' => 0, 'runs' => []];
        }

        $hours = max(1, $hoursThreshold);
        $cutoff = now()->subHours($hours);

        $orders = Order::query()
            ->with('customer:id,name,phone,brand_name')
            ->where('status', OrderStatus::Draft->value)
            ->where('created_at', '<=', $cutoff)
            ->orderBy('created_at')
            ->limit(max(1, min(200, $limit)))
            ->get();

        /** @var WorkflowDispatcherContract $dispatcher */
        $dispatcher = app(WorkflowDispatcherContract::class);
        $dispatchedRuns = [];

        foreach ($orders as $order) {
            $hoursElapsed = (int) $order->created_at?->diffInHours(now());
            $orderPayload = $this->formatOrderPayload($order, $hoursElapsed);
            $customerName = $orderPayload['customer_name'] ?: 'Khách hàng';
            $message = sprintf(
                'Đơn nháp %s của %s (tổng %sđ) đã tạo %d giờ nhưng chưa xác nhận.',
                $order->order_code,
                $customerName,
                number_format((float) $order->total_amount, 0, ',', '.'),
                $hoursElapsed,
            );

            $runs = $dispatcher->dispatchByTrigger(
                triggerType: RegisterAiWorkflow::TRIGGER_DRAFT_UNCONFIRMED,
                correlationType: 'order_draft',
                correlationId: (int) $order->id,
                payload: [
                    'order'         => $orderPayload,
                    'hours_elapsed' => $hoursElapsed,
                    'contact'       => [
                        'name'  => $orderPayload['customer_name'],
                        'phone' => $orderPayload['customer_phone'],
                    ],
                ],
                messageText: $message,
                userId: $userId,
                skipIfActiveRun: true,
            );

            foreach ($runs as $runSummary) {
                $dispatchedRuns[] = $runSummary;
            }
        }

        return [
            'scanned'    => $orders->count(),
            'dispatched' => count($dispatchedRuns),
            'runs'       => $dispatchedRuns,
        ];
    }

    /**
     * Quét các đơn hàng `status = completed` nhưng vẫn còn công nợ (`total_amount > paid_amount`).
     *
     * @return array{scanned: int, dispatched: int, runs: list<array<string, mixed>>}
     */
    public function scanCompletedUnpaidOrders(float $minUnpaidAmount = 1, int $limit = 50, ?int $userId = null): array
    {
        if (! app()->bound(WorkflowDispatcherContract::class)) {
            return ['scanned' => 0, 'dispatched' => 0, 'runs' => []];
        }

        $orders = Order::query()
            ->with('customer:id,name,phone,brand_name')
            ->where('status', OrderStatus::Completed->value)
            ->where('payment_status', '!=', OrderPaymentStatus::Paid->value)
            ->whereRaw('total_amount > paid_amount')
            ->orderBy('completed_at')
            ->limit(max(1, min(200, $limit)))
            ->get();

        /** @var WorkflowDispatcherContract $dispatcher */
        $dispatcher = app(WorkflowDispatcherContract::class);
        $dispatchedRuns = [];

        foreach ($orders as $order) {
            $unpaid = max(0.0, (float) $order->total_amount - (float) $order->paid_amount);
            if ($unpaid < $minUnpaidAmount) {
                continue;
            }

            $orderPayload = $this->formatOrderPayload($order);
            $customerName = $orderPayload['customer_name'] ?: 'Khách hàng';
            $message = sprintf(
                'Đơn hàng %s của %s đã hoàn thành nhưng còn công nợ %sđ (đã thu %sđ / tổng %sđ).',
                $order->order_code,
                $customerName,
                number_format($unpaid, 0, ',', '.'),
                number_format((float) $order->paid_amount, 0, ',', '.'),
                number_format((float) $order->total_amount, 0, ',', '.'),
            );

            $runs = $dispatcher->dispatchByTrigger(
                triggerType: RegisterAiWorkflow::TRIGGER_COMPLETED_UNPAID,
                correlationType: 'order_unpaid',
                correlationId: (int) $order->id,
                payload: [
                    'order'   => $orderPayload,
                    'contact' => [
                        'name'  => $orderPayload['customer_name'],
                        'phone' => $orderPayload['customer_phone'],
                    ],
                ],
                messageText: $message,
                userId: $userId,
                skipIfActiveRun: true,
            );

            foreach ($runs as $runSummary) {
                $dispatchedRuns[] = $runSummary;
            }
        }

        return [
            'scanned'    => $orders->count(),
            'dispatched' => count($dispatchedRuns),
            'runs'       => $dispatchedRuns,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatOrderPayload(Order $order, ?int $hoursElapsed = null): array
    {
        $unpaid = max(0.0, (float) $order->total_amount - (float) $order->paid_amount);

        return [
            'id'              => (int) $order->id,
            'order_code'      => (string) $order->order_code,
            'status'          => (string) $order->status,
            'payment_status'  => (string) $order->payment_status,
            'customer_id'     => $order->customer_id ? (int) $order->customer_id : null,
            'customer_name'   => $order->customer?->name,
            'customer_phone'  => $order->customer?->phone,
            'brand_name'      => $order->customer?->brand_name,
            'conversation_id' => $order->conversation_id ? (int) $order->conversation_id : null,
            'total_amount'    => (float) $order->total_amount,
            'paid_amount'     => (float) $order->paid_amount,
            'unpaid_amount'   => $unpaid,
            'hours_elapsed'   => $hoursElapsed,
            'completed_at'    => $order->completed_at?->toIso8601String(),
            'created_at'      => $order->created_at?->toIso8601String(),
        ];
    }
}
