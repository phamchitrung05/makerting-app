<?php

namespace Modules\Order\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Enums\OrderType;
use Modules\Order\Models\Order;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service xử lý tác vụ thu tiền toàn bộ & xác nhận giao hàng từ Phiếu trạng thái đơn.
 * =====================================================================
 *
 * Kết nối trực tiếp tới `PaymentService` (ghi nhận phiếu thu toàn bộ phần còn thiếu)
 * và `ShippingService` (tạo phiếu giao `direct_order` ở trạng thái `delivered` cho đơn 1 lần),
 * đảm bảo sổ cái công nợ và trạng thái giao hàng luôn đồng bộ.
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
     * SIDE EFFECT: Tạo bản ghi `Payment` (`confirmed`) cho số tiền còn lại (nếu module Payment bật)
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

            if (class_exists(\Modules\Payment\Services\PaymentService::class)) {
                /** @var \Modules\Payment\Services\PaymentService $paymentService */
                $paymentService = app(\Modules\Payment\Services\PaymentService::class);
                $paymentService->create([
                    'order_id'         => (int) $locked->id,
                    'customer_id'      => $locked->customer_id ? (int) $locked->customer_id : null,
                    'transaction_type' => 'payment',
                    'method'           => $method,
                    'amount'           => $remaining,
                    'status'           => 'confirmed',
                    'note'             => 'Xác nhận đã thu toàn bộ từ phiếu trạng thái đơn hàng',
                ], $userId);
            } else {
                $locked->update([
                    'paid_amount'    => (float) $locked->total_amount,
                    'payment_status' => OrderPaymentStatus::Paid->value,
                    'payment_method' => $method,
                    'updated_by'     => $userId,
                ]);
            }

            return $locked->fresh($this->orderService->detailRelations());
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xác nhận đã giao hàng cho đơn lấy 1 lần đã `Hoàn thành`.
     * =====================================================================
     *
     * INPUT: Order $order, ?int $userId.
     * OUTPUT: Order.
     * SIDE EFFECT: Tạo phiếu `Shipment` (`direct_order`, trạng thái `delivered`) hoặc chuyển
     *              phiếu hiện có sang `delivered` qua `ShippingService`.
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

            if (class_exists(\Modules\Shipping\Services\ShippingService::class)) {
                /** @var \Modules\Shipping\Services\ShippingService $shippingService */
                $shippingService = app(\Modules\Shipping\Services\ShippingService::class);
                $activeShipments = \Modules\Shipping\Models\Shipment::query()
                    ->where('order_id', $locked->id)
                    ->where('status', '!=', 'cancelled')
                    ->lockForUpdate()
                    ->orderByDesc('id')
                    ->get();

                $hasDelivered = $activeShipments->contains(static fn ($s): bool => (string) $s->status === 'delivered');
                if ($hasDelivered) {
                    throw ValidationException::withMessages([
                        'delivery' => ['Đơn hàng này đã được xác nhận giao hàng.'],
                    ]);
                }

                $pendingShipment = $activeShipments->first(static fn ($s): bool => (string) $s->shipment_type === 'direct_order');
                if ($pendingShipment !== null) {
                    $shippingService->updateStatus($pendingShipment, 'delivered', $userId, [
                        'note' => 'Xác nhận đã giao từ phiếu trạng thái đơn hàng',
                    ]);
                } else {
                    $itemsPayload = $locked->items->map(static fn ($item): array => [
                        'order_item_id' => (int) $item->id,
                        'quantity'      => max(1, (int) $item->quantity),
                    ])->values()->all();

                    if ($itemsPayload === []) {
                        throw ValidationException::withMessages([
                            'items' => ['Đơn hàng chưa có sản phẩm để tạo phiếu giao hàng.'],
                        ]);
                    }

                    $shippingService->create([
                        'shipment_type'   => 'direct_order',
                        'customer_id'     => $locked->customer_id ? (int) $locked->customer_id : null,
                        'order_id'        => (int) $locked->id,
                        'shipping_method' => (string) ($locked->shipping_method ?: 'express'),
                        'tracking_code'   => $locked->shipping_tracking_code,
                        'shipping_fee'    => 0,
                        'status'          => 'delivered',
                        'note'            => 'Xác nhận đã giao từ phiếu trạng thái đơn hàng',
                        'items'           => $itemsPayload,
                    ], $userId);
                }
            }

            return $locked->fresh($this->orderService->detailRelations());
        });
    }
}
