<?php

namespace Modules\Shipping\Services;

use Modules\Order\Models\Order;
use Modules\Shipping\Enums\ShippingMethod;
use Modules\Shipping\Models\Shipment;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service kế thừa Phương thức & Snapshot Tài xế từ `Order` sang `Shipment`.
 * =====================================================================
 *
 * Khi tạo hoặc cập nhật phiếu giao hàng (`direct_order` hoặc `consignment_dispatch`),
 * tự động kế thừa `shipping_method`, `shipping_method_id`, `shipping_driver_id`,
 * `driver_name`, `driver_phone`, `driver_vehicle_plate` từ `Order` nếu người dùng
 * chưa truyền đè giá trị khác.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - resolveForCreate(array $data, ?int $orderId): chuẩn hóa snapshot khi tạo `Shipment`.
 * - resolveForUpdate(Shipment $locked, array $data): chuẩn hóa khi cập nhật `Shipment`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Payload request, `order_id` hoặc model `Shipment` đang khóa ghi.
 * - OUTPUT: Mảng cột `shipping_method*` và `driver_*` sẵn sàng ghi DB.
 * =====================================================================
 */
class ShipmentSnapshotResolver
{
    public function __construct(
        private readonly ?ShippingDirectoryService $directoryService = null,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Kế thừa phương thức vận chuyển & snapshot tài xế từ `Order` khi tạo phiếu.
     * =====================================================================
     *
     * INPUT: array $data, ?int $orderId.
     * OUTPUT: array<string, mixed>.
     * SIDE EFFECT: Chỉ đọc `orders`, `shipping_methods`, `shipping_drivers`.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function resolveForCreate(array $data, ?int $orderId): array
    {
        $directory = $this->resolveDirectoryService();
        $order = $orderId !== null ? Order::query()->find($orderId) : null;

        $reqMethodId = ! empty($data['shipping_method_id']) ? (int) $data['shipping_method_id'] : null;
        $reqMethodCode = $this->nullableTrim($data['shipping_method'] ?? null);
        $hasMethodOverride = $reqMethodId !== null || $reqMethodCode !== null;

        if ($hasMethodOverride) {
            if ($reqMethodId === null && $order !== null && $order->shipping_method_id && (string) $order->shipping_method === (string) $reqMethodCode) {
                $reqMethodId = (int) $order->shipping_method_id;
            }
            $methodSnapshot = $directory->resolveMethodSnapshot($reqMethodId, $reqMethodCode);
        } elseif ($order !== null) {
            $methodSnapshot = $directory->resolveMethodSnapshot(
                $order->shipping_method_id ? (int) $order->shipping_method_id : null,
                $this->nullableTrim($order->shipping_method),
            );
        } else {
            $methodSnapshot = $directory->resolveMethodSnapshot(null, ShippingMethod::LocalCourier->value);
        }

        $shippingMethod = $methodSnapshot['shipping_method']
            ?? $reqMethodCode
            ?? $this->nullableTrim($order?->shipping_method)
            ?? ShippingMethod::LocalCourier->value;
        $shippingMethodId = $methodSnapshot !== null
            ? $methodSnapshot['shipping_method_id']
            : ($reqMethodId ?? ($order?->shipping_method_id ? (int) $order->shipping_method_id : null));
        $requiresDriver = (bool) ($methodSnapshot['requires_driver'] ?? true);

        $reqDriverId = ! empty($data['shipping_driver_id']) ? (int) $data['shipping_driver_id'] : null;
        $manualDriverName = $this->nullableTrim($data['driver_name'] ?? null);
        $manualDriverPhone = $this->nullableTrim($data['driver_phone'] ?? null);
        $manualDriverPlate = $this->nullableTrim($data['driver_vehicle_plate'] ?? null);
        $hasManualDriver = $manualDriverName !== null || $manualDriverPhone !== null || $manualDriverPlate !== null;

        if ($reqDriverId !== null) {
            $driverSnapshot = $directory->resolveDriverSnapshot($reqDriverId);
            if ($hasManualDriver) {
                return [
                    'shipping_method'      => $shippingMethod,
                    'shipping_method_id'   => $shippingMethodId,
                    'shipping_driver_id'   => $reqDriverId,
                    'driver_name'          => $manualDriverName ?? ($driverSnapshot['driver_name'] ?? null),
                    'driver_phone'         => $manualDriverPhone ?? ($driverSnapshot['driver_phone'] ?? null),
                    'driver_vehicle_plate' => $manualDriverPlate ?? ($driverSnapshot['driver_vehicle_plate'] ?? null),
                ];
            }

            if ($driverSnapshot !== null) {
                return array_merge([
                    'shipping_method'    => $shippingMethod,
                    'shipping_method_id' => $shippingMethodId,
                ], $driverSnapshot);
            }
        }

        if ($hasManualDriver) {
            return [
                'shipping_method'      => $shippingMethod,
                'shipping_method_id'   => $shippingMethodId,
                'shipping_driver_id'   => $reqDriverId,
                'driver_name'          => $manualDriverName,
                'driver_phone'         => $manualDriverPhone,
                'driver_vehicle_plate' => $manualDriverPlate,
            ];
        }

        $methodChangedAwayFromOrder = $order !== null
            && $hasMethodOverride
            && (
                ($shippingMethodId !== null && $order->shipping_method_id !== null && $shippingMethodId !== (int) $order->shipping_method_id)
                || ($shippingMethod !== (string) ($order->shipping_method ?: ''))
            );

        if ($order !== null && $requiresDriver && ! $methodChangedAwayFromOrder) {
            return [
                'shipping_method'      => $shippingMethod,
                'shipping_method_id'   => $shippingMethodId,
                'shipping_driver_id'   => $order->shipping_driver_id ? (int) $order->shipping_driver_id : null,
                'driver_name'          => $this->nullableTrim($order->driver_name),
                'driver_phone'         => $this->nullableTrim($order->driver_phone),
                'driver_vehicle_plate' => $this->nullableTrim($order->driver_vehicle_plate),
            ];
        }

        return [
            'shipping_method'      => $shippingMethod,
            'shipping_method_id'   => $shippingMethodId,
            'shipping_driver_id'   => null,
            'driver_name'          => null,
            'driver_phone'         => null,
            'driver_vehicle_plate' => null,
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa trường phương thức & snapshot tài xế khi cập nhật `Shipment`.
     * =====================================================================
     *
     * INPUT: Shipment $locked, array $data.
     * OUTPUT: array<string, mixed>.
     * SIDE EFFECT: Không có.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function resolveForUpdate(Shipment $locked, array $data): array
    {
        $directory = $this->resolveDirectoryService();
        $attributes = [];

        if (array_key_exists('shipping_method_id', $data) || array_key_exists('shipping_method', $data)) {
            $reqMethodId = ! empty($data['shipping_method_id']) ? (int) $data['shipping_method_id'] : null;
            $reqMethodCode = array_key_exists('shipping_method', $data) ? $this->nullableTrim($data['shipping_method']) : null;

            if ($reqMethodId !== null || $reqMethodCode !== null) {
                $methodSnapshot = $directory->resolveMethodSnapshot($reqMethodId, $reqMethodCode);
                $attributes['shipping_method_id'] = $methodSnapshot !== null ? $methodSnapshot['shipping_method_id'] : $reqMethodId;
                $attributes['shipping_method'] = $methodSnapshot['shipping_method'] ?? ($reqMethodCode ?: $locked->shipping_method);
            }
        }

        if (array_key_exists('shipping_driver_id', $data)) {
            $reqDriverId = ! empty($data['shipping_driver_id']) ? (int) $data['shipping_driver_id'] : null;
            $driverSnapshot = $reqDriverId !== null ? $directory->resolveDriverSnapshot($reqDriverId) : null;

            if ($driverSnapshot !== null) {
                $attributes = array_merge($attributes, $driverSnapshot);
            } else {
                $attributes['shipping_driver_id'] = null;
                $attributes['driver_name'] = $this->nullableTrim($data['driver_name'] ?? null);
                $attributes['driver_phone'] = $this->nullableTrim($data['driver_phone'] ?? null);
                $attributes['driver_vehicle_plate'] = $this->nullableTrim($data['driver_vehicle_plate'] ?? null);
            }
        } else {
            foreach (['driver_name', 'driver_phone', 'driver_vehicle_plate'] as $field) {
                if (array_key_exists($field, $data)) {
                    $attributes[$field] = $this->nullableTrim($data[$field]);
                }
            }
        }

        return $attributes;
    }

    private function resolveDirectoryService(): ShippingDirectoryService
    {
        if ($this->directoryService !== null) {
            return $this->directoryService;
        }

        return app()->bound(ShippingDirectoryService::class)
            ? app(ShippingDirectoryService::class)
            : new ShippingDirectoryService();
    }

    private function nullableTrim(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
