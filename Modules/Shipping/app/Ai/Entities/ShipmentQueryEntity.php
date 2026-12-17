<?php

namespace Modules\Shipping\Ai\Entities;

use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Contracts\QueryableEntityContract;
use Modules\Core\DTOs\QueryEntityRequestDto;
use Modules\Shipping\Models\Shipment;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo nguồn dữ liệu đọc `shipping` cho
 * Universal Data Query Tool (`studio.query_data`).
 * =====================================================================
 *
 * Cho phép AI Agent tra cứu các đợt xuất kho ký gửi và giao hàng theo mã
 * phiếu (`SHIP-...`), mã vận đơn (`tracking_code`), khách hàng, đơn hàng
 * hoặc lô kho ký gửi (`customer_stock_id`), kèm chi tiết dòng hàng `items`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - entity() / module() / label() / description() / requiredPermission().
 * - allowedFields() / defaultFields() / allowedFilters() / allowedIncludes() / allowedSorts().
 * - executeQuery(QueryEntityRequestDto $request): thực thi truy vấn & map kết quả sạch.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `QueryEntityRequestDto` từ `StudioDataQueryExecutor`.
 * - OUTPUT: Danh sách đợt giao hàng `list<array<string, mixed>>`.
 * =====================================================================
 */
class ShipmentQueryEntity implements QueryableEntityContract
{
    public const ENTITY_KEY = 'shipping';

    /**
     * CHỨC NĂNG: Trả khóa entity `'shipping'`.
     * INPUT: Không có. OUTPUT: string.
     */
    public function entity(): string
    {
        return self::ENTITY_KEY;
    }

    /**
     * CHỨC NĂNG: Trả slug module sở hữu `'shipping'`.
     * INPUT: Không có. OUTPUT: string.
     */
    public function module(): string
    {
        return 'shipping';
    }

    /**
     * CHỨC NĂNG: Trả nhãn tiếng Việt hiển thị trên AiAgentStudio.
     * INPUT: Không có. OUTPUT: string.
     */
    public function label(): string
    {
        return 'Vận chuyển & Đợt xuất hàng (Shipping)';
    }

    /**
     * CHỨC NĂNG: Trả mô tả phạm vi tra cứu vận chuyển cho Agent.
     * INPUT: Không có. OUTPUT: string.
     */
    public function description(): string
    {
        return 'Tra cứu các đợt xuất kho ký gửi hoặc giao đơn hàng: mã phiếu SHP, trạng thái vận chuyển, đơn vị giao/mã vận đơn, người nhận, cước phí và chi tiết sản phẩm từng đợt.';
    }

    /**
     * CHỨC NĂNG: Trả quyền Spatie bắt buộc (`shipping.view`).
     * INPUT: Không có. OUTPUT: ?string.
     */
    public function requiredPermission(): ?string
    {
        return 'shipping.view';
    }

    /**
     * CHỨC NĂNG: Khai báo whitelist trường được phép đọc cho AI Agent.
     * INPUT: Không có. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedFields(): array
    {
        return [
            'id'                    => 'ID phiếu giao hàng',
            'shipment_code'         => 'Mã phiếu giao (SHP-...)',
            'shipment_type'         => 'Loại phiếu: consignment_dispatch, direct_order',
            'shipment_type_label'   => 'Nhãn loại phiếu tiếng Việt',
            'customer_id'           => 'ID khách hàng',
            'customer_name'         => 'Tên khách hàng',
            'customer_phone'        => 'Số điện thoại khách hàng',
            'order_id'              => 'ID đơn hàng chính liên kết',
            'order_code'            => 'Mã đơn hàng (ORD-...)',
            'shipping_method'       => 'Mã hình thức giao (VD: express, local_courier, freight, pickup hoặc mã mở rộng)',
            'shipping_method_id'    => 'ID danh mục phương thức vận chuyển',
            'shipping_method_label' => 'Tên phương thức vận chuyển tiếng Việt',
            'shipping_driver_id'    => 'ID hồ sơ tài xế / nhà xe',
            'driver_name'           => 'Tên tài xế / nhà xe (snapshot chuyến giao)',
            'driver_phone'          => 'SĐT tài xế / nhà xe (snapshot chuyến giao)',
            'driver_vehicle_plate'  => 'Biển số xe giao hàng (snapshot chuyến giao)',
            'carrier_name'          => 'Đơn vị vận chuyển / Chành xe',
            'tracking_code'         => 'Mã vận đơn / Số xe',
            'recipient_name'        => 'Tên người nhận chuyến này',
            'recipient_phone'       => 'SĐT người nhận chuyến này',
            'shipping_address'      => 'Địa chỉ giao hàng chuyến này',
            'shipping_fee'          => 'Cước phí vận chuyển riêng của đợt giao (VNĐ)',
            'status'                => 'Mã trạng thái: pending, dispatched, shipping, delivered, returned, cancelled',
            'status_label'          => 'Nhãn trạng thái tiếng Việt',
            'is_stock_deducted'     => 'Đã trừ tồn kho ký gửi hay chưa (bool)',
            'items_count'           => 'Số dòng sản phẩm trong phiếu',
            'total_quantity'        => 'Tổng số lượng sản phẩm xuất đợt này',
            'expected_at'           => 'Thời gian dự kiến giao',
            'dispatched_at'         => 'Thời điểm xuất kho',
            'delivered_at'          => 'Thời điểm giao thành công',
            'returned_at'           => 'Thời điểm hoàn về xưởng',
            'cancelled_at'          => 'Thời điểm hủy phiếu',
            'note'                  => 'Ghi chú đợt giao hàng',
            'created_at'            => 'Thời điểm tạo phiếu',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo bộ trường mặc định khi AI không chỉ định `fields`.
     * INPUT: Không có. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function defaultFields(): array
    {
        return [
            'id',
            'shipment_code',
            'shipment_type_label',
            'customer_name',
            'order_code',
            'shipping_method_label',
            'driver_name',
            'driver_phone',
            'driver_vehicle_plate',
            'carrier_name',
            'tracking_code',
            'recipient_name',
            'recipient_phone',
            'shipping_fee',
            'status_label',
            'total_quantity',
            'dispatched_at',
            'delivered_at',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo các khóa lọc hợp lệ cho phiếu giao hàng.
     * INPUT: Không có. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedFilters(): array
    {
        return [
            'status'            => 'Lọc trạng thái: pending, dispatched, shipping, delivered, returned, cancelled',
            'shipment_type'     => 'Lọc loại: consignment_dispatch (xuất kho ký gửi), direct_order (giao đơn 1 lần)',
            'shipping_method'   => 'Lọc hình thức: express, local_courier, freight, pickup',
            'shipment_code'      => 'Lọc chính xác theo mã phiếu SHP-...',
            'tracking_code'      => 'Lọc theo mã vận đơn',
            'shipping_driver_id' => 'Lọc theo ID tài xế / nhà xe',
            'driver_keyword'     => 'Tìm theo tên tài xế, SĐT tài xế hoặc biển số xe',
            'customer_id'        => 'Lọc theo ID khách hàng',
            'customer_phone'    => 'Lọc theo số điện thoại khách hàng hoặc người nhận',
            'order_id'          => 'Lọc các đợt giao gắn với ID đơn hàng',
            'customer_stock_id' => 'Lọc các đợt giao có xuất từ ID lô kho ký gửi cụ thể',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo quan hệ `includes` hỗ trợ (`items`, `customer`, `order`).
     * INPUT: Không có. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedIncludes(): array
    {
        return [
            'items'    => 'Chi tiết các dòng sản phẩm & số lượng xuất trong đợt giao này',
            'customer' => 'Thông tin hồ sơ khách hàng liên kết',
            'order'    => 'Thông tin đơn hàng nguồn gắn với phiếu giao',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo danh sách cột cho phép sắp xếp.
     * INPUT: Không có. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function allowedSorts(): array
    {
        return ['id', 'shipping_fee', 'expected_at', 'dispatched_at', 'delivered_at', 'created_at'];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thực thi truy vấn các đợt giao hàng và ánh xạ kết quả sạch.
     * =====================================================================
     *
     * INPUT: QueryEntityRequestDto $request.
     * OUTPUT: list<array<string, mixed>>.
     * SIDE EFFECT: Chỉ đọc DB.
     * =====================================================================
     */
    public function executeQuery(QueryEntityRequestDto $request): array
    {
        $eager = ['items'];
        $needsCustomer = $request->hasInclude('customer')
            || array_intersect($request->fields, ['customer_name', 'customer_phone']) !== [];
        if ($needsCustomer) {
            $eager[] = 'customer:id,name,phone,address';
        }

        $needsOrder = $request->hasInclude('order')
            || array_intersect($request->fields, ['order_code']) !== [];
        if ($needsOrder) {
            $eager[] = 'order:id,order_code,order_type,status';
        }

        if (array_intersect($request->fields, ['shipping_method_label', 'shipping_method']) !== []) {
            $eager[] = 'shippingMethodConfig:id,code,name,group_type';
        }

        $query = Shipment::query()->with($eager);

        if ($request->id !== null && $request->id !== '') {
            $query->whereKey((int) $request->id);
        } elseif ($request->code !== null && trim($request->code) !== '') {
            $query->where('shipment_code', strtoupper(trim($request->code)));
        } else {
            if ($request->keyword !== null && trim($request->keyword) !== '') {
                $query->search($request->keyword);
            }

            if ($status = trim((string) $request->filter('status', ''))) {
                $query->status($status);
            }
            if ($type = trim((string) $request->filter('shipment_type', ''))) {
                $query->shipmentType($type);
            }
            if ($method = trim((string) $request->filter('shipping_method', ''))) {
                $query->shippingMethod($method);
            }
            if ($shipCode = trim((string) $request->filter('shipment_code', ''))) {
                $query->where('shipment_code', strtoupper($shipCode));
            }
            if ($tracking = trim((string) $request->filter('tracking_code', ''))) {
                $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $tracking);
                $query->whereRaw("tracking_code LIKE ? ESCAPE '!'", ["%{$escaped}%"]);
            }

            $customerId = (int) $request->filter('customer_id', 0);
            if ($customerId > 0) {
                $query->forCustomer($customerId);
            }

            if ($phone = trim((string) $request->filter('customer_phone', ''))) {
                $escapedPhone = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $phone);
                $query->where(static function (Builder $sub) use ($escapedPhone): void {
                    $sub->whereRaw("recipient_phone LIKE ? ESCAPE '!'", ["%{$escapedPhone}%"])
                        ->orWhereHas('customer', static function (Builder $cq) use ($escapedPhone): void {
                            $cq->whereRaw("phone LIKE ? ESCAPE '!'", ["%{$escapedPhone}%"]);
                        });
                });
            }

            $orderId = (int) $request->filter('order_id', 0);
            if ($orderId > 0) {
                $query->forOrder($orderId);
            }

            $stockId = (int) $request->filter('customer_stock_id', 0);
            if ($stockId > 0) {
                $query->forCustomerStock($stockId);
            }

            $driverId = (int) $request->filter('shipping_driver_id', 0);
            if ($driverId > 0) {
                $query->where('shipping_driver_id', $driverId);
            }

            if ($driverKw = trim((string) $request->filter('driver_keyword', ''))) {
                $escapedDriver = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $driverKw);
                $likeDriver = "%{$escapedDriver}%";
                $query->where(static function (Builder $sub) use ($likeDriver): void {
                    $sub->whereRaw("driver_name LIKE ? ESCAPE '!'", [$likeDriver])
                        ->orWhereRaw("driver_phone LIKE ? ESCAPE '!'", [$likeDriver])
                        ->orWhereRaw("driver_vehicle_plate LIKE ? ESCAPE '!'", [$likeDriver]);
                });
            }
        }

        $this->applySort($query, $request->sort);

        return $query
            ->limit(max(1, $request->limit))
            ->get()
            ->map(fn (Shipment $shipment): array => $this->mapRow($shipment, $request))
            ->values()
            ->all();
    }

    /**
     * CHỨC NĂNG: Áp dụng thứ tự sắp xếp hợp lệ (mặc định `id DESC`).
     * INPUT: Builder $query, ?string $sort. OUTPUT: void.
     */
    protected function applySort(Builder $query, ?string $sort): void
    {
        if ($sort === null || trim($sort) === '') {
            $query->latest('id');

            return;
        }

        $desc = str_starts_with($sort, '-');
        $col = ltrim($sort, '-');
        $query->orderBy($col, $desc ? 'desc' : 'asc');
    }

    /**
     * CHỨC NĂNG: Ánh xạ model `Shipment` sang mảng kết quả sạch theo `fields` & `includes`.
     * INPUT: Shipment $shipment, QueryEntityRequestDto $request. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    protected function mapRow(Shipment $shipment, QueryEntityRequestDto $request): array
    {
        $fields = array_flip($request->fields);
        $typeEnum = $shipment->typeEnum();
        $methodEnum = $shipment->methodEnum();
        $statusEnum = $shipment->statusEnum();
        $customer = $shipment->relationLoaded('customer') ? $shipment->customer : null;
        $order = $shipment->relationLoaded('order') ? $shipment->order : null;
        $methodConfig = $shipment->relationLoaded('shippingMethodConfig') ? $shipment->shippingMethodConfig : null;
        $shippingMethodCode = (string) ($shipment->shipping_method ?: ($methodConfig?->code ?? $methodEnum->value));
        $shippingMethodLabel = $methodConfig?->name ?? $methodEnum->label();

        $all = [
            'id'                    => (int) $shipment->id,
            'shipment_code'         => $shipment->shipment_code,
            'shipment_type'         => $typeEnum->value,
            'shipment_type_label'   => $typeEnum->label(),
            'customer_id'           => $shipment->customer_id,
            'customer_name'         => $customer?->name,
            'customer_phone'        => $customer?->phone,
            'order_id'              => $shipment->order_id,
            'order_code'            => $order?->order_code,
            'shipping_method'       => $shippingMethodCode,
            'shipping_method_id'    => $shipment->shipping_method_id,
            'shipping_method_label' => $shippingMethodLabel,
            'shipping_driver_id'    => $shipment->shipping_driver_id,
            'driver_name'           => $shipment->driver_name,
            'driver_phone'          => $shipment->driver_phone,
            'driver_vehicle_plate'  => $shipment->driver_vehicle_plate,
            'carrier_name'          => $shipment->carrier_name,
            'tracking_code'         => $shipment->tracking_code,
            'recipient_name'        => $shipment->recipient_name,
            'recipient_phone'       => $shipment->recipient_phone,
            'shipping_address'      => $shipment->shipping_address,
            'shipping_fee'          => (float) $shipment->shipping_fee,
            'status'                => $statusEnum->value,
            'status_label'          => $statusEnum->label(),
            'is_stock_deducted'     => (bool) $shipment->is_stock_deducted,
            'items_count'           => $shipment->items->count(),
            'total_quantity'        => (int) $shipment->items->sum('quantity'),
            'expected_at'           => $shipment->expected_at?->toIso8601String(),
            'dispatched_at'         => $shipment->dispatched_at?->toIso8601String(),
            'delivered_at'          => $shipment->delivered_at?->toIso8601String(),
            'returned_at'           => $shipment->returned_at?->toIso8601String(),
            'cancelled_at'          => $shipment->cancelled_at?->toIso8601String(),
            'note'                  => $shipment->note,
            'created_at'            => $shipment->created_at?->toIso8601String(),
        ];

        $row = array_intersect_key($all, $fields);

        if ($request->hasInclude('items')) {
            $row['items'] = $shipment->items->map(static fn ($item): array => [
                'id'                => (int) $item->id,
                'customer_stock_id' => $item->customer_stock_id,
                'order_id'          => $item->order_id,
                'product_name'      => $item->product_name,
                'variant_name'      => $item->variant_name,
                'sku'               => $item->sku,
                'unit'              => $item->unit,
                'quantity'          => (int) $item->quantity,
                'note'              => $item->note,
            ])->values()->all();
        }

        if ($request->hasInclude('customer') && $customer !== null) {
            $row['customer'] = [
                'id'      => (int) $customer->id,
                'name'    => $customer->name,
                'phone'   => $customer->phone,
                'address' => $customer->address,
            ];
        }

        if ($request->hasInclude('order') && $order !== null) {
            $row['order'] = [
                'id'         => (int) $order->id,
                'order_code' => $order->order_code,
                'order_type' => $order->order_type,
                'status'     => $order->status,
            ];
        }

        return $row;
    }
}
