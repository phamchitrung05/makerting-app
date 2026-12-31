<?php

namespace Modules\Order\Services;

use Illuminate\Support\Collection;
use Modules\Core\Contracts\ShippingDirectoryContract;
use Modules\Order\Models\Order;
use Modules\Order\Models\OrderItem;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa dữ liệu Đơn hàng sang payload trang in A4 (`order::print`).
 * =====================================================================
 */
class OrderPrintDocumentService
{
    public function renderOrder(Order $order): string
    {
        return $this->renderOrders(collect([$order]));
    }

    /**
     * CHỨC NĂNG: Render nhiều đơn hàng vào cùng 1 tài liệu in A4 (`order::print`), tự ngắt trang.
     *
     * @param  Collection<int, Order>  $orders
     */
    public function renderOrders(Collection $orders): string
    {
        $documents = $orders
            ->map(function (Order $order): array {
                $order->loadMissing(['customer', 'items']);

                return $this->buildDocument($order);
            })
            ->values()
            ->all();

        return view('order::print', [
            'documents' => $documents,
        ])->render();
    }

    /**
     * @return array<string, mixed>
     */
    public function buildDocument(Order $order): array
    {
        $shippingMeta = $this->resolveShippingMeta($order);
        $driverNote = $this->resolveDriverNote($order->shipping_driver_id ? (int) $order->shipping_driver_id : null);

        $items = $order->items->map(static function (OrderItem $item): array {
            $descriptions = [];
            if (filled($item->sku)) {
                $descriptions[] = 'SKU: ' . $item->sku;
            }
            $services = [];
            $specNote = trim((string) ($item->specifications_note ?? ''));
            $itemNote = trim((string) ($item->note ?? ''));
            $qty = max(1, (int) $item->quantity);

            if ($itemNote !== '') {
                $noteLines = array_values(array_filter(
                    array_map('trim', preg_split('/\r\n|\r|\n/', $itemNote) ?: []),
                    static fn (string $line): bool => $line !== '',
                ));
                foreach ($noteLines as $line) {
                    $descriptions[] = $line;
                }
            }

            if ($item->product_service_id !== null || (float) ($item->service_total ?? 0) > 0) {
                $serviceUnitPrice = (float) ($item->service_unit_price ?? 0);
                $serviceTotal = (float) ($item->service_total ?? round($qty * $serviceUnitPrice, 2));
                $services[] = [
                    'name'       => (string) ($item->service_name ?: 'Dịch vụ đi kèm'),
                    'quantity'   => $qty,
                    'unit_price' => $serviceUnitPrice,
                    'total'      => $serviceTotal,
                ];
            } elseif ($specNote !== '') {
                $serviceUnitPrice = OrderPricingService::SERVICE_FEE_PER_UNIT;
                $services[] = [
                    'name'       => 'In ly theo yêu cầu',
                    'quantity'   => $qty,
                    'unit_price' => $serviceUnitPrice,
                    'total'      => round($qty * $serviceUnitPrice, 2),
                ];
            }

            return [
                'name'        => (string) $item->product_name,
                'description' => $descriptions,
                'quantity'    => $qty,
                'unit'        => (string) ($item->unit ?: 'cái'),
                'unit_price'  => (float) $item->unit_price,
                'total'       => (float) $item->line_total,
                'services'    => $services,
            ];
        })->values()->all();

        $subtotal = (float) $order->subtotal;
        $serviceFee = (float) ($order->service_fee ?? 0);
        $discount = (float) $order->discount_amount;
        $shippingFee = (float) $order->shipping_fee;
        $total = (float) $order->total_amount;
        $paidAmount = (float) $order->paid_amount;

        $paymentStatusText = $order->paymentStatusEnum()->label();
        if ($paidAmount > 0 && $paidAmount < $total) {
            $paymentStatusText .= ' (' . number_format($paidAmount, 0, ',', '.') . 'đ)';
        }

        return [
            'browser_title'          => 'Đơn hàng ' . $order->order_code,
            'print_button_label'     => 'In đơn hàng',
            'document_title'         => 'ĐƠN ĐẶT HÀNG',
            'info_heading'           => 'THÔNG TIN ĐƠN HÀNG',
            'total_label'            => 'TỔNG THANH TOÁN',
            'code'                   => (string) $order->order_code,
            'date'                   => $order->created_at,
            'secondary_date'         => $order->expected_delivery_at,
            'shipping_method'        => (string) ($order->shipping_method ?: 'pickup'),
            'shipping_group'         => $shippingMeta['group_type'],
            'shipping_method_label'  => $shippingMeta['name'],
            'shipping_tracking_code' => $order->shipping_tracking_code,
            'driver'                 => [
                'name'          => $order->driver_name,
                'phone'         => $order->driver_phone,
                'license_plate' => $order->driver_vehicle_plate,
                'note'          => $driverNote,
            ],
            'customer' => [
                'name'    => $order->customer?->name ?? 'Khách lẻ',
                'address' => $order->customer?->address,
                'phone'   => $order->customer?->phone,
            ],
            'payment_status' => $paymentStatusText,
            'note'           => $order->note,
            'items'          => $items,
            'subtotal'       => $subtotal + $serviceFee,
            'discount'       => $discount,
            'shipping_fee'   => $shippingFee,
            'adjustment'     => 0.0,
            'total'          => $total,
            // Chỉ hiện dòng "Đã thanh toán / Còn lại" khi đơn đã thu tiền, để khách không chuyển nhầm tổng tiền.
            'paid_amount'      => $paidAmount > 0 ? $paidAmount : null,
            'remaining_amount' => $paidAmount > 0 ? max(0.0, $total - $paidAmount) : null,
        ];
    }

    /**
     * @return array{group_type: string, name: string}
     */
    private function resolveShippingMeta(Order $order): array
    {
        $code = (string) ($order->shipping_method ?: 'pickup');
        $groupType = in_array($code, ['express', 'local_courier', 'freight', 'pickup'], true) ? $code : 'pickup';
        $name = $code;

        if (interface_exists(ShippingDirectoryContract::class) && app()->bound(ShippingDirectoryContract::class)) {
            /** @var ShippingDirectoryContract $directory */
            $directory = app(ShippingDirectoryContract::class);
            $snap = $directory->resolveMethodSnapshot(
                $order->shipping_method_id ? (int) $order->shipping_method_id : null,
                $code,
            );
            if ($snap !== null) {
                $groupType = (string) ($snap['group_type'] ?? $groupType);
                $name = (string) ($snap['name'] ?? $name);
            }
        }

        return [
            'group_type' => $groupType,
            'name'       => $name,
        ];
    }

    private function resolveDriverNote(?int $driverId): ?string
    {
        if (! $driverId || ! interface_exists(ShippingDirectoryContract::class) || ! app()->bound(ShippingDirectoryContract::class)) {
            return null;
        }

        /** @var ShippingDirectoryContract $directory */
        $directory = app(ShippingDirectoryContract::class);
        foreach ($directory->driverOptions(false) as $driver) {
            if ((int) ($driver['id'] ?? 0) === $driverId) {
                $note = trim((string) ($driver['note'] ?? ''));

                return $note !== '' ? $note : null;
            }
        }

        return null;
    }
}
