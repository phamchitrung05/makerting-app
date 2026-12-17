<?php

namespace Modules\Order\Ai\Entities;

use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Contracts\QueryableEntityContract;
use Modules\Core\DTOs\QueryEntityRequestDto;
use Modules\Order\Models\Order;
use Modules\Order\Models\OrderItem;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo nguồn dữ liệu đọc `order` cho Universal
 * Data Query Tool (`studio.query_data`).
 * =====================================================================
 *
 * Bảo mật nghiêm ngặt: KHÔNG đưa `internal_note` vào `allowedFields()`
 * để AI tư vấn không bao giờ đọc nhầm ghi chú nội bộ xưởng/sales.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - entity() / module() / label() / description() / requiredPermission(): metadata & quyền `order.view`.
 * - allowedFields() / defaultFields() / allowedFilters() / allowedIncludes() / allowedSorts(): khai báo schema đọc.
 * - executeQuery(QueryEntityRequestDto): lọc đơn hàng theo ID, mã đơn, SĐT, trạng thái, thanh toán, nạp `items`.
 * - applySort() / mapRow(): sắp xếp và ánh xạ `Order` (ẩn `internal_note`) sang mảng kết quả.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `QueryEntityRequestDto` từ `StudioDataQueryExecutor`.
 * - OUTPUT: Danh sách đơn hàng sạch (kèm `items` nếu yêu cầu) `list<array<string, mixed>>`.
 * =====================================================================
 */
class OrderQueryEntity implements QueryableEntityContract
{
    public const ENTITY_KEY = 'order';

    /** CHỨC NĂNG: Trả khóa entity 'order'. INPUT: không. OUTPUT: string. */
    public function entity(): string
    {
        return self::ENTITY_KEY;
    }

    /** CHỨC NĂNG: Trả slug module sở hữu 'order'. INPUT: không. OUTPUT: string. */
    public function module(): string
    {
        return 'order';
    }

    /** CHỨC NĂNG: Trả nhãn hiển thị tiếng Việt. INPUT: không. OUTPUT: string. */
    public function label(): string
    {
        return 'Đơn hàng (Order)';
    }

    /** CHỨC NĂNG: Trả mô tả ngắn phạm vi tra cứu đơn hàng. INPUT: không. OUTPUT: string. */
    public function description(): string
    {
        return 'Tra cứu đơn hàng theo mã đơn, số điện thoại hoặc tên khách; xem tiến độ sản xuất/giao hàng, công nợ thanh toán và danh sách sản phẩm trong đơn.';
    }

    /** CHỨC NĂNG: Trả quyền Spatie bắt buộc (`order.view`). INPUT: không. OUTPUT: ?string. */
    public function requiredPermission(): ?string
    {
        return 'order.view';
    }

    /**
     * CHỨC NĂNG: Khai báo các trường đơn hàng được phép đọc (tuyệt đối loại bỏ `internal_note`).
     * INPUT: không. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedFields(): array
    {
        return [
            'id'                   => 'ID đơn hàng',
            'order_code'           => 'Mã đơn hàng (ORD-...)',
            'customer_id'          => 'ID khách hàng liên kết',
            'customer_name'        => 'Tên người nhận / khách hàng',
            'customer_phone'       => 'Số điện thoại nhận hàng',
            'customer_address'     => 'Địa chỉ giao hàng',
            'status'               => 'Mã trạng thái (pending: Đơn mới, processing: Đang xử lý, completed: Hoàn thành, cancelled: Đã hủy)',
            'status_label'         => 'Nhãn trạng thái tiếng Việt',
            'payment_status'       => 'Mã thanh toán (unpaid, partial, paid, refunded)',
            'payment_label'        => 'Nhãn thanh toán tiếng Việt',
            'payment_method'       => 'Phương thức thanh toán',
            'source'               => 'Nguồn tạo đơn',
            'order_type'           => 'Loại đơn (one_time: Hàng lấy 1 lần, consignment: Hàng ký gửi)',
            'order_type_label'     => 'Nhãn loại đơn hàng tiếng Việt',
            'subtotal'             => 'Tạm tính tiền hàng (VNĐ)',
            'discount_amount'      => 'Giảm giá / chiết khấu (VNĐ)',
            'shipping_fee'         => 'Phí vận chuyển (VNĐ)',
            'service_fee'          => 'Phí dịch vụ in ly (VNĐ)',
            'total_amount'         => 'Tổng giá trị đơn hàng (VNĐ)',
            'paid_amount'          => 'Số tiền đã đặt cọc / thanh toán (VNĐ)',
            'remaining_amount'     => 'Số tiền còn phải thu (VNĐ)',
            'expected_delivery_at' => 'Ngày giao hàng dự kiến (ISO 8601)',
            'confirmed_at'         => 'Thời điểm xác nhận đơn',
            'completed_at'         => 'Thời điểm hoàn thành đơn',
            'note'                 => 'Ghi chú giao hàng của khách',
            'created_at'           => 'Thời điểm tạo đơn',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo bộ trường mặc định khi AI không truyền `fields`.
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function defaultFields(): array
    {
        return [
            'id',
            'order_code',
            'customer_name',
            'customer_phone',
            'status',
            'status_label',
            'payment_status',
            'payment_label',
            'total_amount',
            'remaining_amount',
            'expected_delivery_at',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo các khóa bộ lọc hợp lệ cho đơn hàng.
     * INPUT: không. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedFilters(): array
    {
        return [
            'status'         => 'Lọc theo trạng thái đơn: pending (Đơn mới), processing (Đang xử lý), completed (Hoàn thành), cancelled (Đã hủy)',
            'payment_status' => 'Lọc theo thanh toán: unpaid, partial, paid, refunded',
            'source'         => 'Lọc theo nguồn đơn: admin, omni_inbox, ai_agent, website',
            'order_type'     => 'Lọc theo loại đơn: one_time (lấy 1 lần), consignment (ký gửi)',
            'order_code'     => 'Lọc chính xác theo mã đơn',
            'customer_phone' => 'Lọc theo số điện thoại khách hàng',
            'customer_id'    => 'Lọc các đơn thuộc ID khách hàng cụ thể',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo quan hệ `includes` hỗ trợ (`items`).
     * INPUT: không. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedIncludes(): array
    {
        return [
            'items'    => 'Danh sách chi tiết từng dòng sản phẩm, biến thể, số lượng, đơn giá và quy cách in',
            'customer' => 'Thông tin hồ sơ khách hàng liên kết (tên, SĐT, địa chỉ, ghi chú)',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo danh sách cột được phép sắp xếp.
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function allowedSorts(): array
    {
        return ['id', 'total_amount', 'expected_delivery_at', 'created_at'];
    }

    /**
     * CHỨC NĂNG: Thực thi truy vấn đơn hàng theo ID/mã đơn/từ khóa/bộ lọc và eager-load `items` khi cần.
     * INPUT: QueryEntityRequestDto $request. OUTPUT: list<array<string, mixed>>.
     *
     * @return list<array<string, mixed>>
     */
    public function executeQuery(QueryEntityRequestDto $request): array
    {
        $eager = $this->extraEagerRelations($request);
        if ($request->hasInclude('items')) {
            $eager[] = 'items';
        }
        $needsCustomer = $request->hasInclude('customer')
            || array_intersect($request->fields, ['customer_name', 'customer_phone', 'customer_address']) !== [];
        if ($needsCustomer) {
            $eager[] = 'customer';
        }

        $query = Order::query()->with($eager);

        if ($request->id !== null && $request->id !== '') {
            $query->whereKey((int) $request->id);
        } elseif ($request->code !== null && trim($request->code) !== '') {
            $query->where('order_code', strtoupper(trim($request->code)));
        } else {
            if ($request->keyword !== null && trim($request->keyword) !== '') {
                $query->search($request->keyword);
            }

            if ($status = trim((string) $request->filter('status', ''))) {
                $query->status($status);
            }
            if ($payStatus = trim((string) $request->filter('payment_status', ''))) {
                $query->paymentStatus($payStatus);
            }
            if ($source = trim((string) $request->filter('source', ''))) {
                $query->source($source);
            }
            if ($orderType = trim((string) $request->filter('order_type', ''))) {
                $query->orderType($orderType);
            }
            if ($orderCode = trim((string) $request->filter('order_code', ''))) {
                $query->where('order_code', strtoupper($orderCode));
            }
            if ($phone = trim((string) $request->filter('customer_phone', ''))) {
                $escapedPhone = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $phone);
                $query->whereHas('customer', static function (Builder $custQuery) use ($escapedPhone): void {
                    $custQuery->whereRaw("phone LIKE ? ESCAPE '!'", ["%{$escapedPhone}%"]);
                });
            }
            $customerId = (int) $request->filter('customer_id', 0);
            if ($customerId > 0) {
                $query->where('customer_id', $customerId);
            }

            $this->applyExtraFilters($query, $request);
        }

        $this->applySort($query, $request->sort);

        return $query
            ->limit(max(1, $request->limit))
            ->get()
            ->map(fn (Order $order): array => $this->mapRow($order, $request))
            ->values()
            ->all();
    }

    /**
     * CHỨC NĂNG: Áp dụng thứ tự sắp xếp hợp lệ lên query builder đơn hàng (mặc định `id DESC`).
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
     * CHỨC NĂNG: Ánh xạ bản ghi `Order` sang mảng kết quả theo `$request->fields` (và `items` nếu include).
     * INPUT: Order $order, QueryEntityRequestDto $request. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    protected function mapRow(Order $order, QueryEntityRequestDto $request): array
    {
        $fields = array_flip($request->fields);
        $statusEnum = $order->statusEnum();
        $payEnum = $order->paymentStatusEnum();
        $orderTypeEnum = $order->orderTypeEnum();

        $all = array_merge([
            'id'                   => (int) $order->id,
            'order_code'           => $order->order_code,
            'customer_id'          => $order->customer_id,
            'customer_name'        => $order->customer?->name,
            'customer_phone'       => $order->customer?->phone,
            'customer_address'     => $order->customer?->address,
            'status'               => $statusEnum->value,
            'status_label'         => $statusEnum->label(),
            'payment_status'       => $payEnum->value,
            'payment_label'        => $payEnum->label(),
            'payment_method'       => $order->payment_method,
            'source'               => $order->source,
            'order_type'           => $orderTypeEnum->value,
            'order_type_label'     => $orderTypeEnum->label(),
            'subtotal'             => (float) $order->subtotal,
            'discount_amount'      => (float) $order->discount_amount,
            'shipping_fee'         => (float) $order->shipping_fee,
            'service_fee'          => (float) ($order->service_fee ?? 0),
            'total_amount'         => (float) $order->total_amount,
            'paid_amount'          => (float) $order->paid_amount,
            'remaining_amount'     => max(0, round((float) $order->total_amount - (float) $order->paid_amount, 2)),
            'expected_delivery_at' => $order->expected_delivery_at?->toIso8601String(),
            'confirmed_at'         => $order->confirmed_at?->toIso8601String(),
            'completed_at'         => $order->completed_at?->toIso8601String(),
            'note'                 => $order->note,
            'created_at'           => $order->created_at?->toIso8601String(),
        ], $this->extraRowFields($order));

        $row = [];
        foreach ($all as $key => $val) {
            if (isset($fields[$key])) {
                $row[$key] = $val;
            }
        }

        if ($request->hasInclude('items')) {
            $row['items'] = $order->items->map(static fn (OrderItem $item): array => [
                'product_id'          => $item->product_id,
                'product_variant_id'  => $item->product_variant_id,
                'product_name'        => $item->product_name,
                'variant_name'        => $item->variant_name,
                'sku'                 => $item->sku,
                'unit'                => $item->unit,
                'quantity'            => (int) $item->quantity,
                'unit_price'          => (float) $item->unit_price,
                'line_total'          => (float) $item->line_total,
                'specifications_note' => $item->specifications_note,
            ])->values()->all();
        }

        if ($request->hasInclude('customer')) {
            $c = $order->customer;
            $row['customer'] = $c ? [
                'id'         => (int) $c->id,
                'name'       => $c->name,
                'phone'      => (string) ($c->phone ?? ''),
                'address'    => $c->address,
                'note'       => $c->note,
                'is_active'  => (bool) $c->is_active,
                'last_order' => $c->last_order?->toIso8601String(),
            ] : null;
        }

        return $row;
    }

    /**
     * CHỨC NĂNG: Hook cho lớp con bổ sung danh sách relation eager-load khi truy vấn.
     * INPUT: QueryEntityRequestDto $request. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    protected function extraEagerRelations(QueryEntityRequestDto $request): array
    {
        return [];
    }

    /**
     * CHỨC NĂNG: Hook cho lớp con bổ sung bộ lọc nâng cao mà không nhân đôi truy vấn nền.
     * INPUT: Builder $query, QueryEntityRequestDto $request. OUTPUT: void.
     */
    protected function applyExtraFilters(Builder $query, QueryEntityRequestDto $request): void
    {
        // Lớp `OrderQueryEntity` chuẩn chỉ áp dụng bộ lọc công khai an toàn.
    }

    /**
     * CHỨC NĂNG: Hook cho lớp con bổ sung các trường nội bộ (chỉ dùng cho thực thể quản trị).
     * INPUT: Order $order. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    protected function extraRowFields(Order $order): array
    {
        return [];
    }
}
