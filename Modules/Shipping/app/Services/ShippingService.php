<?php

namespace Modules\Shipping\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Models\Order;
use Modules\Shipping\Enums\ShipmentStatus;
use Modules\Shipping\Enums\ShipmentType;
use Modules\Shipping\Models\Shipment;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service Facade điều phối toàn bộ nghiệp vụ Xuất kho & Giao hàng (`Shipping`).
 * =====================================================================
 *
 * Giữ giao diện công khai gọn nhẹ và ổn định cho Controller cũng như các module khác
 * (`OrderWorkflowService`), ủy quyền truy vấn/lookup cho `ShippingLookupService` và
 * các quy tắc khóa sổ cái/trừ-hoàn kho cho `ShippingGuardService`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - options() / paginate() / summaryCounts() / findDetail().
 * - lookupCustomers() / lookupOrders() / lookupContext().
 * - create() / update() / updateStatus() / delete().
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Dữ liệu HTTP đã validate từ `ShippingController` hoặc gọi nội bộ từ `Order`.
 * - OUTPUT: Model `Shipment`, Paginator hoặc cấu trúc dữ liệu ngữ cảnh tạo phiếu.
 * =====================================================================
 */
class ShippingService
{
    private readonly ShipmentSnapshotResolver $snapshotResolver;

    public function __construct(
        private readonly ShippingLookupService $lookupService,
        private readonly ShippingGuardService $guardService,
        private readonly ShipmentItemResolver $itemResolver,
        ?ShipmentSnapshotResolver $snapshotResolver = null,
    ) {
        $this->snapshotResolver = $snapshotResolver ?? new ShipmentSnapshotResolver();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả cấu hình tùy chọn dropdown cho giao diện `Shipping`.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: array<string, mixed>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function options(): array
    {
        return $this->lookupService->options();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Truy vấn danh sách phiếu giao có phân trang, bộ lọc và sắp xếp.
     * =====================================================================
     *
     * INPUT: array $filters, int $perPage, string $sortBy, string $sortDesc.
     * OUTPUT: LengthAwarePaginator.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function paginate(
        array $filters,
        int $perPage = 15,
        string $sortBy = 'id',
        string $sortDesc = 'desc',
    ): LengthAwarePaginator {
        return $this->lookupService->paginate($filters, $perPage, $sortBy, $sortDesc);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thống kê KPI theo từng trạng thái và tổng cước phí các đợt giao.
     * =====================================================================
     *
     * INPUT: array $scopeFilters (`customer_id`, `order_id`, `customer_stock_id`).
     * OUTPUT: array<string, int|float>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function summaryCounts(array $scopeFilters = []): array
    {
        return $this->lookupService->summaryCounts($scopeFilters);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tải chi tiết một phiếu giao kèm đầy đủ quan hệ hàng hóa & chứng từ.
     * =====================================================================
     *
     * INPUT: Shipment|int $shipment.
     * OUTPUT: Shipment.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function findDetail(Shipment|int $shipment): Shipment
    {
        return $this->lookupService->findDetail($shipment);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tìm nhanh khách hàng phục vụ chọn người nhận khi tạo phiếu giao.
     * =====================================================================
     *
     * INPUT: string $keyword.
     * OUTPUT: Collection.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function lookupCustomers(string $keyword = ''): Collection
    {
        return $this->lookupService->lookupCustomers($keyword);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tìm nhanh đơn hàng (ưu tiên đơn của khách đang chọn) khi tạo phiếu giao.
     * =====================================================================
     *
     * INPUT: string $keyword, ?int $customerId.
     * OUTPUT: array<int, array<string, mixed>>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function lookupOrders(string $keyword = '', ?int $customerId = null): array
    {
        return $this->lookupService->lookupOrders($keyword, $customerId);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nạp ngữ cảnh tạo nhanh phiếu (`customer`, `order`, `selected_stock`, `available_stocks`).
     * =====================================================================
     *
     * INPUT: ?int $customerId, ?int $orderId, ?int $stockId.
     * OUTPUT: array<string, mixed>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function lookupContext(?int $customerId = null, ?int $orderId = null, ?int $stockId = null): array
    {
        return $this->lookupService->lookupContext($customerId, $orderId, $stockId);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo mới phiếu giao hàng và trừ kho ký gửi ngay nếu tạo ở trạng thái xuất kho.
     * =====================================================================
     *
     * INPUT: array $data, ?int $userId.
     * OUTPUT: Shipment (đầy đủ quan hệ chi tiết).
     * SIDE EFFECT: Ghi `shipments`, `shipment_items`, `media_asset_usages`; nếu là
     * `consignment_dispatch` và `status` thuộc nhóm giữ kho thì trừ `CustomerStock`.
     * =====================================================================
     */
    public function create(array $data, ?int $userId = null): Shipment
    {
        return DB::transaction(function () use ($data, $userId): Shipment {
            $type = ShipmentType::from((string) $data['shipment_type']);
            $targetStatus = ShipmentStatus::tryFrom((string) ($data['status'] ?? ShipmentStatus::Pending->value))
                ?? ShipmentStatus::Pending;

            $customerId = ! empty($data['customer_id']) ? (int) $data['customer_id'] : null;
            $orderId = ! empty($data['order_id']) ? (int) $data['order_id'] : null;

            $resolvedItems = $this->itemResolver->resolveAll($type, $customerId, $orderId, $data['items'] ?? []);
            $orderId ??= $this->resolveSingleOrderIdFromItems($resolvedItems);

            if ($orderId === null) {
                throw ValidationException::withMessages([
                    'order_id' => ['Vui lòng chọn đơn hàng đã Hoàn thành trước khi tạo phiếu giao hàng.'],
                ]);
            }

            $orderStatus = Order::query()->where('id', $orderId)->value('status');
            if ($orderStatus === null || (string) $orderStatus !== OrderStatus::Completed->value) {
                throw ValidationException::withMessages([
                    'order_id' => ['Chỉ được tạo phiếu giao hàng khi đơn hàng đã Hoàn thành.'],
                ]);
            }

            $recipient = $this->guardService->resolveRecipientSnapshot($data, $customerId);
            $shippingSnapshot = $this->snapshotResolver->resolveForCreate($data, $orderId);
            $code = $this->guardService->resolveShipmentCode($data['shipment_code'] ?? null);

            /** @var Shipment $shipment */
            $shipment = Shipment::query()->create(array_merge([
                'shipment_code'     => $code,
                'shipment_type'     => $type->value,
                'customer_id'       => $customerId,
                'order_id'          => $orderId,
                'carrier_name'      => $this->guardService->nullableTrim($data['carrier_name'] ?? null),
                'tracking_code'     => $this->guardService->nullableTrim($data['tracking_code'] ?? null),
                'recipient_name'    => $recipient['recipient_name'],
                'recipient_phone'   => $recipient['recipient_phone'],
                'shipping_address'  => $recipient['shipping_address'],
                'shipping_fee'      => round(max(0, (float) ($data['shipping_fee'] ?? 0)), 2),
                'status'            => ShipmentStatus::Pending->value,
                'is_stock_deducted' => false,
                'expected_at'       => $data['expected_at'] ?? null,
                'note'              => $this->guardService->nullableTrim($data['note'] ?? null),
                'created_by'        => $userId,
                'updated_by'        => $userId,
            ], $shippingSnapshot));

            $shipment->items()->createMany($resolvedItems);
            $this->guardService->syncProofs($shipment, $data);

            if ($targetStatus !== ShipmentStatus::Pending) {
                $this->guardService->applyStatusTransition($shipment, $targetStatus, $userId, $shipment->note);
            }

            return $this->findDetail($shipment->id);
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cập nhật phiếu giao hàng kèm khóa bảo vệ hàng hóa khi đã xuất kho.
     * =====================================================================
     *
     * INPUT: Shipment $shipment, array $data, ?int $userId.
     * OUTPUT: Shipment (đã load đầy đủ chi tiết).
     * SIDE EFFECT: Cập nhật `shipments`, đồng bộ `items`/`proofs`, có thể trừ/hoàn
     * `CustomerStock` nếu `status` chuyển qua lại giữa các nhóm trạng thái.
     * =====================================================================
     */
    public function update(Shipment $shipment, array $data, ?int $userId = null): Shipment
    {
        return DB::transaction(function () use ($shipment, $data, $userId): Shipment {
            /** @var Shipment $locked */
            $locked = Shipment::query()->with('items')->lockForUpdate()->findOrFail($shipment->id);

            $this->guardService->assertMutableBeforeUpdate($locked, $data);

            $nextType = ShipmentType::from((string) ($data['shipment_type'] ?? $locked->shipment_type));
            $customerId = array_key_exists('customer_id', $data)
                ? (! empty($data['customer_id']) ? (int) $data['customer_id'] : null)
                : $locked->customer_id;
            $orderId = array_key_exists('order_id', $data)
                ? (! empty($data['order_id']) ? (int) $data['order_id'] : null)
                : $locked->order_id;

            if (! $locked->is_stock_deducted && array_key_exists('items', $data) && is_array($data['items'])) {
                $resolvedItems = $this->itemResolver->resolveAll($nextType, $customerId, $orderId, $data['items']);
                $locked->items()->delete();
                $locked->items()->createMany($resolvedItems);
                $orderId ??= $this->resolveSingleOrderIdFromItems($resolvedItems);
            }

            $locked->update($this->buildUpdatePayload($locked, $nextType, $customerId, $orderId, $data, $userId));
            $this->guardService->syncProofs($locked, $data);

            if (array_key_exists('status', $data) && $data['status'] !== null) {
                $targetStatus = ShipmentStatus::from((string) $data['status']);
                $this->guardService->applyStatusTransition($locked, $targetStatus, $userId, $locked->note);
            }

            return $this->findDetail($locked->id);
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuyển trạng thái phiếu giao hàng kèm cập nhật vận đơn & trừ/hoàn kho.
     * =====================================================================
     *
     * INPUT: Shipment $shipment, string $status, ?int $userId, array $extra (`note`, `carrier_name`, `tracking_code`).
     * OUTPUT: Shipment.
     * SIDE EFFECT: Đổi `status`, mốc thời gian, cờ `is_stock_deducted` và gọi `CustomerStockService`.
     * =====================================================================
     */
    public function updateStatus(Shipment $shipment, string $status, ?int $userId = null, array $extra = []): Shipment
    {
        return DB::transaction(function () use ($shipment, $status, $userId, $extra): Shipment {
            /** @var Shipment $locked */
            $locked = Shipment::query()->with('items')->lockForUpdate()->findOrFail($shipment->id);
            $targetStatus = ShipmentStatus::from($status);

            $metaUpdates = ['updated_by' => $userId];
            if (array_key_exists('carrier_name', $extra) && $extra['carrier_name'] !== null) {
                $metaUpdates['carrier_name'] = $this->guardService->nullableTrim($extra['carrier_name']);
            }
            if (array_key_exists('tracking_code', $extra) && $extra['tracking_code'] !== null) {
                $metaUpdates['tracking_code'] = $this->guardService->nullableTrim($extra['tracking_code']);
            }
            $note = array_key_exists('note', $extra) ? $this->guardService->nullableTrim($extra['note']) : null;
            if ($note !== null) {
                $metaUpdates['note'] = $note;
            }
            $locked->update($metaUpdates);

            $this->guardService->applyStatusTransition($locked, $targetStatus, $userId, $note ?? $locked->note);

            return $this->findDetail($locked->id);
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa mềm phiếu giao hàng và tự động hoàn kho nếu phiếu đã từng trừ kho.
     * =====================================================================
     *
     * INPUT: Shipment $shipment, ?int $userId.
     * OUTPUT: void.
     * SIDE EFFECT: Hoàn trả số lượng về `CustomerStock` (`return_in`) nếu `is_stock_deducted = true`,
     * đặt `is_stock_deducted = false` rồi soft delete phiếu.
     * =====================================================================
     */
    public function delete(Shipment $shipment, ?int $userId = null): void
    {
        DB::transaction(function () use ($shipment, $userId): void {
            /** @var Shipment $locked */
            $locked = Shipment::query()->with('items')->lockForUpdate()->findOrFail($shipment->id);

            if ($locked->typeEnum() === ShipmentType::ConsignmentDispatch && $locked->is_stock_deducted) {
                $this->guardService->restoreStockForShipment(
                    $locked,
                    $userId,
                    "Hoàn kho do xóa phiếu giao {$locked->shipment_code}",
                );
                $locked->update([
                    'status'            => ShipmentStatus::Pending->value,
                    'is_stock_deducted' => false,
                    'updated_by'        => $userId,
                ]);
            }

            $locked->delete();
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Suy ra `order_id` đại diện nếu toàn bộ dòng hàng thuộc về 1 đơn duy nhất.
     * =====================================================================
     */
    private function resolveSingleOrderIdFromItems(array $resolvedItems): ?int
    {
        $distinctOrderIds = collect($resolvedItems)->pluck('order_id')->filter()->unique()->values();

        return $distinctOrderIds->count() === 1 ? (int) $distinctOrderIds->first() : null;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa mảng cột cập nhật thông tin hành chính và vận đơn của phiếu.
     * =====================================================================
     */
    private function buildUpdatePayload(
        Shipment $locked,
        ShipmentType $nextType,
        ?int $customerId,
        ?int $orderId,
        array $data,
        ?int $userId,
    ): array {
        return array_merge([
            'shipment_type'    => $nextType->value,
            'customer_id'      => $customerId,
            'order_id'         => $orderId,
            'carrier_name'     => array_key_exists('carrier_name', $data) ? $this->guardService->nullableTrim($data['carrier_name']) : $locked->carrier_name,
            'tracking_code'    => array_key_exists('tracking_code', $data) ? $this->guardService->nullableTrim($data['tracking_code']) : $locked->tracking_code,
            'recipient_name'   => array_key_exists('recipient_name', $data) ? $this->guardService->nullableTrim($data['recipient_name']) : $locked->recipient_name,
            'recipient_phone'  => array_key_exists('recipient_phone', $data) ? $this->guardService->nullableTrim($data['recipient_phone']) : $locked->recipient_phone,
            'shipping_address' => array_key_exists('shipping_address', $data) ? $this->guardService->nullableTrim($data['shipping_address']) : $locked->shipping_address,
            'shipping_fee'     => array_key_exists('shipping_fee', $data) ? round(max(0, (float) $data['shipping_fee']), 2) : (float) $locked->shipping_fee,
            'expected_at'      => array_key_exists('expected_at', $data) ? $data['expected_at'] : $locked->expected_at,
            'note'             => array_key_exists('note', $data) ? $this->guardService->nullableTrim($data['note']) : $locked->note,
            'updated_by'       => $userId,
        ], $this->snapshotResolver->resolveForUpdate($locked, $data));
    }
}
