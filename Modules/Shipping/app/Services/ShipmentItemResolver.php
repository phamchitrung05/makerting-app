<?php

namespace Modules\Shipping\Services;

use Illuminate\Validation\ValidationException;
use Modules\CustomerStock\Enums\CustomerStockStatus;
use Modules\CustomerStock\Models\CustomerStock;
use Modules\Order\Models\Order;
use Modules\Order\Models\OrderItem;
use Modules\Shipping\Enums\ShipmentType;
use Modules\Shipping\Models\Shipment;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa & kiểm tra hợp lệ danh sách dòng hàng phiếu giao.
 * =====================================================================
 *
 * Tách logic resolve dữ liệu snapshot sản phẩm từ `CustomerStock` (khi xuất
 * kho ký gửi) hoặc `OrderItem` (khi giao thẳng đơn lấy 1 lần) và so sánh
 * thay đổi danh sách hàng khi cập nhật phiếu đã xuất kho.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - resolveAll(): chuẩn hóa danh sách dòng hàng theo `ShipmentType`.
 * - itemsChanged(): phát hiện mảng `items` gửi lên có thực sự khác DB hay không.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Loại phiếu, `customer_id`, `order_id` và mảng `items` từ request.
 * - OUTPUT: Mảng thuộc tính chuẩn để tạo/cập nhật `ShipmentItem`.
 * =====================================================================
 */
class ShipmentItemResolver
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa toàn bộ dòng sản phẩm của phiếu giao và suy ra khách hàng nếu thiếu.
     * =====================================================================
     *
     * INPUT: ShipmentType $type, ?int &$customerId, ?int $orderId, array $rows.
     * OUTPUT: array<int, array<string, mixed>>.
     * SIDE EFFECT: Có thể cập nhật `$customerId` theo lô kho hoặc đơn hàng nguồn.
     * EXCEPTION/TRANSACTION: Ném `ValidationException` (422) nếu thiếu lô kho,
     * trùng lô trong cùng phiếu, khác khách hàng hoặc số lượng vượt tồn hiện có.
     * =====================================================================
     */
    public function resolveAll(
        ShipmentType $type,
        ?int &$customerId,
        ?int $orderId,
        array $rows,
    ): array {
        if ($rows === []) {
            throw ValidationException::withMessages([
                'items' => ['Phiếu giao hàng phải có ít nhất 1 dòng sản phẩm.'],
            ]);
        }

        if ($type === ShipmentType::ConsignmentDispatch) {
            return $this->resolveConsignmentItems($customerId, $rows);
        }

        return $this->resolveDirectOrderItems($customerId, $orderId, $rows);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra danh sách dòng hàng gửi lên khi update có khác DB hay không.
     * =====================================================================
     *
     * Dùng để giữ cho form `ShippingEdit` gửi nguyên payload vẫn lưu được
     * cước phí / mã vận đơn / ghi chú mà không vướng lỗi khóa sửa hàng hóa.
     *
     * INPUT: Shipment $shipment, array $incomingRows.
     * OUTPUT: bool (`true` nếu có bất kỳ thay đổi nào về mã lô/dòng đơn/tên/số lượng).
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function itemsChanged(Shipment $shipment, array $incomingRows): bool
    {
        $existing = $shipment->items()
            ->orderBy('id')
            ->get(['customer_stock_id', 'order_item_id', 'product_name', 'quantity'])
            ->map(fn ($item) => [
                'customer_stock_id' => $item->customer_stock_id ? (int) $item->customer_stock_id : null,
                'order_item_id'     => $item->order_item_id ? (int) $item->order_item_id : null,
                'product_name'      => trim((string) $item->product_name),
                'quantity'          => (int) $item->quantity,
            ])
            ->values()
            ->all();

        $normalizedIncoming = collect($incomingRows)
            ->map(fn ($row) => [
                'customer_stock_id' => ! empty($row['customer_stock_id']) ? (int) $row['customer_stock_id'] : null,
                'order_item_id'     => ! empty($row['order_item_id']) ? (int) $row['order_item_id'] : null,
                'product_name'      => trim((string) ($row['product_name'] ?? '')),
                'quantity'          => (int) ($row['quantity'] ?? 0),
            ])
            ->values()
            ->all();

        if (count($existing) !== count($normalizedIncoming)) {
            return true;
        }

        foreach ($existing as $idx => $left) {
            $right = $normalizedIncoming[$idx] ?? null;
            if ($right === null) {
                return true;
            }

            if ($left['customer_stock_id'] !== null || $right['customer_stock_id'] !== null) {
                if (
                    $left['customer_stock_id'] !== $right['customer_stock_id']
                    || $left['quantity'] !== $right['quantity']
                ) {
                    return true;
                }

                continue;
            }

            if (
                $left['order_item_id'] !== $right['order_item_id']
                || $left['quantity'] !== $right['quantity']
                || ($right['product_name'] !== '' && $left['product_name'] !== $right['product_name'])
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa các dòng xuất từ Kho hàng ký gửi (`CustomerStock`).
     * =====================================================================
     *
     * INPUT: ?int &$customerId, array $rows.
     * OUTPUT: array<int, array<string, mixed>>.
     * SIDE EFFECT: Có thể cập nhật `$customerId` nếu request chưa truyền rõ.
     * =====================================================================
     */
    private function resolveConsignmentItems(?int &$customerId, array $rows): array
    {
        $seenStockIds = [];
        $resolved = [];

        foreach ($rows as $index => $row) {
            $stockId = ! empty($row['customer_stock_id']) ? (int) $row['customer_stock_id'] : null;
            if (! $stockId) {
                throw ValidationException::withMessages([
                    "items.{$index}.customer_stock_id" => ['Vui lòng chọn lô hàng ký gửi cần xuất.'],
                ]);
            }

            if (in_array($stockId, $seenStockIds, true)) {
                throw ValidationException::withMessages([
                    "items.{$index}.customer_stock_id" => ['Không được chọn trùng cùng 1 lô kho ký gửi trong một phiếu xuất.'],
                ]);
            }
            $seenStockIds[] = $stockId;

            /** @var CustomerStock $stock */
            $stock = CustomerStock::query()->findOrFail($stockId);

            if ($stock->status === CustomerStockStatus::Cancelled->value) {
                throw ValidationException::withMessages([
                    "items.{$index}.customer_stock_id" => ["Mặt hàng ký gửi {$stock->product_name} đã bị hủy/thu hồi."],
                ]);
            }

            if ($customerId === null && $stock->customer_id !== null) {
                $customerId = (int) $stock->customer_id;
            } elseif (
                $customerId !== null
                && $stock->customer_id !== null
                && (int) $stock->customer_id !== $customerId
            ) {
                throw ValidationException::withMessages([
                    "items.{$index}.customer_stock_id" => ["Hàng ký gửi {$stock->product_name} thuộc khách hàng khác, không thể gộp chung phiếu xuất."],
                ]);
            }

            $qty = (int) ($row['quantity'] ?? 0);
            if ($qty <= 0) {
                throw ValidationException::withMessages([
                    "items.{$index}.quantity" => ['Số lượng xuất phải lớn hơn 0.'],
                ]);
            }

            if ($qty > (int) $stock->remaining_qty) {
                throw ValidationException::withMessages([
                    "items.{$index}.quantity" => [
                        "Mặt hàng {$stock->product_name} chỉ còn {$stock->remaining_qty} {$stock->unit}, không thể lên phiếu {$qty} {$stock->unit}.",
                    ],
                ]);
            }

            $resolved[] = [
                'customer_stock_id' => $stock->id,
                'order_id'          => $stock->order_id,
                'order_item_id'     => $stock->order_item_id,
                'product_name'      => (string) $stock->product_name,
                'variant_name'      => $stock->variant_name,
                'sku'               => $stock->sku,
                'unit'              => (string) ($stock->unit ?: 'cái'),
                'quantity'          => $qty,
                'note'              => $this->nullableTrim($row['note'] ?? null),
            ];
        }

        return $resolved;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa các dòng giao hàng cho đơn lấy 1 lần (`direct_order`).
     * =====================================================================
     *
     * INPUT: ?int &$customerId, ?int $orderId, array $rows.
     * OUTPUT: array<int, array<string, mixed>>.
     * SIDE EFFECT: Có thể cập nhật `$customerId` theo `Order` nguồn.
     * =====================================================================
     */
    private function resolveDirectOrderItems(?int &$customerId, ?int $orderId, array $rows): array
    {
        if ($orderId !== null) {
            /** @var Order $order */
            $order = Order::query()->findOrFail($orderId);
            if ($customerId === null && $order->customer_id !== null) {
                $customerId = (int) $order->customer_id;
            }
        }

        $resolved = [];
        foreach ($rows as $index => $row) {
            $qty = (int) ($row['quantity'] ?? 0);
            if ($qty <= 0) {
                throw ValidationException::withMessages([
                    "items.{$index}.quantity" => ['Số lượng giao phải lớn hơn 0.'],
                ]);
            }

            $rowOrderId = ! empty($row['order_id']) ? (int) $row['order_id'] : $orderId;
            $orderItemId = ! empty($row['order_item_id']) ? (int) $row['order_item_id'] : null;

            $productName = trim((string) ($row['product_name'] ?? ''));
            $variantName = $this->nullableTrim($row['variant_name'] ?? null);
            $sku = $this->nullableTrim($row['sku'] ?? null);
            $unit = $this->nullableTrim($row['unit'] ?? null) ?? 'cái';

            if ($orderItemId !== null) {
                /** @var OrderItem $orderItem */
                $orderItem = OrderItem::query()->findOrFail($orderItemId);
                $rowOrderId = $rowOrderId ?? (int) $orderItem->order_id;
                $productName = $productName !== '' ? $productName : (string) $orderItem->product_name;
                $variantName = $variantName ?? $orderItem->variant_name;
                $sku = $sku ?? $orderItem->sku;
                $unit = $this->nullableTrim($row['unit'] ?? null) ?? (string) ($orderItem->unit ?: 'cái');
            }

            if ($productName === '') {
                throw ValidationException::withMessages([
                    "items.{$index}.product_name" => ['Vui lòng nhập hoặc chọn tên sản phẩm cần giao.'],
                ]);
            }

            $resolved[] = [
                'customer_stock_id' => null,
                'order_id'          => $rowOrderId,
                'order_item_id'     => $orderItemId,
                'product_name'      => $productName,
                'variant_name'      => $variantName,
                'sku'               => $sku,
                'unit'              => $unit,
                'quantity'          => $qty,
                'note'              => $this->nullableTrim($row['note'] ?? null),
            ];
        }

        return $resolved;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cắt khoảng trắng đầu cuối và trả về `null` nếu chuỗi rỗng.
     * =====================================================================
     *
     * INPUT: mixed $value.
     * OUTPUT: ?string.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    private function nullableTrim(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
