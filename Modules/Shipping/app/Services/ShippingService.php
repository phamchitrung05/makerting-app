<?php

namespace Modules\Shipping\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Contracts\CodeSequenceServiceContract;
use Modules\Core\Services\CodeSequenceService;
use Modules\Customer\Models\Customer;
use Modules\CustomerStock\Services\CustomerStockService;
use Modules\Media\Contracts\MediaUsageServiceContract;
use Modules\Media\Models\MediaAssetUsage;
use Modules\Order\Models\Order;
use Modules\Shipping\Enums\ShipmentStatus;
use Modules\Shipping\Enums\ShipmentType;
use Modules\Shipping\Enums\ShippingMethod;
use Modules\Shipping\Models\Shipment;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service điều phối toàn bộ nghiệp vụ Xuất kho & Giao hàng (`Shipping`).
 * =====================================================================
 *
 * Quản lý tạo/sửa/xóa/chuyển trạng thái phiếu giao hàng, đồng bộ an toàn với
 * `CustomerStockService::deductForShipment()` và `restoreFromShipment()` qua
 * cờ bảo vệ `is_stock_deducted` trong `DB::transaction` + `lockForUpdate()`,
 * đồng bộ slot ảnh chứng từ `shipping.proofs` và tuyệt đối không ghi đè
 * `orders.shipping_fee`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - options() / paginate() / summaryCounts() / findDetail().
 * - create() / update() / updateStatus() / delete().
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Dữ liệu HTTP đã validate từ `ShippingController`.
 * - OUTPUT: Model `Shipment` hoặc cấu trúc phân trang & KPI.
 * =====================================================================
 */
class ShippingService
{
    public function __construct(
        private readonly CustomerStockService $customerStockService,
        private readonly ShipmentItemResolver $itemResolver,
        private readonly ?CodeSequenceServiceContract $sequenceService = null,
    ) {}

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
        return [
            'shipment_types'   => ShipmentType::toOptions(),
            'statuses'         => ShipmentStatus::toOptions(),
            'shipping_methods' => ShippingMethod::toOptions(),
        ];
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
        $query = Shipment::query()
            ->with($this->detailRelations(false))
            ->search($filters['q'] ?? null)
            ->status($filters['status'] ?? null)
            ->shipmentType($filters['shipment_type'] ?? null)
            ->shippingMethod($filters['shipping_method'] ?? null)
            ->forCustomer(isset($filters['customer_id']) ? (int) $filters['customer_id'] : null)
            ->forOrder(isset($filters['order_id']) ? (int) $filters['order_id'] : null)
            ->forCustomerStock(isset($filters['customer_stock_id']) ? (int) $filters['customer_stock_id'] : null);

        $dir = strtolower($sortDesc) === 'asc' ? 'asc' : 'desc';
        if ($sortBy === 'customer_name') {
            $query->orderBy(
                Customer::query()->select('name')->whereColumn('customers.id', 'shipments.customer_id')->limit(1),
                $dir,
            );
        } else {
            $query->orderBy($sortBy, $dir);
        }

        return $query->paginate(max(1, min($perPage, 100)));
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
        $base = Shipment::query()
            ->forCustomer(isset($scopeFilters['customer_id']) ? (int) $scopeFilters['customer_id'] : null)
            ->forOrder(isset($scopeFilters['order_id']) ? (int) $scopeFilters['order_id'] : null)
            ->forCustomerStock(isset($scopeFilters['customer_stock_id']) ? (int) $scopeFilters['customer_stock_id'] : null);

        $rows = (clone $base)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        $counts = [
            'all'        => array_sum(array_map('intval', $rows)),
            'pending'    => (int) ($rows[ShipmentStatus::Pending->value] ?? 0),
            'dispatched' => (int) ($rows[ShipmentStatus::Dispatched->value] ?? 0),
            'shipping'   => (int) ($rows[ShipmentStatus::Shipping->value] ?? 0),
            'delivered'  => (int) ($rows[ShipmentStatus::Delivered->value] ?? 0),
            'returned'   => (int) ($rows[ShipmentStatus::Returned->value] ?? 0),
            'cancelled'  => (int) ($rows[ShipmentStatus::Cancelled->value] ?? 0),
        ];

        $counts['total_shipping_fee'] = (float) (clone $base)
            ->where('status', '!=', ShipmentStatus::Cancelled->value)
            ->sum('shipping_fee');

        return $counts;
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
        $id = $shipment instanceof Shipment ? $shipment->id : $shipment;

        return Shipment::query()->with($this->detailRelations(true))->findOrFail($id);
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

            $resolvedItems = $this->itemResolver->resolveAll(
                $type,
                $customerId,
                $orderId,
                $data['items'] ?? [],
            );

            // Suy ra order_id đại diện nếu toàn bộ các dòng cùng thuộc một đơn hàng duy nhất.
            if ($orderId === null) {
                $distinctOrderIds = collect($resolvedItems)->pluck('order_id')->filter()->unique()->values();
                if ($distinctOrderIds->count() === 1) {
                    $orderId = (int) $distinctOrderIds->first();
                }
            }

            $recipient = $this->resolveRecipientSnapshot($data, $customerId);
            $code = $this->resolveShipmentCode($data['shipment_code'] ?? null);

            /** @var Shipment $shipment */
            $shipment = Shipment::query()->create([
                'shipment_code'     => $code,
                'shipment_type'     => $type->value,
                'customer_id'       => $customerId,
                'order_id'          => $orderId,
                'shipping_method'   => (string) $data['shipping_method'],
                'carrier_name'      => $this->nullableTrim($data['carrier_name'] ?? null),
                'tracking_code'     => $this->nullableTrim($data['tracking_code'] ?? null),
                'recipient_name'    => $recipient['recipient_name'],
                'recipient_phone'   => $recipient['recipient_phone'],
                'shipping_address'  => $recipient['shipping_address'],
                'shipping_fee'      => round(max(0, (float) ($data['shipping_fee'] ?? 0)), 2),
                'status'            => ShipmentStatus::Pending->value,
                'is_stock_deducted' => false,
                'expected_at'       => $data['expected_at'] ?? null,
                'note'              => $this->nullableTrim($data['note'] ?? null),
                'created_by'        => $userId,
                'updated_by'        => $userId,
            ]);

            $shipment->items()->createMany($resolvedItems);
            $this->syncProofs($shipment, $data);

            if ($targetStatus !== ShipmentStatus::Pending) {
                $this->applyStatusTransition($shipment, $targetStatus, $userId, $shipment->note);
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

            if ($locked->is_stock_deducted) {
                if (
                    array_key_exists('shipment_type', $data)
                    && (string) $data['shipment_type'] !== (string) $locked->shipment_type
                ) {
                    throw ValidationException::withMessages([
                        'shipment_type' => ['Phiếu đã trừ kho ký gửi, không thể đổi loại phiếu giao.'],
                    ]);
                }

                if (
                    array_key_exists('customer_id', $data)
                    && (int) ($data['customer_id'] ?? 0) !== (int) ($locked->customer_id ?? 0)
                ) {
                    throw ValidationException::withMessages([
                        'customer_id' => ['Phiếu đã trừ kho ký gửi, không thể đổi sang khách hàng khác.'],
                    ]);
                }

                if (
                    array_key_exists('items', $data)
                    && is_array($data['items'])
                    && $this->itemResolver->itemsChanged($locked, $data['items'])
                ) {
                    throw ValidationException::withMessages([
                        'items' => ['Phiếu đã xuất kho, không thể sửa danh sách sản phẩm. Hãy chuyển sang Hoàn về xưởng hoặc Đã hủy để hoàn kho trước.'],
                    ]);
                }
            }

            $nextType = ShipmentType::from((string) ($data['shipment_type'] ?? $locked->shipment_type));
            $customerId = array_key_exists('customer_id', $data)
                ? (! empty($data['customer_id']) ? (int) $data['customer_id'] : null)
                : $locked->customer_id;
            $orderId = array_key_exists('order_id', $data)
                ? (! empty($data['order_id']) ? (int) $data['order_id'] : null)
                : $locked->order_id;

            if (
                ! $locked->is_stock_deducted
                && array_key_exists('items', $data)
                && is_array($data['items'])
            ) {
                $resolvedItems = $this->itemResolver->resolveAll($nextType, $customerId, $orderId, $data['items']);
                $locked->items()->delete();
                $locked->items()->createMany($resolvedItems);

                if ($orderId === null) {
                    $distinctOrderIds = collect($resolvedItems)->pluck('order_id')->filter()->unique()->values();
                    if ($distinctOrderIds->count() === 1) {
                        $orderId = (int) $distinctOrderIds->first();
                    }
                }
            }

            $updatePayload = [
                'shipment_type'    => $nextType->value,
                'customer_id'      => $customerId,
                'order_id'         => $orderId,
                'shipping_method'  => (string) ($data['shipping_method'] ?? $locked->shipping_method),
                'carrier_name'     => array_key_exists('carrier_name', $data) ? $this->nullableTrim($data['carrier_name']) : $locked->carrier_name,
                'tracking_code'    => array_key_exists('tracking_code', $data) ? $this->nullableTrim($data['tracking_code']) : $locked->tracking_code,
                'recipient_name'   => array_key_exists('recipient_name', $data) ? $this->nullableTrim($data['recipient_name']) : $locked->recipient_name,
                'recipient_phone'  => array_key_exists('recipient_phone', $data) ? $this->nullableTrim($data['recipient_phone']) : $locked->recipient_phone,
                'shipping_address' => array_key_exists('shipping_address', $data) ? $this->nullableTrim($data['shipping_address']) : $locked->shipping_address,
                'shipping_fee'     => array_key_exists('shipping_fee', $data) ? round(max(0, (float) $data['shipping_fee']), 2) : (float) $locked->shipping_fee,
                'expected_at'      => array_key_exists('expected_at', $data) ? $data['expected_at'] : $locked->expected_at,
                'note'             => array_key_exists('note', $data) ? $this->nullableTrim($data['note']) : $locked->note,
                'updated_by'       => $userId,
            ];

            $locked->update($updatePayload);
            $this->syncProofs($locked, $data);

            if (array_key_exists('status', $data) && $data['status'] !== null) {
                $targetStatus = ShipmentStatus::from((string) $data['status']);
                $this->applyStatusTransition($locked, $targetStatus, $userId, $locked->note);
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
                $metaUpdates['carrier_name'] = $this->nullableTrim($extra['carrier_name']);
            }
            if (array_key_exists('tracking_code', $extra) && $extra['tracking_code'] !== null) {
                $metaUpdates['tracking_code'] = $this->nullableTrim($extra['tracking_code']);
            }
            $note = array_key_exists('note', $extra) ? $this->nullableTrim($extra['note']) : null;
            if ($note !== null) {
                $metaUpdates['note'] = $note;
            }
            $locked->update($metaUpdates);

            $this->applyStatusTransition($locked, $targetStatus, $userId, $note ?? $locked->note);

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
                $this->restoreStockForShipment(
                    $locked,
                    $userId,
                    "Hoàn kho do xóa phiếu giao {$locked->shipment_code}",
                );
                $locked->update([
                    'status'            => ShipmentStatus::Cancelled->value,
                    'is_stock_deducted' => false,
                    'cancelled_at'      => $locked->cancelled_at ?? now(),
                    'updated_by'        => $userId,
                ]);
            }

            $locked->delete();
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Điều phối chuyển trạng thái + cờ `is_stock_deducted` chống trừ/hoàn 2 lần.
     * =====================================================================
     *
     * INPUT: Shipment $locked, ShipmentStatus $targetStatus, ?int $userId, ?string $note.
     * OUTPUT: void.
     * SIDE EFFECT: Gọi `CustomerStockService::deductForShipment()` hoặc `restoreFromShipment()`
     * khi đi qua ranh giới `pending` <-> `stock-holding` <-> `returned`/`cancelled`.
     * =====================================================================
     */
    private function applyStatusTransition(
        Shipment $locked,
        ShipmentStatus $targetStatus,
        ?int $userId,
        ?string $note = null,
    ): void {
        $isConsignment = $locked->typeEnum() === ShipmentType::ConsignmentDispatch;

        if ($locked->is_stock_deducted && $targetStatus === ShipmentStatus::Pending) {
            throw ValidationException::withMessages([
                'status' => ['Phiếu đã xuất kho không thể đưa về Chờ xuất kho; hãy chọn Hoàn về xưởng hoặc Đã hủy để hoàn kho.'],
            ]);
        }

        // 1) Chuyển từ chưa trừ kho sang nhóm giữ/đã xuất kho -> trừ CustomerStock đúng 1 lần.
        if ($isConsignment && ! $locked->is_stock_deducted && $targetStatus->isStockHolding()) {
            $this->deductStockForShipment($locked, $userId, $note);
            $locked->is_stock_deducted = true;
        }

        // 2) Chuyển từ đã trừ kho sang Hoàn về xưởng hoặc Đã hủy -> hoàn nhập CustomerStock đúng 1 lần.
        if ($isConsignment && $locked->is_stock_deducted && $targetStatus->isRestorableTerminal()) {
            $actionLabel = $targetStatus === ShipmentStatus::Returned ? 'hoàn hàng về xưởng' : 'hủy phiếu';
            $this->restoreStockForShipment(
                $locked,
                $userId,
                $note ?: "Hoàn kho do {$actionLabel} ({$locked->shipment_code})",
            );
            $locked->is_stock_deducted = false;
        }

        $now = now();
        $locked->status = $targetStatus->value;
        $locked->updated_by = $userId;

        if ($targetStatus->isStockHolding() && $locked->dispatched_at === null) {
            $locked->dispatched_at = $now;
        }
        if ($targetStatus === ShipmentStatus::Delivered && $locked->delivered_at === null) {
            $locked->delivered_at = $now;
        }
        if ($targetStatus === ShipmentStatus::Returned) {
            $locked->returned_at = $now;
        }
        if ($targetStatus === ShipmentStatus::Cancelled) {
            $locked->cancelled_at = $now;
        }

        $locked->save();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trừ từng dòng sản phẩm của phiếu khỏi `CustomerStock`.
     * =====================================================================
     *
     * INPUT: Shipment $shipment, ?int $userId, ?string $note.
     * OUTPUT: void.
     * SIDE EFFECT: Gọi `CustomerStockService::deductForShipment()` cho từng `ShipmentItem`.
     * =====================================================================
     */
    private function deductStockForShipment(Shipment $shipment, ?int $userId, ?string $note = null): void
    {
        $items = $shipment->relationLoaded('items') ? $shipment->items : $shipment->items()->get();
        foreach ($items as $item) {
            if (! $item->customer_stock_id) {
                continue;
            }

            $this->customerStockService->deductForShipment(
                (int) $item->customer_stock_id,
                (int) $item->quantity,
                'shipment',
                (int) $shipment->id,
                $note ?: "Xuất kho theo phiếu {$shipment->shipment_code}",
                $userId,
            );
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Hoàn nhập toàn bộ dòng đã xuất của phiếu về lại `CustomerStock`.
     * =====================================================================
     *
     * INPUT: Shipment $shipment, ?int $userId, ?string $note.
     * OUTPUT: void.
     * SIDE EFFECT: Gọi `CustomerStockService::restoreFromShipment()` cho từng `ShipmentItem`.
     * =====================================================================
     */
    private function restoreStockForShipment(Shipment $shipment, ?int $userId, ?string $note = null): void
    {
        $items = $shipment->relationLoaded('items') ? $shipment->items : $shipment->items()->get();
        foreach ($items as $item) {
            if (! $item->customer_stock_id) {
                continue;
            }

            $this->customerStockService->restoreFromShipment(
                (int) $item->customer_stock_id,
                (int) $item->quantity,
                'shipment',
                (int) $shipment->id,
                $note ?: "Hoàn nhập kho từ phiếu {$shipment->shipment_code}",
                $userId,
            );
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Gợi ý thông tin người nhận mặc định từ `Customer` nếu chưa nhập.
     * =====================================================================
     *
     * INPUT: array $data, ?int $customerId.
     * OUTPUT: array{recipient_name: ?string, recipient_phone: ?string, shipping_address: ?string}.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    private function resolveRecipientSnapshot(array $data, ?int $customerId): array
    {
        $name = $this->nullableTrim($data['recipient_name'] ?? null);
        $phone = $this->nullableTrim($data['recipient_phone'] ?? null);
        $address = $this->nullableTrim($data['shipping_address'] ?? null);

        if ($customerId !== null && ($name === null || $phone === null || $address === null)) {
            $customer = Customer::query()->find($customerId);
            if ($customer !== null) {
                $name ??= $this->nullableTrim($customer->name);
                $phone ??= $this->nullableTrim($customer->phone);
                $address ??= $this->nullableTrim($customer->address);
            }
        }

        return [
            'recipient_name'   => $name,
            'recipient_phone'  => $phone,
            'shipping_address' => $address,
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Sinh mã phiếu giao hàng duy nhất dạng `SHIP-DDMMYY-001` qua bảng `code_sequences`.
     * =====================================================================
     *
     * INPUT: ?string $requestedCode.
     * OUTPUT: string.
     * SIDE EFFECT: Cấp phát số thứ tự tăng dần theo ngày (`scope = 'shipment_code'`).
     * =====================================================================
     */
    private function resolveShipmentCode(?string $requestedCode): string
    {
        $clean = strtoupper(trim((string) $requestedCode));
        if ($clean !== '') {
            return $clean;
        }

        $prefix = 'SHIP-' . now()->format('dmy') . '-';
        $sequence = $this->resolveSequenceService();

        if ($sequence !== null) {
            do {
                $candidate = $sequence->nextFormatted(
                    scope: 'shipment_code',
                    prefix: $prefix,
                    padLength: 3,
                    seedResolver: fn (): int => $this->maxDailySuffixForPrefix($prefix),
                );
            } while (Shipment::withTrashed()->where('shipment_code', $candidate)->exists());

            return $candidate;
        }

        $nextSeq = $this->maxDailySuffixForPrefix($prefix) + 1;
        do {
            $candidate = $prefix . str_pad((string) $nextSeq, 3, '0', STR_PAD_LEFT);
            $nextSeq++;
        } while (Shipment::withTrashed()->where('shipment_code', $candidate)->exists());

        return $candidate;
    }

    /**
     * CHỨC NĂNG: Tìm số thứ tự lớn nhất hiện có trong ngày của tiền tố `SHIP-DDMMYY-` để seed sequence lần đầu.
     */
    private function maxDailySuffixForPrefix(string $prefix): int
    {
        $existingCodes = Shipment::withTrashed()
            ->where('shipment_code', 'like', $prefix . '%')
            ->pluck('shipment_code');

        $maxSeq = 0;
        foreach ($existingCodes as $code) {
            $suffix = substr((string) $code, strlen($prefix));
            if (ctype_digit($suffix)) {
                $maxSeq = max($maxSeq, (int) $suffix);
            }
        }

        return $maxSeq;
    }

    /**
     * CHỨC NĂNG: Resolve `CodeSequenceServiceContract` từ container hoặc fallback `CodeSequenceService`.
     */
    private function resolveSequenceService(): ?CodeSequenceServiceContract
    {
        if ($this->sequenceService !== null) {
            return $this->sequenceService;
        }

        if (app()->bound(CodeSequenceServiceContract::class)) {
            return app(CodeSequenceServiceContract::class);
        }

        return class_exists(CodeSequenceService::class) ? new CodeSequenceService() : null;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đồng bộ danh sách ảnh/biên bản đính kèm vào slot `shipping.proofs`.
     * =====================================================================
     *
     * INPUT: Shipment $shipment, array $data.
     * OUTPUT: void.
     * SIDE EFFECT: Cập nhật `media_asset_usages` thông qua `HasMediaSlots`.
     * =====================================================================
     */
    private function syncProofs(Shipment $shipment, array $data): void
    {
        if (
            ! array_key_exists('proof_media_ids', $data)
            || ! is_array($data['proof_media_ids'])
            || ! interface_exists(MediaUsageServiceContract::class)
            || ! app()->bound(MediaUsageServiceContract::class)
        ) {
            return;
        }

        $ids = array_values(array_unique(array_filter(
            array_map('intval', $data['proof_media_ids']),
            fn (int $id) => $id > 0,
        )));

        if ($ids === []) {
            $shipment->detachAllMedia('proofs');

            return;
        }

        $shipment->syncMedia($ids, 'proofs');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả danh sách quan hệ Eloquent cần eager-load cho danh sách / chi tiết.
     * =====================================================================
     *
     * INPUT: bool $includeMediaAndOrder (`true` cho màn chi tiết, `false` cho bảng danh sách).
     * OUTPUT: array<int, string>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    private function detailRelations(bool $includeMediaAndOrder): array
    {
        $relations = [
            'customer:id,name,phone,address',
            'order:id,order_code,order_type,status',
            'items.customerStock:id,stock_code,remaining_qty,status',
            'items.order:id,order_code',
            'creator:id,name',
        ];

        if ($includeMediaAndOrder && class_exists(MediaAssetUsage::class)) {
            $relations[] = 'proofUsages.mediaAsset.media';
        }

        return $relations;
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
