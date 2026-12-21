<?php

namespace Modules\Order\Ai\Entities;

use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Contracts\ShippingDirectoryContract;
use Modules\Core\DTOs\QueryEntityRequestDto;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Models\Order;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo nguồn dữ liệu đọc `order_management` dành riêng
 * cho Center Agent / Agent quản trị vận hành nội bộ (`studio.query_data`).
 * =====================================================================
 *
 * Kế thừa toàn bộ bộ lọc, tìm kiếm, sắp xếp và include `items` từ `OrderQueryEntity`,
 * bổ sung các trường nội bộ mà Agent tư vấn khách hàng bị cấm xem (`internal_note`,
 * `cancel_reason`, mã vận đơn) cùng bộ lọc quản trị (đơn quá hạn giao, còn công nợ,
 * khoảng ngày tạo) và khóa bằng quyền cao hơn `order.manage`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - entity() / label() / description() / requiredPermission(): định danh `order_management` với quyền `order.manage`.
 * - allowedFields() / defaultFields() / allowedFilters(): mở rộng schema nội bộ từ `OrderQueryEntity`.
 * - applyExtraFilters() / extraRowFields(): xử lý filter `overdue_delivery`, `unpaid_only`, `created_from/to` và ánh xạ `internal_note`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `QueryEntityRequestDto` đã qua kiểm tra quyền `order.manage`.
 * - OUTPUT: Danh sách đơn hàng đầy đủ thông tin quản trị nội bộ `list<array<string, mixed>>`.
 * =====================================================================
 */
class OrderManagementQueryEntity extends OrderQueryEntity
{
    public const ENTITY_KEY = 'order_management';

    /** @var array{by_id: array<int, string>, by_code: array<string, string>} */
    private array $cachedMethodLabels = ['by_id' => [], 'by_code' => []];

    /** CHỨC NĂNG: Trả khóa entity 'order_management'. INPUT: không. OUTPUT: string. */
    public function entity(): string
    {
        return self::ENTITY_KEY;
    }

    /** CHỨC NĂNG: Trả nhãn tiếng Việt phân biệt với `order` thông thường. INPUT: không. OUTPUT: string. */
    public function label(): string
    {
        return 'Đơn hàng Quản trị Nội bộ (Order Management)';
    }

    /** CHỨC NĂNG: Trả mô tả ngắn dành riêng cho Center Agent / Quản lý. INPUT: không. OUTPUT: string. */
    public function description(): string
    {
        return 'Chỉ cấp cho Center Agent / Quản lý: đọc cả ghi chú nội bộ xưởng (internal_note), lý do hủy, mã vận đơn và lọc đơn trễ hẹn giao hoặc còn công nợ.';
    }

    /** CHỨC NĂNG: Yêu cầu quyền Spatie `order.manage` để tránh sales/cấp thấp xem `internal_note`. INPUT: không. OUTPUT: ?string. */
    public function requiredPermission(): ?string
    {
        return 'order.manage';
    }

    /**
     * CHỨC NĂNG: Kế thừa trường từ `OrderQueryEntity` và bổ sung các cột vận hành nội bộ.
     *
     * @return array<string, string>
     */
    public function allowedFields(): array
    {
        return array_merge(parent::allowedFields(), [
            'internal_note'          => 'Ghi chú nội bộ xưởng / điều hành (CHỈ NỘI BỘ)',
            'cancel_reason'          => 'Lý do hủy đơn hàng',
            'cancelled_at'           => 'Thời điểm hủy đơn (ISO 8601)',
            'delivery_type'          => 'Hình thức giao nhận',
            'shipping_method'        => 'Mã đơn vị / phương thức vận chuyển',
            'shipping_method_id'     => 'ID danh mục phương thức vận chuyển',
            'shipping_method_name'   => 'Tên phương thức vận chuyển (VD: Chành xe Tô Châu)',
            'shipping_driver_id'     => 'ID hồ sơ tài xế / nhà xe',
            'driver_name'            => 'Tên tài xế / nhà xe (snapshot đơn hàng)',
            'driver_phone'           => 'Số điện thoại tài xế / nhà xe (snapshot)',
            'driver_vehicle_plate'   => 'Biển số xe giao hàng (snapshot)',
            'shipping_tracking_code' => 'Mã vận đơn giao hàng',
            'conversation_id'        => 'ID hội thoại OmniInbox tạo đơn',
            'created_by'             => 'ID nhân viên tạo đơn',
            'updated_by'             => 'ID nhân viên cập nhật cuối',
        ]);
    }

    /**
     * CHỨC NĂNG: Mở rộng schema trường có kiểu từ `OrderQueryEntity` kèm các cột quản trị nội bộ.
     *
     * @return array<string, array<string, mixed>>
     */
    public function fieldDefinitions(): array
    {
        $defs = parent::fieldDefinitions();
        foreach ($this->allowedFields() as $key => $desc) {
            if (! isset($defs[$key])) {
                $defs[$key] = ['type' => 'string', 'selectable' => true, 'filter_ops' => [], 'sortable' => false, 'groupable' => false, 'aggregate_ops' => [], 'description' => $desc];
            }
        }

        $defs['cancelled_at'] = array_merge($defs['cancelled_at'], ['type' => 'datetime', 'filter_ops' => ['gte', 'lt']]);
        $defs['shipping_method'] = array_merge($defs['shipping_method'], ['filter_ops' => ['eq', 'in'], 'groupable' => true]);
        $defs['created_by'] = array_merge($defs['created_by'], ['type' => 'integer', 'filter_ops' => ['eq', 'in'], 'groupable' => true]);

        return $defs;
    }

    /**
     * CHỨC NĂNG: Khai báo các trường quản trị nội bộ cho `order_management`.
     *
     * @return list<string>
     */
    public function defaultFields(): array
    {
        return array_merge(parent::defaultFields(), [
            'internal_note',
            'shipping_method',
            'shipping_method_name',
            'driver_name',
            'driver_phone',
            'driver_vehicle_plate',
            'shipping_tracking_code',
            'created_at',
        ]);
    }

    /**
     * CHỨC NĂNG: Bổ sung bộ lọc vận hành (quá hạn giao, còn công nợ, theo ngày tạo).
     *
     * @return array<string, string>
     */
    public function allowedFilters(): array
    {
        return array_merge(parent::allowedFilters(), [
            'overdue_delivery' => 'true = đơn chưa hoàn thành/hủy nhưng đã quá hạn expected_delivery_at',
            'unpaid_only'      => 'true = đơn chưa hủy và payment_status chưa paid (unpaid/partial)',
            'driver_keyword'   => 'Tìm theo tên tài xế, SĐT tài xế hoặc biển số xe',
            'created_from'     => 'Lọc đơn tạo từ ngày (YYYY-MM-DD)',
            'created_to'       => 'Lọc đơn tạo đến ngày (YYYY-MM-DD)',
        ]);
    }

    /**
     * CHỨC NĂNG: Áp dụng bộ lọc quản trị nội bộ lên Builder `Order`.
     */
    protected function applyExtraFilters(Builder $query, QueryEntityRequestDto $request): void
    {
        if (filter_var($request->filter('overdue_delivery', false), FILTER_VALIDATE_BOOLEAN)) {
            $query->whereNotIn('status', [OrderStatus::Completed->value, OrderStatus::Cancelled->value])
                ->whereNotNull('expected_delivery_at')
                ->where('expected_delivery_at', '<', now());
        }

        if (filter_var($request->filter('unpaid_only', false), FILTER_VALIDATE_BOOLEAN)) {
            $query->where('status', '!=', OrderStatus::Cancelled->value)
                ->whereIn('payment_status', [
                    OrderPaymentStatus::Unpaid->value,
                    OrderPaymentStatus::Partial->value,
                ]);
        }

        $from = trim((string) $request->filter('created_from', ''));
        if ($from !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) === 1) {
            $query->whereDate('created_at', '>=', $from);
        }

        $to = trim((string) $request->filter('created_to', ''));
        if ($to !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) === 1) {
            $query->whereDate('created_at', '<=', $to);
        }

        if ($driverKw = trim((string) $request->filter('driver_keyword', ''))) {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $driverKw);
            $like = "%{$escaped}%";
            $query->where(static function (Builder $sub) use ($like): void {
                $sub->whereRaw("driver_name LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("driver_phone LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("driver_vehicle_plate LIKE ? ESCAPE '!'", [$like]);
            });
        }
    }

    /**
     * CHỨC NĂNG: Nạp trước bảng tên phương thức vận chuyển qua `ShippingDirectoryContract` (nếu cần), sau đó chạy truy vấn.
     *
     * @return list<array<string, mixed>>
     */
    public function executeQuery(QueryEntityRequestDto $request): array
    {
        $this->cachedMethodLabels = ['by_id' => [], 'by_code' => []];

        if (
            in_array('shipping_method_name', $request->fields, true)
            && interface_exists(ShippingDirectoryContract::class)
            && app()->bound(ShippingDirectoryContract::class)
        ) {
            /** @var ShippingDirectoryContract $directory */
            $directory = app(ShippingDirectoryContract::class);
            $this->cachedMethodLabels = $directory->methodLabels();
        }

        return parent::executeQuery($request);
    }

    /**
     * CHỨC NĂNG: Cung cấp thêm các cột quản trị nội bộ để `mapRow()` chiếu ra khi được phép.
     *
     * @return array<string, mixed>
     */
    protected function extraRowFields(Order $order): array
    {
        $methodId = $order->shipping_method_id ? (int) $order->shipping_method_id : null;
        $methodCode = (string) ($order->shipping_method ?: 'express');
        $methodName = ($methodId !== null ? ($this->cachedMethodLabels['by_id'][$methodId] ?? null) : null)
            ?? ($this->cachedMethodLabels['by_code'][$methodCode] ?? null);

        return [
            'internal_note'          => $order->internal_note,
            'cancel_reason'          => $order->cancel_reason,
            'cancelled_at'           => $order->cancelled_at?->toIso8601String(),
            'delivery_type'          => $order->delivery_type,
            'shipping_method'        => $methodCode,
            'shipping_method_id'     => $order->shipping_method_id,
            'shipping_method_name'   => $methodName,
            'shipping_driver_id'     => $order->shipping_driver_id,
            'driver_name'            => $order->driver_name,
            'driver_phone'           => $order->driver_phone,
            'driver_vehicle_plate'   => $order->driver_vehicle_plate,
            'shipping_tracking_code' => $order->shipping_tracking_code,
            'conversation_id'        => $order->conversation_id,
            'created_by'             => $order->created_by,
            'updated_by'             => $order->updated_by,
        ];
    }
}
