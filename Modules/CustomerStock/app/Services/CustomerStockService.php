<?php

namespace Modules\CustomerStock\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Customer\Models\Customer;
use Modules\CustomerStock\Enums\CustomerStockMovementType;
use Modules\CustomerStock\Enums\CustomerStockStatus;
use Modules\CustomerStock\Models\CustomerStock;
use Modules\CustomerStock\Models\CustomerStockMovement;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Enums\OrderType;
use Modules\Order\Models\Order;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service điều phối toàn bộ nghiệp vụ Kho hàng ký gửi (`CustomerStock`).
 * =====================================================================
 *
 * Quản lý vòng đời lô hàng ký gửi trong giao dịch an toàn (`DB::transaction` + `lockForUpdate`):
 * - Nhập kho idempotent từ `OrderCompleted` (`ingestFromCompletedOrderId`).
 * - Xuất kho từng phần (`deductForShipment`) và hoàn kho (`restoreFromShipment`) dùng chung cho module Shipping.
 * - Kiểm kê điều chỉnh thủ công (`adjust`), cập nhật ghi chú (`updateNote`) và thống kê KPI (`summaryCounts`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - options() / summaryCounts() / detailRelations(): dữ liệu tùy chọn, KPI và eager-load chuẩn.
 * - ingestFromCompletedOrderId(): nhập kho ký gửi an toàn chống trùng lặp theo `order_item_id`.
 * - deductForShipment() / restoreFromShipment(): trừ và hoàn tồn kho có khóa ghi, chặn xuất âm.
 * - adjust() / updateNote(): kiểm kê điều chỉnh số lượng còn lại và cập nhật ghi chú lô.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : ID đơn hàng, ID lô kho, số lượng +/- và ghi chú nghiệp vụ.
 * - OUTPUT: Model `CustomerStock` kèm sổ cái `CustomerStockMovement` nhất quán.
 * =====================================================================
 */
class CustomerStockService
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Trả danh sách enum tùy chọn trạng thái kho và loại biến động cho UI.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: array{statuses: array, movement_types: array}.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function options(): array
    {
        return [
            'statuses'       => CustomerStockStatus::options(),
            'movement_types' => CustomerStockMovementType::options(),
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Danh sách quan hệ eager-load chuẩn khi trả chi tiết hoặc danh sách lô ký gửi.
     * =====================================================================
     *
     * INPUT: bool $withMovements (true nếu là trang chi tiết).
     * OUTPUT: array<int, string>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function detailRelations(bool $withMovements = false): array
    {
        $relations = ['order'];
        if (class_exists(Customer::class)) {
            $relations[] = 'customer';
        }
        if ($withMovements) {
            $relations[] = 'movements.creator';
        }

        return $relations;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thống kê KPI số lô ký gửi theo trạng thái và tổng số lượng tồn/đã giao.
     * =====================================================================
     *
     * INPUT: ?int $customerId, ?int $orderId (lọc theo phạm vi nếu cần).
     * OUTPUT: array{all: int, in_stock: int, partially_delivered: int, depleted: int, cancelled: int, total_initial_qty: int, total_delivered_qty: int, total_remaining_qty: int}.
     * SIDE EFFECT: Chỉ đọc DB.
     * =====================================================================
     */
    public function summaryCounts(?int $customerId = null, ?int $orderId = null): array
    {
        $row = CustomerStock::query()
            ->forCustomer($customerId)
            ->forOrder($orderId)
            ->selectRaw('COUNT(*) as total_all')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as in_stock_count', [CustomerStockStatus::InStock->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as partial_count', [CustomerStockStatus::PartiallyDelivered->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as depleted_count', [CustomerStockStatus::Depleted->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as cancelled_count', [CustomerStockStatus::Cancelled->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN status != ? THEN initial_qty ELSE 0 END), 0) as sum_initial', [CustomerStockStatus::Cancelled->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN status != ? THEN delivered_qty ELSE 0 END), 0) as sum_delivered', [CustomerStockStatus::Cancelled->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN status != ? THEN remaining_qty ELSE 0 END), 0) as sum_remaining', [CustomerStockStatus::Cancelled->value])
            ->first();

        return [
            'all'                 => (int) ($row->total_all ?? 0),
            'in_stock'            => (int) ($row->in_stock_count ?? 0),
            'partially_delivered' => (int) ($row->partial_count ?? 0),
            'depleted'            => (int) ($row->depleted_count ?? 0),
            'cancelled'           => (int) ($row->cancelled_count ?? 0),
            'total_initial_qty'   => (int) ($row->sum_initial ?? 0),
            'total_delivered_qty' => (int) ($row->sum_delivered ?? 0),
            'total_remaining_qty' => (int) ($row->sum_remaining ?? 0),
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tự động nhập từng dòng hàng của đơn ký gửi đã hoàn thành vào `customer_stocks`.
     * =====================================================================
     *
     * Chạy idempotent trong `DB::transaction`: kiểm tra `order_item_id` (unique)
     * với `lockForUpdate()` để đảm bảo bấm hoàn thành nhiều lần không tạo trùng lô.
     * Nếu lô từng bị thu hồi (`cancelled`, `delivered_qty = 0`) trước đó và đơn được
     * hoàn thành lại, khôi phục về `in_stock` kèm ghi sổ cái `return_in`.
     *
     * INPUT: int $orderId, ?int $userId.
     * OUTPUT: array<int, CustomerStock> (danh sách các lô vừa tạo hoặc khôi phục).
     * SIDE EFFECT: Ghi bảng `customer_stocks` và `customer_stock_movements`.
     * EXCEPTION/TRANSACTION: Bọc trong `DB::transaction`.
     * =====================================================================
     */
    public function ingestFromCompletedOrderId(int $orderId, ?int $userId = null): array
    {
        return DB::transaction(function () use ($orderId, $userId): array {
            /** @var Order|null $order */
            $order = Order::query()
                ->with('items')
                ->lockForUpdate()
                ->find($orderId);

            if (! $order) {
                return [];
            }

            if (
                (string) $order->order_type !== OrderType::Consignment->value
                || (string) $order->status !== OrderStatus::Completed->value
            ) {
                return [];
            }

            $ingested = [];
            $now = now();

            foreach ($order->items as $item) {
                $qty = max(0, (int) $item->quantity);
                if ($qty <= 0) {
                    continue;
                }

                /** @var CustomerStock|null $existing */
                $existing = CustomerStock::withTrashed()
                    ->where('order_item_id', $item->id)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    if ($existing->trashed()) {
                        $existing->restore();
                    }

                    if ($existing->status === CustomerStockStatus::Cancelled->value && (int) $existing->delivered_qty === 0) {
                        $restoreQty = (int) $existing->initial_qty;
                        $existing->update([
                            'customer_id'   => $order->customer_id,
                            'remaining_qty' => $restoreQty,
                            'status'        => CustomerStockStatus::InStock->value,
                            'depleted_at'   => null,
                            'updated_by'    => $userId,
                        ]);

                        CustomerStockMovement::query()->create([
                            'customer_stock_id' => $existing->id,
                            'type'              => CustomerStockMovementType::ReturnIn->value,
                            'qty_delta'         => $restoreQty,
                            'balance_after'     => $restoreQty,
                            'reference_type'    => 'order',
                            'reference_id'      => $order->id,
                            'note'              => "Mở lại lô ký gửi từ đơn {$order->order_code}",
                            'created_by'        => $userId,
                            'created_at'        => $now,
                        ]);

                        $ingested[] = $existing->fresh();
                    }

                    continue;
                }

                $stock = CustomerStock::query()->create([
                    'stock_code'         => $this->generateStockCode(),
                    'customer_id'        => $order->customer_id,
                    'order_id'           => $order->id,
                    'order_item_id'      => $item->id,
                    'product_id'         => $item->product_id,
                    'product_variant_id' => $item->product_variant_id,
                    'product_name'       => (string) $item->product_name,
                    'variant_name'       => $item->variant_name,
                    'sku'                => $item->sku,
                    'unit'               => (string) ($item->unit ?: 'cái'),
                    'initial_qty'        => $qty,
                    'delivered_qty'      => 0,
                    'remaining_qty'      => $qty,
                    'status'             => CustomerStockStatus::InStock->value,
                    'stocked_at'         => $now,
                    'created_by'         => $userId,
                    'updated_by'         => $userId,
                ]);

                CustomerStockMovement::query()->create([
                    'customer_stock_id' => $stock->id,
                    'type'              => CustomerStockMovementType::StockIn->value,
                    'qty_delta'         => $qty,
                    'balance_after'     => $qty,
                    'reference_type'    => 'order',
                    'reference_id'      => $order->id,
                    'note'              => "Nhập kho ký gửi tự động từ đơn {$order->order_code}",
                    'created_by'        => $userId,
                    'created_at'        => $now,
                ]);

                $ingested[] = $stock;
            }

            return $ingested;
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trừ tồn kho khi tạo/xuất phiếu giao hàng (`Shipping`).
     * =====================================================================
     *
     * Chạy trong `DB::transaction` kèm `lockForUpdate()` để ngăn 2 nhân viên
     * xuất vượt số lượng còn lại đồng thời.
     *
     * INPUT: int $customerStockId, int $qty, ?string $referenceType, ?int $referenceId, ?string $note, ?int $userId.
     * OUTPUT: CustomerStock (đã cập nhật trạng thái và số lượng).
     * SIDE EFFECT: Giảm `remaining_qty`, tăng `delivered_qty`, ghi sổ cái `stock_out`.
     * EXCEPTION/TRANSACTION: Ném `ValidationException` (422) nếu `$qty <= 0`, lô đã hủy hoặc `$qty > remaining_qty`.
     * =====================================================================
     */
    public function deductForShipment(
        int $customerStockId,
        int $qty,
        ?string $referenceType = 'shipment',
        ?int $referenceId = null,
        ?string $note = null,
        ?int $userId = null,
    ): CustomerStock {
        if ($qty <= 0) {
            throw ValidationException::withMessages([
                'quantity' => ['Số lượng xuất kho phải lớn hơn 0.'],
            ]);
        }

        return DB::transaction(function () use ($customerStockId, $qty, $referenceType, $referenceId, $note, $userId): CustomerStock {
            /** @var CustomerStock $locked */
            $locked = CustomerStock::query()->lockForUpdate()->findOrFail($customerStockId);

            if ($locked->status === CustomerStockStatus::Cancelled->value) {
                throw ValidationException::withMessages([
                    'customer_stock_id' => ["Lô hàng {$locked->stock_code} đã bị thu hồi/hủy, không thể xuất kho."],
                ]);
            }

            if ($qty > (int) $locked->remaining_qty) {
                throw ValidationException::withMessages([
                    'quantity' => ["Lô hàng {$locked->stock_code} chỉ còn {$locked->remaining_qty} {$locked->unit}, không thể xuất {$qty} {$locked->unit}."],
                ]);
            }

            $now = now();
            $newDelivered = (int) $locked->delivered_qty + $qty;
            $newRemaining = (int) $locked->remaining_qty - $qty;
            $nextStatus = $this->resolveStatusFromBalances($newDelivered, $newRemaining);

            $locked->update([
                'delivered_qty'      => $newDelivered,
                'remaining_qty'      => $newRemaining,
                'status'             => $nextStatus->value,
                'last_dispatched_at' => $now,
                'depleted_at'        => $newRemaining === 0 ? $now : null,
                'updated_by'         => $userId,
            ]);

            CustomerStockMovement::query()->create([
                'customer_stock_id' => $locked->id,
                'type'              => CustomerStockMovementType::StockOut->value,
                'qty_delta'         => -$qty,
                'balance_after'     => $newRemaining,
                'reference_type'    => $referenceType,
                'reference_id'      => $referenceId,
                'note'              => $this->nullableTrim($note) ?? "Xuất giao {$qty} {$locked->unit} từ lô {$locked->stock_code}",
                'created_by'        => $userId,
                'created_at'        => $now,
            ]);

            return $locked->fresh($this->detailRelations(true));
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Hoàn nhập số lượng lại vào kho ký gửi khi hủy/trả phiếu giao.
     * =====================================================================
     *
     * INPUT: int $customerStockId, int $qty, ?string $referenceType, ?int $referenceId, ?string $note, ?int $userId.
     * OUTPUT: CustomerStock.
     * SIDE EFFECT: Tăng `remaining_qty`, giảm `delivered_qty`, mở lại trạng thái `in_stock` hoặc `partially_delivered`,
     *              ghi sổ cái `return_in`.
     * EXCEPTION/TRANSACTION: `DB::transaction` + `lockForUpdate()`; ném `ValidationException` nếu `$qty <= 0` hoặc vượt `delivered_qty`.
     * =====================================================================
     */
    public function restoreFromShipment(
        int $customerStockId,
        int $qty,
        ?string $referenceType = 'shipment',
        ?int $referenceId = null,
        ?string $note = null,
        ?int $userId = null,
    ): CustomerStock {
        if ($qty <= 0) {
            throw ValidationException::withMessages([
                'quantity' => ['Số lượng hoàn kho phải lớn hơn 0.'],
            ]);
        }

        return DB::transaction(function () use ($customerStockId, $qty, $referenceType, $referenceId, $note, $userId): CustomerStock {
            /** @var CustomerStock $locked */
            $locked = CustomerStock::query()->lockForUpdate()->findOrFail($customerStockId);

            if ($locked->status === CustomerStockStatus::Cancelled->value) {
                throw ValidationException::withMessages([
                    'customer_stock_id' => ["Lô hàng {$locked->stock_code} đã bị hủy, không thể hoàn nhập."],
                ]);
            }

            if ($qty > (int) $locked->delivered_qty) {
                throw ValidationException::withMessages([
                    'quantity' => ["Số lượng hoàn ({$qty}) vượt quá số lượng đã xuất ({$locked->delivered_qty}) của lô {$locked->stock_code}."],
                ]);
            }

            $now = now();
            $newDelivered = max(0, (int) $locked->delivered_qty - $qty);
            $newRemaining = (int) $locked->remaining_qty + $qty;
            $nextStatus = $this->resolveStatusFromBalances($newDelivered, $newRemaining);

            $locked->update([
                'delivered_qty' => $newDelivered,
                'remaining_qty' => $newRemaining,
                'status'        => $nextStatus->value,
                'depleted_at'   => null,
                'updated_by'    => $userId,
            ]);

            CustomerStockMovement::query()->create([
                'customer_stock_id' => $locked->id,
                'type'              => CustomerStockMovementType::ReturnIn->value,
                'qty_delta'         => $qty,
                'balance_after'     => $newRemaining,
                'reference_type'    => $referenceType,
                'reference_id'      => $referenceId,
                'note'              => $this->nullableTrim($note) ?? "Hoàn nhập {$qty} {$locked->unit} về lô {$locked->stock_code}",
                'created_by'        => $userId,
                'created_at'        => $now,
            ]);

            return $locked->fresh($this->detailRelations(true));
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm kê điều chỉnh tăng/giảm trực tiếp số lượng còn lại trong kho.
     * =====================================================================
     *
     * INPUT: CustomerStock $stock, int $qtyDelta (dương = bù thêm, âm = trừ hao hụt), string $note, ?int $userId.
     * OUTPUT: CustomerStock (kèm `movements`).
     * SIDE EFFECT: Cập nhật `remaining_qty`, `status`, `depleted_at` và ghi sổ cái `adjustment`.
     * EXCEPTION/TRANSACTION: `DB::transaction` + `lockForUpdate()`; ném `ValidationException` (422) nếu `$qtyDelta === 0`,
     *                        lô đã `cancelled` hoặc `remaining_qty + qty_delta < 0`.
     * =====================================================================
     */
    public function adjust(CustomerStock $stock, int $qtyDelta, string $note, ?int $userId = null): CustomerStock
    {
        if ($qtyDelta === 0) {
            throw ValidationException::withMessages([
                'qty_delta' => ['Số lượng điều chỉnh phải khác 0.'],
            ]);
        }

        $cleanNote = trim($note);
        if ($cleanNote === '') {
            throw ValidationException::withMessages([
                'note' => ['Vui lòng nhập lý do kiểm kê / điều chỉnh tồn kho.'],
            ]);
        }

        return DB::transaction(function () use ($stock, $qtyDelta, $cleanNote, $userId): CustomerStock {
            /** @var CustomerStock $locked */
            $locked = CustomerStock::query()->lockForUpdate()->findOrFail($stock->id);

            if ($locked->status === CustomerStockStatus::Cancelled->value) {
                throw ValidationException::withMessages([
                    'status' => ['Lô hàng đã bị thu hồi/hủy, không thể kiểm kê điều chỉnh.'],
                ]);
            }

            $newRemaining = (int) $locked->remaining_qty + $qtyDelta;
            if ($newRemaining < 0) {
                throw ValidationException::withMessages([
                    'qty_delta' => ["Số lượng điều chỉnh vượt quá tồn kho hiện có ({$locked->remaining_qty} {$locked->unit})."],
                ]);
            }

            $now = now();
            $nextStatus = $this->resolveStatusFromBalances((int) $locked->delivered_qty, $newRemaining);

            $locked->update([
                'remaining_qty' => $newRemaining,
                'status'        => $nextStatus->value,
                'depleted_at'   => $newRemaining === 0 ? $now : null,
                'updated_by'    => $userId,
            ]);

            CustomerStockMovement::query()->create([
                'customer_stock_id' => $locked->id,
                'type'              => CustomerStockMovementType::Adjustment->value,
                'qty_delta'         => $qtyDelta,
                'balance_after'     => $newRemaining,
                'reference_type'    => 'manual_adjustment',
                'reference_id'      => $userId,
                'note'              => $cleanNote,
                'created_by'        => $userId,
                'created_at'        => $now,
            ]);

            return $locked->fresh($this->detailRelations(true));
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cập nhật ghi chú bảo quản / vị trí kệ cho một lô ký gửi.
     * =====================================================================
     *
     * INPUT: CustomerStock $stock, ?string $note, ?int $userId.
     * OUTPUT: CustomerStock.
     * SIDE EFFECT: Cập nhật cột `note` và `updated_by` trên `customer_stocks`.
     * =====================================================================
     */
    public function updateNote(CustomerStock $stock, ?string $note, ?int $userId = null): CustomerStock
    {
        $stock->update([
            'note'       => $this->nullableTrim($note),
            'updated_by' => $userId,
        ]);

        return $stock->fresh($this->detailRelations(true));
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xác định trạng thái lô hàng theo số đã giao và số còn lại.
     * =====================================================================
     *
     * INPUT: int $deliveredQty, int $remainingQty.
     * OUTPUT: CustomerStockStatus.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    private function resolveStatusFromBalances(int $deliveredQty, int $remainingQty): CustomerStockStatus
    {
        if ($remainingQty <= 0) {
            return CustomerStockStatus::Depleted;
        }

        return $deliveredQty > 0
            ? CustomerStockStatus::PartiallyDelivered
            : CustomerStockStatus::InStock;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Sinh mã lô ký gửi duy nhất theo định dạng `STK-YYYYMMDD-XXXX`.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: string.
     * SIDE EFFECT: Kiểm tra tính duy nhất trên bảng `customer_stocks`.
     * =====================================================================
     */
    private function generateStockCode(): string
    {
        $prefix = 'STK-' . now()->format('Ymd') . '-';
        do {
            $candidate = $prefix . strtoupper(Str::random(4));
        } while (CustomerStock::withTrashed()->where('stock_code', $candidate)->exists());

        return $candidate;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa chuỗi ghi chú rỗng về null.
     * =====================================================================
     *
     * INPUT: mixed $value.
     * OUTPUT: ?string.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    private function nullableTrim(mixed $value): ?string
    {
        $trimmed = trim((string) ($value ?? ''));

        return $trimmed !== '' ? $trimmed : null;
    }
}
