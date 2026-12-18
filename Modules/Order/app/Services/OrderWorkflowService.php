<?php

namespace Modules\Order\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Order\Contracts\OrderDeliveryWorkflowContract;
use Modules\Order\Contracts\OrderPaymentWorkflowContract;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Enums\OrderType;
use Modules\Order\Models\Order;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service xử lý tác vụ thu tiền toàn bộ & xác nhận giao hàng từ Phiếu trạng thái đơn.
 * =====================================================================
 *
 * Giao tiếp hoàn toàn 1 chiều tới `Payment` qua `OrderPaymentWorkflowContract` và tới
 * `Shipping` qua `OrderDeliveryWorkflowContract`, bảo đảm `Order` (Tầng 2) không
 * phụ thuộc trực tiếp vào Service hay Model của Tầng 3.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - collectFullPayment(Order $order, ?string $paymentMethod, ?int $userId): thu hết phần còn lại.
 * - confirmDelivery(Order $order, ?int $userId): xác nhận đã giao cho đơn lấy 1 lần.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Instance `Order` đã hoàn thành sản xuất, phương thức thanh toán và user ID.
 * - OUTPUT: Instance `Order` đã refresh đủ `detailRelations()`.
 * =====================================================================
 */
class OrderWorkflowService
{
    public function __construct(
        private readonly OrderService $orderService,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Xác nhận thu toàn bộ số tiền còn lại của đơn đã `Hoàn thành`.
     * =====================================================================
     *
     * INPUT: Order $order, ?string $paymentMethod, ?int $userId.
     * OUTPUT: Order.
     * SIDE EFFECT: Tạo bản ghi `Payment` (`confirmed`) qua `OrderPaymentWorkflowContract` (nếu Payment bật)
     *              hoặc cập nhật trực tiếp `orders.paid_amount` & `payment_status = paid`.
     * EXCEPTION/TRANSACTION: `DB::transaction` + `lockForUpdate()`; ném `ValidationException` (422)
     *                        nếu đơn chưa `completed` hoặc đã thu đủ tiền.
     * =====================================================================
     */
    public function collectFullPayment(Order $order, ?string $paymentMethod = null, ?int $userId = null): Order
    {
        return DB::transaction(function () use ($order, $paymentMethod, $userId): Order {
            /** @var Order $locked */
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ((string) $locked->status !== OrderStatus::Completed->value) {
                throw ValidationException::withMessages([
                    'status' => ['Vui lòng hoàn thành sản xuất trước khi xác nhận thu tiền.'],
                ]);
            }

            $remaining = round(max(0.0, (float) $locked->total_amount - (float) $locked->paid_amount), 2);
            if ($remaining <= 0.0) {
                throw ValidationException::withMessages([
                    'paid_amount' => ['Đơn hàng này đã thanh toán đủ.'],
                ]);
            }

            $method = trim((string) ($paymentMethod ?: $locked->payment_method ?: 'bank_transfer'));

            if (interface_exists(OrderPaymentWorkflowContract::class) && app()->bound(OrderPaymentWorkflowContract::class)) {
                /** @var OrderPaymentWorkflowContract $paymentWorkflow */
                $paymentWorkflow = app(OrderPaymentWorkflowContract::class);
                $paymentWorkflow->collectFullPayment(
                    (int) $locked->id,
                    $locked->customer_id ? (int) $locked->customer_id : null,
                    $method,
                    $remaining,
                    $userId,
                );
            } else {
                $locked->update([
                    'paid_amount'    => (float) $locked->total_amount,
                    'payment_status' => OrderPaymentStatus::Paid->value,
                    'payment_method' => $method,
                    'updated_by'     => $userId,
                ]);
            }

            $fresh = $locked->fresh($this->orderService->detailRelations());
            $this->orderService->hydrateDeliveryContext(collect([$fresh]));

            return $fresh;
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xác nhận đã giao hàng cho đơn lấy 1 lần đã `Hoàn thành`.
     * =====================================================================
     *
     * INPUT: Order $order, ?int $userId.
     * OUTPUT: Order.
     * SIDE EFFECT: Gọi `OrderDeliveryWorkflowContract::confirmDirectOrderDelivery()` để
     *              tạo hoặc chốt phiếu `direct_order` sang trạng thái `delivered`.
     * EXCEPTION/TRANSACTION: `DB::transaction` + `lockForUpdate()`; ném `ValidationException` (422)
     *                        nếu đơn chưa `completed`, là đơn ký gửi, hoặc đã giao trước đó.
     * =====================================================================
     */
    public function confirmDelivery(Order $order, ?int $userId = null): Order
    {
        return DB::transaction(function () use ($order, $userId): Order {
            /** @var Order $locked */
            $locked = Order::query()->with('items')->lockForUpdate()->findOrFail($order->id);

            if ((string) $locked->status !== OrderStatus::Completed->value) {
                throw ValidationException::withMessages([
                    'status' => ['Vui lòng hoàn thành sản xuất trước khi xác nhận giao hàng.'],
                ]);
            }

            if ((string) ($locked->order_type ?: OrderType::OneTime->value) === OrderType::Consignment->value) {
                throw ValidationException::withMessages([
                    'order_type' => ['Đơn hàng ký gửi xuất giao theo từng đợt từ Kho ký gửi.'],
                ]);
            }

            if (interface_exists(OrderDeliveryWorkflowContract::class) && app()->bound(OrderDeliveryWorkflowContract::class)) {
                /** @var OrderDeliveryWorkflowContract $deliveryWorkflow */
                $deliveryWorkflow = app(OrderDeliveryWorkflowContract::class);
                $deliveryWorkflow->confirmDirectOrderDelivery((int) $locked->id, $userId);
            }

            $fresh = $locked->fresh($this->orderService->detailRelations());
            $this->orderService->hydrateDeliveryContext(collect([$fresh]));

            return $fresh;
        });
    }
}
