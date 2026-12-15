<?php

namespace Modules\Customer\Ai\Entities;

use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Contracts\QueryableEntityContract;
use Modules\Core\DTOs\QueryEntityRequestDto;
use Modules\Customer\Models\Customer;
use Modules\Order\Models\Order;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo nguồn dữ liệu đọc `customer` cho Universal
 * Data Query Tool (`studio.query_data`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - entity() / module() / label() / description() / requiredPermission(): metadata & quyền `customer.view`.
 * - allowedFields() / defaultFields() / allowedFilters() / allowedIncludes() / allowedSorts(): khai báo schema đọc.
 * - executeQuery(QueryEntityRequestDto): thực thi lọc khách hàng theo ID, SĐT, từ khóa, trạng thái.
 * - applySort() / mapRow(): sắp xếp và ánh xạ bản ghi `Customer` sang mảng trường cho phép.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `QueryEntityRequestDto` từ `StudioDataQueryExecutor`.
 * - OUTPUT: Danh sách hồ sơ khách hàng sạch `list<array<string, mixed>>`.
 * =====================================================================
 */
class CustomerQueryEntity implements QueryableEntityContract
{
    public const ENTITY_KEY = 'customer';

    /** CHỨC NĂNG: Trả khóa entity 'customer'. INPUT: không. OUTPUT: string. */
    public function entity(): string
    {
        return self::ENTITY_KEY;
    }

    /** CHỨC NĂNG: Trả slug module sở hữu 'customer'. INPUT: không. OUTPUT: string. */
    public function module(): string
    {
        return 'customer';
    }

    /** CHỨC NĂNG: Trả nhãn hiển thị tiếng Việt. INPUT: không. OUTPUT: string. */
    public function label(): string
    {
        return 'Khách hàng (CRM)';
    }

    /** CHỨC NĂNG: Trả mô tả ngắn phạm vi tra cứu hồ sơ khách hàng. INPUT: không. OUTPUT: string. */
    public function description(): string
    {
        return 'Tra cứu hồ sơ khách hàng theo tên, số điện thoại, địa chỉ, ghi chú và thời điểm đặt đơn gần nhất.';
    }

    /** CHỨC NĂNG: Trả quyền Spatie bắt buộc (`customer.view`). INPUT: không. OUTPUT: ?string. */
    public function requiredPermission(): ?string
    {
        return 'customer.view';
    }

    /**
     * CHỨC NĂNG: Khai báo các trường khách hàng được phép đọc.
     * INPUT: không. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedFields(): array
    {
        return [
            'id'         => 'ID khách hàng',
            'name'       => 'Tên khách hàng / Công ty',
            'phone'      => 'Số điện thoại liên hệ',
            'address'    => 'Địa chỉ giao nhận mặc định',
            'note'       => 'Ghi chú hồ sơ khách hàng',
            'is_active'    => 'Trạng thái đang hoạt động',
            'orders_count' => 'Tổng số đơn hàng của khách',
            'last_order'   => 'Thời điểm đặt đơn gần nhất (ISO 8601)',
            'created_at'   => 'Ngày tạo hồ sơ khách',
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
            'name',
            'phone',
            'address',
            'is_active',
            'last_order',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo các khóa bộ lọc hợp lệ (`phone`, `is_active`).
     * INPUT: không. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedFilters(): array
    {
        return [
            'phone'     => 'Lọc theo số điện thoại (khớp chứa)',
            'is_active' => 'Lọc trạng thái hoạt động: true (mặc định) hoặc false hoặc all',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo các quan hệ `includes` hỗ trợ (hiện rỗng).
     * INPUT: không. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedIncludes(): array
    {
        return [
            'orders' => 'Danh sách đơn hàng gần đây của khách (mã đơn, trạng thái, thanh toán, tổng tiền, ngày tạo)',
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
        return ['id', 'name', 'last_order', 'created_at'];
    }

    /**
     * CHỨC NĂNG: Thực thi truy vấn danh sách hoặc chi tiết khách hàng theo tham số đã lọc whitelist.
     * INPUT: QueryEntityRequestDto $request. OUTPUT: list<array<string, mixed>>.
     *
     * @return list<array<string, mixed>>
     */
    public function executeQuery(QueryEntityRequestDto $request): array
    {
        $query = Customer::query();

        if (class_exists(Order::class)) {
            if ($request->hasInclude('orders')) {
                $query->with(['orders' => static fn ($q) => $q->latest('id')->limit(20)]);
            }
            if (in_array('orders_count', $request->fields, true)) {
                $query->withCount('orders');
            }
        }

        $activeFilter = $request->filter('is_active', true);
        if ($activeFilter !== 'all' && $activeFilter !== null) {
            $parsedActive = filter_var($activeFilter, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($parsedActive !== null) {
                $query->active($parsedActive);
            }
        }

        if ($request->id !== null && $request->id !== '') {
            $query->whereKey((int) $request->id);
        } elseif ($request->code !== null && trim($request->code) !== '') {
            $query->where('phone', trim($request->code));
        } else {
            if ($request->keyword !== null && trim($request->keyword) !== '') {
                $query->search($request->keyword);
            }

            if ($phone = trim((string) $request->filter('phone', ''))) {
                $escapedPhone = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $phone);
                $query->whereRaw("phone LIKE ? ESCAPE '!'", ["%{$escapedPhone}%"]);
            }
        }

        $this->applySort($query, $request->sort);

        return $query
            ->limit(max(1, $request->limit))
            ->get()
            ->map(fn (Customer $customer): array => $this->mapRow($customer, $request))
            ->values()
            ->all();
    }

    /**
     * CHỨC NĂNG: Áp dụng thứ tự sắp xếp hợp lệ lên query builder (mặc định `id DESC`).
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
     * CHỨC NĂNG: Ánh xạ bản ghi `Customer` sang mảng kết quả chỉ gồm các cột trong `$request->fields`.
     * INPUT: Customer $customer, QueryEntityRequestDto $request. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    protected function mapRow(Customer $customer, QueryEntityRequestDto $request): array
    {
        $fields = array_flip($request->fields);
        $all = [
            'id'           => (int) $customer->id,
            'name'         => $customer->name,
            'phone'        => $customer->phone,
            'address'      => $customer->address,
            'note'         => $customer->note,
            'is_active'    => (bool) $customer->is_active,
            'orders_count' => isset($customer->orders_count) ? (int) $customer->orders_count : 0,
            'last_order'   => $customer->last_order?->toIso8601String(),
            'created_at'   => $customer->created_at?->toIso8601String(),
        ];

        $row = [];
        foreach ($all as $key => $val) {
            if (isset($fields[$key])) {
                $row[$key] = $val;
            }
        }

        if ($request->hasInclude('orders')) {
            $orders = $customer->relationLoaded('orders') ? $customer->orders : collect();
            $row['orders'] = $orders->map(static fn (Order $order): array => [
                'id'             => (int) $order->id,
                'order_code'     => $order->order_code,
                'status'         => $order->statusEnum()->value,
                'status_label'   => $order->statusEnum()->label(),
                'payment_status' => $order->paymentStatusEnum()->value,
                'payment_label'  => $order->paymentStatusEnum()->label(),
                'total_amount'   => (float) $order->total_amount,
                'paid_amount'    => (float) $order->paid_amount,
                'created_at'     => $order->created_at?->toIso8601String(),
            ])->values()->all();
        }

        return $row;
    }
}
