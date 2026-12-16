<?php

namespace Modules\CustomerStock\Ai\Entities;

use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Contracts\QueryableEntityContract;
use Modules\Core\DTOs\QueryEntityRequestDto;
use Modules\CustomerStock\Models\CustomerStock;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo nguồn dữ liệu đọc `customer_stock` cho
 * Universal Data Query Tool (`studio.query_data`).
 * =====================================================================
 *
 * Cho phép AI Agent (Trợ lý Trung tâm và AI Tư vấn OmniInbox) tra cứu nhanh
 * tồn kho ký gửi của khách hàng theo mã lô, SĐT/ID khách, mã đơn hoặc lọc
 * các lô còn tồn khả dụng kèm sổ cái biến động (`movements`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - entity() / module() / label() / description() / requiredPermission().
 * - allowedFields() / defaultFields() / allowedFilters() / allowedIncludes() / allowedSorts().
 * - executeQuery(QueryEntityRequestDto $request): thực thi truy vấn & map trường cho phép.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `QueryEntityRequestDto` từ `StudioDataQueryExecutor`.
 * - OUTPUT: Danh sách lô hàng ký gửi sạch `list<array<string, mixed>>`.
 * =====================================================================
 */
class CustomerStockQueryEntity implements QueryableEntityContract
{
    public const ENTITY_KEY = 'customer_stock';

    /**
     * CHỨC NĂNG: Trả khóa entity `'customer_stock'`.
     * INPUT: Không có. OUTPUT: string.
     */
    public function entity(): string
    {
        return self::ENTITY_KEY;
    }

    /**
     * CHỨC NĂNG: Trả slug module sở hữu `'customer_stock'`.
     * INPUT: Không có. OUTPUT: string.
     */
    public function module(): string
    {
        return 'customer_stock';
    }

    /**
     * CHỨC NĂNG: Trả nhãn tiếng Việt hiển thị trên AiAgentStudio.
     * INPUT: Không có. OUTPUT: string.
     */
    public function label(): string
    {
        return 'Kho hàng ký gửi (CustomerStock)';
    }

    /**
     * CHỨC NĂNG: Trả mô tả phạm vi tra cứu lô hàng ký gửi cho Agent.
     * INPUT: Không có. OUTPUT: string.
     */
    public function description(): string
    {
        return 'Tra cứu số lượng hàng khách đặt in sẵn đang gửi tại xưởng: số lượng nhập ban đầu, đã xuất giao, còn lại, trạng thái lô và sổ cái lịch sử xuất/nhập.';
    }

    /**
     * CHỨC NĂNG: Trả quyền Spatie bắt buộc (`customer_stock.view`).
     * INPUT: Không có. OUTPUT: ?string.
     */
    public function requiredPermission(): ?string
    {
        return 'customer_stock.view';
    }

    /**
     * CHỨC NĂNG: Khai báo whitelist trường được phép trả về cho AI Agent.
     * INPUT: Không có. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedFields(): array
    {
        return [
            'id'                 => 'ID lô ký gửi',
            'stock_code'         => 'Mã lô ký gửi (STK-...)',
            'customer_id'        => 'ID khách hàng sở hữu',
            'customer_name'      => 'Tên khách hàng',
            'customer_phone'     => 'Số điện thoại khách hàng',
            'order_id'           => 'ID đơn hàng nguồn',
            'order_code'         => 'Mã đơn hàng nguồn (ORD-...)',
            'product_id'         => 'ID sản phẩm',
            'product_variant_id' => 'ID biến thể sản phẩm',
            'product_name'       => 'Tên sản phẩm',
            'variant_name'       => 'Biến thể / quy cách',
            'sku'                => 'Mã SKU',
            'unit'               => 'Đơn vị tính (túi, hộp, cái...)',
            'initial_qty'        => 'Tổng số lượng nhập ký gửi ban đầu',
            'delivered_qty'      => 'Số lượng đã xuất giao cho khách',
            'remaining_qty'      => 'Số lượng hiện còn lại tại xưởng',
            'status'             => 'Mã trạng thái: in_stock, partially_delivered, depleted, cancelled',
            'status_label'       => 'Nhãn trạng thái tiếng Việt',
            'stocked_at'         => 'Thời điểm nhập kho ký gửi',
            'last_dispatched_at' => 'Lần xuất giao gần nhất',
            'depleted_at'        => 'Thời điểm khách lấy hết hàng',
            'note'               => 'Ghi chú vị trí / bảo quản lô hàng',
            'created_at'         => 'Thời điểm tạo bản ghi',
        ];
    }

    /**
     * CHỨC NĂNG: Trả danh sách trường mặc định khi AI không truyền `fields`.
     * INPUT: Không có. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function defaultFields(): array
    {
        return [
            'id',
            'stock_code',
            'customer_name',
            'customer_phone',
            'order_code',
            'product_name',
            'variant_name',
            'unit',
            'initial_qty',
            'delivered_qty',
            'remaining_qty',
            'status_label',
            'last_dispatched_at',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo các khóa lọc hợp lệ cho kho ký gửi.
     * INPUT: Không có. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedFilters(): array
    {
        return [
            'status'         => 'Lọc trạng thái: in_stock, partially_delivered, depleted, cancelled',
            'only_available' => 'Truyền 1 hoặc true để chỉ lấy các lô còn hàng tại xưởng (remaining_qty > 0)',
            'stock_code'     => 'Lọc chính xác theo mã lô STK-...',
            'customer_id'    => 'Lọc theo ID khách hàng',
            'customer_phone' => 'Lọc theo số điện thoại khách hàng',
            'order_id'       => 'Lọc theo ID đơn hàng nguồn',
            'order_code'     => 'Lọc theo mã đơn hàng nguồn (ORD-...)',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo các quan hệ `includes` hỗ trợ (`movements`, `customer`, `order`).
     * INPUT: Không có. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedIncludes(): array
    {
        return [
            'movements' => 'Lịch sử biến động xuất/nhập/hoàn/kiểm kê gần nhất của lô hàng',
            'customer'  => 'Thông tin khách hàng sở hữu lô (tên, SĐT, địa chỉ)',
            'order'     => 'Thông tin đơn hàng nguồn đã nhập kho',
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
        return ['id', 'remaining_qty', 'delivered_qty', 'initial_qty', 'stocked_at', 'last_dispatched_at', 'created_at'];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thực thi truy vấn kho ký gửi và ánh xạ dữ liệu sạch cho AI.
     * =====================================================================
     *
     * INPUT: QueryEntityRequestDto $request.
     * OUTPUT: list<array<string, mixed>>.
     * SIDE EFFECT: Chỉ đọc DB.
     * =====================================================================
     */
    public function executeQuery(QueryEntityRequestDto $request): array
    {
        $eager = [];
        if ($request->hasInclude('movements')) {
            $eager['movements'] = static fn ($q) => $q->latest('id')->limit(25);
        }

        $needsCustomer = $request->hasInclude('customer')
            || array_intersect($request->fields, ['customer_name', 'customer_phone']) !== [];
        if ($needsCustomer) {
            $eager[] = 'customer:id,name,phone,address';
        }

        $needsOrder = $request->hasInclude('order')
            || array_intersect($request->fields, ['order_code']) !== [];
        if ($needsOrder) {
            $eager[] = 'order:id,order_code,order_type,status,total_amount';
        }

        $query = CustomerStock::query()->with($eager);

        if ($request->id !== null && $request->id !== '') {
            $query->whereKey((int) $request->id);
        } elseif ($request->code !== null && trim($request->code) !== '') {
            $query->where('stock_code', strtoupper(trim($request->code)));
        } else {
            if ($request->keyword !== null && trim($request->keyword) !== '') {
                $query->search($request->keyword);
            }

            if ($status = trim((string) $request->filter('status', ''))) {
                $query->status($status);
            }

            $onlyAvailable = filter_var($request->filter('only_available', false), FILTER_VALIDATE_BOOLEAN);
            if ($onlyAvailable) {
                $query->onlyAvailable(true);
            }

            if ($stockCode = trim((string) $request->filter('stock_code', ''))) {
                $query->where('stock_code', strtoupper($stockCode));
            }

            $customerId = (int) $request->filter('customer_id', 0);
            if ($customerId > 0) {
                $query->forCustomer($customerId);
            }

            if ($phone = trim((string) $request->filter('customer_phone', ''))) {
                $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $phone);
                $query->whereHas('customer', static function (Builder $cq) use ($escaped): void {
                    $cq->whereRaw("phone LIKE ? ESCAPE '!'", ["%{$escaped}%"]);
                });
            }

            $orderId = (int) $request->filter('order_id', 0);
            if ($orderId > 0) {
                $query->forOrder($orderId);
            }

            if ($orderCode = trim((string) $request->filter('order_code', ''))) {
                $upperCode = strtoupper($orderCode);
                $query->whereHas('order', static fn (Builder $oq) => $oq->where('order_code', $upperCode));
            }
        }

        $this->applySort($query, $request->sort);

        return $query
            ->limit(max(1, $request->limit))
            ->get()
            ->map(fn (CustomerStock $stock): array => $this->mapRow($stock, $request))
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
     * CHỨC NĂNG: Ánh xạ bản ghi `CustomerStock` sang mảng dữ liệu theo `fields` & `includes`.
     * INPUT: CustomerStock $stock, QueryEntityRequestDto $request. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    protected function mapRow(CustomerStock $stock, QueryEntityRequestDto $request): array
    {
        $fields = array_flip($request->fields);
        $statusEnum = $stock->statusEnum();
        $customer = $stock->relationLoaded('customer') ? $stock->customer : null;
        $order = $stock->relationLoaded('order') ? $stock->order : null;

        $all = [
            'id'                 => (int) $stock->id,
            'stock_code'         => $stock->stock_code,
            'customer_id'        => $stock->customer_id,
            'customer_name'      => $customer?->name,
            'customer_phone'     => $customer?->phone,
            'order_id'           => $stock->order_id,
            'order_code'         => $order?->order_code,
            'product_id'         => $stock->product_id,
            'product_variant_id' => $stock->product_variant_id,
            'product_name'       => $stock->product_name,
            'variant_name'       => $stock->variant_name,
            'sku'                => $stock->sku,
            'unit'               => $stock->unit,
            'initial_qty'        => (int) $stock->initial_qty,
            'delivered_qty'      => (int) $stock->delivered_qty,
            'remaining_qty'      => (int) $stock->remaining_qty,
            'status'             => $statusEnum->value,
            'status_label'       => $statusEnum->label(),
            'stocked_at'         => $stock->stocked_at?->toIso8601String(),
            'last_dispatched_at' => $stock->last_dispatched_at?->toIso8601String(),
            'depleted_at'        => $stock->depleted_at?->toIso8601String(),
            'note'               => $stock->note,
            'created_at'         => $stock->created_at?->toIso8601String(),
        ];

        $row = array_intersect_key($all, $fields);

        if ($request->hasInclude('movements')) {
            $row['movements'] = $stock->movements->map(static fn ($mov): array => [
                'id'            => (int) $mov->id,
                'type'          => $mov->type,
                'type_label'    => $mov->typeEnum()->label(),
                'qty_delta'     => (int) $mov->qty_delta,
                'balance_after' => (int) $mov->balance_after,
                'note'          => $mov->note,
                'created_at'    => $mov->created_at?->toIso8601String(),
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
                'id'           => (int) $order->id,
                'order_code'   => $order->order_code,
                'order_type'   => $order->order_type,
                'status'       => $order->status,
                'total_amount' => (float) $order->total_amount,
            ];
        }

        return $row;
    }
}
