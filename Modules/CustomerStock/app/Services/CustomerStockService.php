<?php

namespace Modules\CustomerStock\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\CustomerStock\Actions\IngestConsignmentOrderAction;
use Modules\CustomerStock\Enums\CustomerStockMovementType;
use Modules\CustomerStock\Enums\CustomerStockStatus;
use Modules\CustomerStock\Models\CustomerStock;
use Modules\CustomerStock\Models\CustomerStockMovement;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Facade Service điều phối nghiệp vụ Kho hàng ký gửi (`CustomerStock`).
 * =====================================================================
 *
 * Giữ dưới 450 dòng bằng cách ủy quyền tra cứu/phân trang sang `CustomerStockLookupService`,
 * ngữ cảnh xuất hàng sang `CustomerStockDispatchContextService`, và tác vụ nhập kho từ
 * đơn hoàn thành sang `IngestConsignmentOrderAction`, đồng thời thực thi các ghi sổ cái:
 * - Xuất kho từng phần (`deductForShipment`) và hoàn kho (`restoreFromShipment`).
 * - Kiểm kê điều chỉnh thủ công (`adjust`) và cập nhật ghi chú bảo quản (`updateNote`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - options() / detailRelations() / paginate() / summaryCounts(): ủy quyền `CustomerStockLookupService`.
 * - dispatchContext(CustomerStock $stock): ủy quyền `CustomerStockDispatchContextService`.
 * - ingestFromCompletedOrderId(): ủy quyền `IngestConsignmentOrderAction`.
 * - deductForShipment() / restoreFromShipment(): trừ và hoàn tồn kho có khóa ghi, chặn xuất âm.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : ID đơn hàng, ID lô kho, tham số lọc, số lượng +/- và ghi chú nghiệp vụ.
 * - OUTPUT: Model `CustomerStock` kèm sổ cái `CustomerStockMovement` nhất quán.
 * =====================================================================
 */
class CustomerStockService
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Tiêm Action và các service con chuyên trách tra cứu, ngữ cảnh xuất hàng.
     * =====================================================================
     *
     * INPUT: CustomerStockLookupService, CustomerStockDispatchContextService, IngestConsignmentOrderAction.
     * OUTPUT: Instance `CustomerStockService`.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function __construct(
        private readonly CustomerStockLookupService $lookupService,
        private readonly CustomerStockDispatchContextService $dispatchContextService,
        private readonly IngestConsignmentOrderAction $ingestAction,
    ) {}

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
        return $this->lookupService->options();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Danh sách quan hệ eager-load chuẩn khi trả chi tiết hoặc danh sách lô ký gửi.
     * =====================================================================
     *
     * INPUT: bool $withMovements (`true` nếu nạp kèm sổ cái biến động).
     * OUTPUT: array<int, string>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function detailRelations(bool $withMovements = false): array
    {
        return $this->lookupService->detailRelations($withMovements);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lọc, sắp xếp và phân trang danh sách lô ký gửi cho Admin SPA.
     * =====================================================================
     *
     * INPUT: array<string, mixed> $filters, array<string, mixed> $pagination.
     * OUTPUT: LengthAwarePaginator<CustomerStock>.
     * SIDE EFFECT: Chỉ đọc DB.
     * =====================================================================
     */
    public function paginate(array $filters, array $pagination): LengthAwarePaginator
    {
        return $this->lookupService->paginate($filters, $pagination);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thống kê KPI số lô ký gửi theo trạng thái và tổng số lượng tồn/đã giao.
     * =====================================================================
     *
     * INPUT: ?int $customerId, ?int $orderId.
     * OUTPUT: array{all: int, in_stock: int, partially_delivered: int, depleted: int, cancelled: int, total_initial_qty: int, total_delivered_qty: int, total_remaining_qty: int}.
     * SIDE EFFECT: Chỉ đọc DB.
     * =====================================================================
     */
    public function summaryCounts(?int $customerId = null, ?int $orderId = null): array
    {
        return $this->lookupService->summaryCounts($customerId, $orderId);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tổng hợp dữ liệu phục vụ dialog Xuất hàng cho khách theo lô ký gửi & đơn nguồn.
     * =====================================================================
     *
     * INPUT: CustomerStock $stock.
     * OUTPUT: array{customer: ?array, order: ?array, items: list<array>, dispatch_receipts: list<array>, summary: array}.
     * SIDE EFFECT: Chỉ đọc DB.
     * =====================================================================
     */
    public function dispatchContext(CustomerStock $stock): array
    {
        return $this->dispatchContextService->dispatchContext($stock);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tự động nhập từng dòng hàng của đơn ký gửi đã hoàn thành vào `customer_stocks`.
     * =====================================================================
     *
     * INPUT: int $orderId, ?int $userId.
     * OUTPUT: array<int, CustomerStock>.
     * SIDE EFFECT: Ủy quyền `IngestConsignmentOrderAction`.
     * =====================================================================
     */
    public function ingestFromCompletedOrderId(int $orderId, ?int $userId = null): array
    {
        return $this->ingestAction->handle($orderId, $userId);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trừ tồn kho khi tạo/xuất phiếu giao hàng (`Shipping`).
     * =====================================================================
     *
     * INPUT: int $customerStockId, int $qty, ?string $referenceType, ?int $referenceId, ?string $note, ?int $userId.
     * OUTPUT: CustomerStock (đã cập nhật trạng thái và số lượng).
     * SIDE EFFECT: Giảm `remaining_qty`, tăng `delivered_qty`, ghi sổ cái `stock_out`.
     * EXCEPTION/TRANSACTION: `DB::transaction` + `lockForUpdate()`; ném `ValidationException` (422) nếu không hợp lệ.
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

        return $this->applyShipmentMovement(
            $customerStockId,
            -$qty,
            CustomerStockMovementType::StockOut,
            $referenceType,
            $referenceId,
            $note,
            $userId,
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Hoàn nhập số lượng lại vào kho ký gửi khi hủy/trả phiếu giao.
     * =====================================================================
     *
     * INPUT: int $customerStockId, int $qty, ?string $referenceType, ?int $referenceId, ?string $note, ?int $userId.
     * OUTPUT: CustomerStock.
     * SIDE EFFECT: Tăng `remaining_qty`, giảm `delivered_qty`, ghi sổ cái `return_in`.
     * EXCEPTION/TRANSACTION: `DB::transaction` + `lockForUpdate()`; ném `ValidationException` nếu vượt `delivered_qty`.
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

        return $this->applyShipmentMovement(
            $customerStockId,
            $qty,
            CustomerStockMovementType::ReturnIn,
            $referenceType,
            $referenceId,
            $note,
            $userId,
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thực thi chung thao tác trừ xuất kho / hoàn nhập kho ký gửi có khóa ghi.
     * =====================================================================
     *
     * INPUT: int $customerStockId, int $qtyDelta, CustomerStockMovementType $movementType, ?string $referenceType, ?int $referenceId, ?string $note, ?int $userId.
     * OUTPUT: CustomerStock.
     * SIDE EFFECT: Cập nhật `delivered_qty`, `remaining_qty`, `status`, timestamps và ghi `customer_stock_movements`.
     * EXCEPTION/TRANSACTION: `DB::transaction` + `lockForUpdate()`.
     * =====================================================================
     */
    private function applyShipmentMovement(
        int $customerStockId,
        int $qtyDelta,
        CustomerStockMovementType $movementType,
        ?string $referenceType,
        ?int $referenceId,
        ?string $note,
        ?int $userId,
    ): CustomerStock {
        return DB::transaction(function () use (
            $customerStockId,
            $qtyDelta,
            $movementType,
            $referenceType,
            $referenceId,
            $note,
            $userId,
        ): CustomerStock {
            /** @var CustomerStock $locked */
            $locked = CustomerStock::query()->lockForUpdate()->findOrFail($customerStockId);
            $absQty = abs($qtyDelta);
            $isDeduct = $qtyDelta < 0;

            if ($locked->status === CustomerStockStatus::Cancelled->value) {
                $msg = $isDeduct
                    ? "Mặt hàng ký gửi {$locked->product_name} đã bị thu hồi/hủy, không thể xuất kho."
                    : "Mặt hàng ký gửi {$locked->product_name} đã bị hủy, không thể hoàn nhập.";

                throw ValidationException::withMessages(['customer_stock_id' => [$msg]]);
            }

            if ($isDeduct && $absQty > (int) $locked->remaining_qty) {
                throw ValidationException::withMessages([
                    'quantity' => ["Mặt hàng {$locked->product_name} chỉ còn {$locked->remaining_qty} {$locked->unit}, không thể xuất {$absQty} {$locked->unit}."],
                ]);
            }

            if (! $isDeduct && $absQty > (int) $locked->delivered_qty) {
                throw ValidationException::withMessages([
                    'quantity' => ["Số lượng hoàn ({$absQty}) vượt quá số lượng đã xuất ({$locked->delivered_qty}) của {$locked->product_name}."],
                ]);
            }

            $now = now();
            $newDelivered = $isDeduct
                ? (int) $locked->delivered_qty + $absQty
                : max(0, (int) $locked->delivered_qty - $absQty);
            $newRemaining = $isDeduct
                ? (int) $locked->remaining_qty - $absQty
                : (int) $locked->remaining_qty + $absQty;
            $nextStatus = $this->resolveStatusFromBalances($newDelivered, $newRemaining);

            $updateData = [
                'delivered_qty' => $newDelivered,
                'remaining_qty' => $newRemaining,
                'status'        => $nextStatus->value,
                'depleted_at'   => $isDeduct && $newRemaining === 0 ? $now : null,
                'updated_by'    => $userId,
            ];
            if ($isDeduct) {
                $updateData['last_dispatched_at'] = $now;
            }
            $locked->update($updateData);

            $defaultNote = $isDeduct
                ? "Xuất giao {$absQty} {$locked->unit} ({$locked->product_name})"
                : "Hoàn nhập {$absQty} {$locked->unit} ({$locked->product_name})";

            CustomerStockMovement::query()->create([
                'customer_stock_id' => $locked->id,
                'type'              => $movementType->value,
                'qty_delta'         => $qtyDelta,
                'balance_after'     => $newRemaining,
                'reference_type'    => $referenceType,
                'reference_id'      => $referenceId,
                'note'              => $this->nullableTrim($note) ?? $defaultNote,
                'created_by'        => $userId,
                'created_at'        => $now,
            ]);

            return $locked->fresh($this->detailRelations(true));
        });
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
