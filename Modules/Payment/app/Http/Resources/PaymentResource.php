<?php

namespace Modules\Payment\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Media\Models\MediaAssetUsage;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: API Resource chuẩn hóa bản ghi giao dịch thanh toán (`Payment`).
 * =====================================================================
 *
 * Trả đầy đủ thông tin giao dịch, nhãn/màu/icon từ các Enum, thông tin đơn hàng,
 * khách hàng, mã đợt giao `shipment_code` (nếu có qua map truyền vào) và danh
 * sách ảnh bill/phiếu thu `receipts` + `receipt_media_ids`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - toArray(Request $request): chuẩn hóa JSON giao dịch thanh toán.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Model `Payment` (+ optional `$shipmentCodeMap` truyền từ Controller).
 * - OUTPUT: Mảng JSON chuẩn xác cho Admin SPA.
 * =====================================================================
 */
class PaymentResource extends JsonResource
{
    /** @var array<int, string> */
    private array $shipmentCodeMap;

    public function __construct(mixed $resource, array $shipmentCodeMap = [])
    {
        parent::__construct($resource);
        $this->shipmentCodeMap = $shipmentCodeMap;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuyển model `Payment` sang mảng JSON cho Admin SPA.
     * =====================================================================
     *
     * INPUT: Request $request.
     * OUTPUT: array<string, mixed>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function toArray(Request $request): array
    {
        $typeEnum = $this->typeEnum();
        $methodEnum = $this->methodEnum();
        $statusEnum = $this->statusEnum();

        $receiptUsages = $this->resource->relationLoaded('receiptUsages')
            ? $this->receiptUsages
            : (class_exists(MediaAssetUsage::class)
                ? $this->receiptUsages()->with('mediaAsset.media')->get()
                : collect());

        $receiptItems = $receiptUsages
            ->map(function ($usage) {
                $asset = $usage?->mediaAsset;
                if (! $asset) {
                    return null;
                }

                return MediaItemDto::fromModel($asset)->toArray();
            })
            ->filter()
            ->values();

        $shipmentId = $this->shipment_id ? (int) $this->shipment_id : null;
        $order = $this->whenLoaded('order');

        return [
            'id'                     => $this->id,
            'payment_code'           => $this->payment_code,
            'order_id'               => $this->order_id,
            'order_code'             => $order?->order_code,
            'order_total_amount'     => $order ? (float) $order->total_amount : null,
            'order_paid_amount'      => $order ? (float) $order->paid_amount : null,
            'order_payment_status'   => $order?->payment_status,
            'customer_id'            => $this->customer_id,
            'customer_name'          => $this->whenLoaded('customer', fn () => $this->customer?->name),
            'customer_phone'         => $this->whenLoaded('customer', fn () => $this->customer?->phone),
            'shipment_id'            => $shipmentId,
            'shipment_code'          => $shipmentId ? ($this->shipmentCodeMap[$shipmentId] ?? null) : null,
            'transaction_type'       => $typeEnum->value,
            'transaction_type_label' => $typeEnum->label(),
            'transaction_type_color' => $typeEnum->color(),
            'transaction_type_icon'  => $typeEnum->icon(),
            'method'                 => $methodEnum->value,
            'method_label'           => $methodEnum->label(),
            'method_color'           => $methodEnum->color(),
            'method_icon'            => $methodEnum->icon(),
            'amount'                 => (float) $this->amount,
            'status'                 => $statusEnum->value,
            'status_label'           => $statusEnum->label(),
            'status_color'           => $statusEnum->color(),
            'status_icon'            => $statusEnum->icon(),
            'reference_code'         => $this->reference_code,
            'paid_at'                => $this->paid_at?->toIso8601String(),
            'note'                   => $this->note,
            'receipt_media_ids'      => $receiptItems->pluck('id')->values()->all(),
            'receipts'               => $receiptItems->values()->all(),
            'created_by'             => $this->created_by,
            'creator_name'           => $this->whenLoaded('creator', fn () => $this->creator?->name),
            'confirmed_by'           => $this->confirmed_by,
            'confirmer_name'         => $this->whenLoaded('confirmer', fn () => $this->confirmer?->name),
            'created_at'             => $this->created_at?->toIso8601String(),
            'updated_at'             => $this->updated_at?->toIso8601String(),
        ];
    }
}
