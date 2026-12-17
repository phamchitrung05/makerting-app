<?php

namespace Modules\Shipping\Services;

use Illuminate\Validation\ValidationException;
use Modules\Core\Contracts\CodeSequenceServiceContract;
use Modules\Core\Services\CodeSequenceService;
use Modules\Customer\Models\Customer;
use Modules\CustomerStock\Services\CustomerStockService;
use Modules\Media\Contracts\MediaUsageServiceContract;
use Modules\Shipping\Enums\ShipmentStatus;
use Modules\Shipping\Enums\ShipmentType;
use Modules\Shipping\Models\Shipment;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service bảo vệ toàn vẹn sổ cái kho, chuyển trạng thái & sinh mã phiếu `Shipping`.
 * =====================================================================
 *
 * Tập trung toàn bộ quy tắc ràng buộc an toàn cho `Shipment`:
 * - Chặn sửa `shipment_type`, `customer_id`, `items` khi `is_stock_deducted = true`.
 * - Điều phối trừ kho (`stock_out`) hoặc hoàn kho (`return_in`) đúng 1 lần theo `is_stock_deducted`.
 * - Sinh mã `SHIP-DDMMYY-001` qua `CodeSequenceService` và đồng bộ slot ảnh `shipping.proofs`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - assertMutableBeforeUpdate() / applyStatusTransition().
 * - deductStockForShipment() / restoreStockForShipment().
 * - resolveRecipientSnapshot() / resolveShipmentCode() / syncProofs() / nullableTrim().
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Model `Shipment` đang khóa trong `DB::transaction` và payload từ `ShippingService`.
 * - OUTPUT: Trạng thái kho/phiếu giao nhất quán hoặc `ValidationException` nếu vi phạm quy tắc.
 * =====================================================================
 */
class ShippingGuardService
{
    public function __construct(
        private readonly CustomerStockService $customerStockService,
        private readonly ShipmentItemResolver $itemResolver,
        private readonly ?CodeSequenceServiceContract $sequenceService = null,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra khóa bảo vệ không cho sửa nguồn/dòng hàng khi phiếu đã trừ kho ký gửi.
     * =====================================================================
     *
     * INPUT: Shipment $locked, array $data.
     * OUTPUT: void.
     * SIDE EFFECT: Throw `ValidationException` nếu cố tình đổi loại phiếu, khách hoặc sản phẩm sau khi xuất kho.
     * =====================================================================
     */
    public function assertMutableBeforeUpdate(Shipment $locked, array $data): void
    {
        if (! $locked->is_stock_deducted) {
            return;
        }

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
    public function applyStatusTransition(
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
    public function deductStockForShipment(Shipment $shipment, ?int $userId, ?string $note = null): void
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
    public function restoreStockForShipment(Shipment $shipment, ?int $userId, ?string $note = null): void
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
    public function resolveRecipientSnapshot(array $data, ?int $customerId): array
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
    public function resolveShipmentCode(?string $requestedCode): string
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
     * =====================================================================
     * CHỨC NĂNG: Đồng bộ danh sách ảnh/biên bản đính kèm vào slot `shipping.proofs`.
     * =====================================================================
     *
     * INPUT: Shipment $shipment, array $data.
     * OUTPUT: void.
     * SIDE EFFECT: Cập nhật `media_asset_usages` thông qua `HasMediaSlots`.
     * =====================================================================
     */
    public function syncProofs(Shipment $shipment, array $data): void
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
     * CHỨC NĂNG: Cắt khoảng trắng đầu cuối và trả về `null` nếu chuỗi rỗng.
     * =====================================================================
     *
     * INPUT: mixed $value.
     * OUTPUT: ?string.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function nullableTrim(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tìm số thứ tự lớn nhất hiện có trong ngày của tiền tố `SHIP-DDMMYY-` để seed sequence lần đầu.
     * =====================================================================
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
     * =====================================================================
     * CHỨC NĂNG: Resolve `CodeSequenceServiceContract` từ container hoặc fallback `CodeSequenceService`.
     * =====================================================================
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
}
