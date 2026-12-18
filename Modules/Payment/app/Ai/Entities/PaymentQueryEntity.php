<?php

namespace Modules\Payment\Ai\Entities;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Contracts\QueryableEntityContract;
use Modules\Core\DTOs\QueryEntityRequestDto;
use Modules\Payment\Models\Payment;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo nguồn dữ liệu đọc `payment` cho
 * Universal Data Query Tool (`studio.query_data`).
 * =====================================================================
 *
 * Cho phép AI Agent tra cứu lịch sử đặt cọc, thu tiền theo đợt, thu COD
 * hoặc hoàn tiền (`PAY-...`) theo đơn hàng, khách hàng, phương thức hoặc
 * trạng thái đối soát, kèm thông tin đơn hàng/khách hàng liên kết.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - entity() / module() / label() / description() / requiredPermission().
 * - allowedFields() / defaultFields() / allowedFilters() / allowedIncludes() / allowedSorts().
 * - executeQuery(QueryEntityRequestDto $request): thực thi truy vấn & map kết quả sạch.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `QueryEntityRequestDto` từ `StudioDataQueryExecutor`.
 * - OUTPUT: Danh sách giao dịch thanh toán `list<array<string, mixed>>`.
 * =====================================================================
 */
class PaymentQueryEntity implements QueryableEntityContract
{
    public const ENTITY_KEY = 'payment';

    /**
     * CHỨC NĂNG: Trả khóa entity `'payment'`.
     * INPUT: Không có. OUTPUT: string.
     */
    public function entity(): string
    {
        return self::ENTITY_KEY;
    }

    /**
     * CHỨC NĂNG: Trả slug module sở hữu `'payment'`.
     * INPUT: Không có. OUTPUT: string.
     */
    public function module(): string
    {
        return 'payment';
    }

    /**
     * CHỨC NĂNG: Trả nhãn tiếng Việt hiển thị trên AiAgentStudio.
     * INPUT: Không có. OUTPUT: string.
     */
    public function label(): string
    {
        return 'Thanh toán & Đối soát (Payment)';
    }

    /**
     * CHỨC NĂNG: Trả mô tả phạm vi tra cứu giao dịch thanh toán cho Agent.
     * INPUT: Không có. OUTPUT: string.
     */
    public function description(): string
    {
        return 'Tra cứu lịch sử thu tiền đặt cọc, thu nhiều đợt, thu COD theo chuyến giao và hoàn tiền theo đơn hàng, khách hàng hoặc mã giao dịch PAY.';
    }

    /**
     * CHỨC NĂNG: Trả quyền Spatie bắt buộc (`payment.view`).
     * INPUT: Không có. OUTPUT: ?string.
     */
    public function requiredPermission(): ?string
    {
        return 'payment.view';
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
            'id'                     => 'ID giao dịch thanh toán',
            'payment_code'           => 'Mã phiếu thu/chi (PAY-...)',
            'order_id'               => 'ID đơn hàng',
            'order_code'             => 'Mã đơn hàng (ORD-...)',
            'customer_id'            => 'ID khách hàng',
            'customer_name'          => 'Tên khách hàng',
            'customer_phone'         => 'Số điện thoại khách hàng',
            'shipment_id'            => 'ID đợt giao hàng gắn kèm (nếu thu COD)',
            'shipment_code'          => 'Mã phiếu giao hàng SHP-... (nếu có)',
            'transaction_type'       => 'Loại giao dịch: payment (thu), refund (hoàn)',
            'transaction_type_label' => 'Nhãn loại giao dịch tiếng Việt',
            'method'                 => 'Phương thức: bank_transfer, cod, cash, other',
            'method_label'           => 'Nhãn phương thức tiếng Việt',
            'amount'                 => 'Số tiền giao dịch (VNĐ)',
            'status'                 => 'Trạng thái đối soát: pending (Chưa thu), confirmed (Đã thu)',
            'status_label'           => 'Nhãn trạng thái tiếng Việt',
            'reference_code'         => 'Mã tham chiếu ngân hàng / Số phiếu thu',
            'paid_at'                => 'Thời điểm thanh toán',
            'note'                   => 'Ghi chú thu/hoàn tiền',
            'created_at'             => 'Thời điểm ghi nhận giao dịch',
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
            'payment_code',
            'order_code',
            'customer_name',
            'shipment_code',
            'transaction_type_label',
            'method_label',
            'amount',
            'status_label',
            'reference_code',
            'paid_at',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo các khóa lọc hợp lệ cho giao dịch thanh toán.
     * INPUT: Không có. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedFilters(): array
    {
        return [
            'status'           => 'Lọc trạng thái: pending, confirmed, cancelled',
            'transaction_type' => 'Lọc loại: payment (thu tiền), refund (hoàn tiền)',
            'method'           => 'Lọc phương thức: bank_transfer, cod, cash, other',
            'payment_code'     => 'Lọc chính xác theo mã phiếu PAY-...',
            'reference_code'   => 'Lọc theo mã giao dịch ngân hàng / tham chiếu',
            'order_id'         => 'Lọc theo ID đơn hàng',
            'order_code'       => 'Lọc theo mã đơn hàng (ORD-...)',
            'customer_id'      => 'Lọc theo ID khách hàng',
            'customer_phone'   => 'Lọc theo số điện thoại khách hàng',
            'shipment_id'      => 'Lọc các khoản thu gắn với ID đợt giao hàng',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo quan hệ `includes` hỗ trợ (`order`, `customer`).
     * INPUT: Không có. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedIncludes(): array
    {
        return [
            'order'    => 'Thông tin tổng tiền, đã thu và trạng thái thanh toán hiện tại của đơn hàng',
            'customer' => 'Thông tin hồ sơ khách hàng liên kết',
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
        return ['id', 'amount', 'paid_at', 'created_at'];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thực thi truy vấn giao dịch thanh toán & trả dữ liệu sạch cho AI.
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
        $needsOrder = $request->hasInclude('order')
            || array_intersect($request->fields, ['order_code']) !== [];
        if ($needsOrder) {
            $eager[] = 'order:id,order_code,total_amount,paid_amount,payment_status';
        }

        $needsCustomer = $request->hasInclude('customer')
            || array_intersect($request->fields, ['customer_name', 'customer_phone']) !== [];
        if ($needsCustomer) {
            $eager[] = 'customer:id,name,phone,address';
        }

        $query = Payment::query()->with($eager);

        if ($request->id !== null && $request->id !== '') {
            $query->whereKey((int) $request->id);
        } elseif ($request->code !== null && trim($request->code) !== '') {
            $query->where('payment_code', strtoupper(trim($request->code)));
        } else {
            if ($request->keyword !== null && trim($request->keyword) !== '') {
                $query->search($request->keyword);
            }

            if ($status = trim((string) $request->filter('status', ''))) {
                $query->status($status);
            }
            if ($txType = trim((string) $request->filter('transaction_type', ''))) {
                $query->transactionType($txType);
            }
            if ($method = trim((string) $request->filter('method', ''))) {
                $query->method($method);
            }
            if ($payCode = trim((string) $request->filter('payment_code', ''))) {
                $query->where('payment_code', strtoupper($payCode));
            }
            if ($refCode = trim((string) $request->filter('reference_code', ''))) {
                $escapedRef = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $refCode);
                $query->whereRaw("reference_code LIKE ? ESCAPE '!'", ["%{$escapedRef}%"]);
            }

            $orderId = (int) $request->filter('order_id', 0);
            if ($orderId > 0) {
                $query->forOrder($orderId);
            }
            if ($orderCode = trim((string) $request->filter('order_code', ''))) {
                $upperOrderCode = strtoupper($orderCode);
                $query->whereHas('order', static fn (Builder $oq) => $oq->where('order_code', $upperOrderCode));
            }

            $customerId = (int) $request->filter('customer_id', 0);
            if ($customerId > 0) {
                $query->forCustomer($customerId);
            }
            if ($phone = trim((string) $request->filter('customer_phone', ''))) {
                $escapedPhone = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $phone);
                $query->whereHas('customer', static function (Builder $cq) use ($escapedPhone): void {
                    $cq->whereRaw("phone LIKE ? ESCAPE '!'", ["%{$escapedPhone}%"]);
                });
            }

            $shipmentId = (int) $request->filter('shipment_id', 0);
            if ($shipmentId > 0) {
                $query->forShipment($shipmentId);
            }
        }

        $this->applySort($query, $request->sort);

        $rows = $query->limit(max(1, $request->limit))->get();

        $shipmentMap = [];
        if (in_array('shipment_code', $request->fields, true) && Schema::hasTable('shipments')) {
            $shipIds = $rows->pluck('shipment_id')->filter()->unique()->values()->all();
            if ($shipIds !== []) {
                $shipmentMap = DB::table('shipments')
                    ->whereIn('id', $shipIds)
                    ->pluck('shipment_code', 'id')
                    ->all();
            }
        }

        return $rows
            ->map(fn (Payment $payment): array => $this->mapRow($payment, $request, $shipmentMap))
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
     * CHỨC NĂNG: Ánh xạ model `Payment` sang mảng dữ liệu sạch theo `fields` & `includes`.
     *
     * @param  array<int, string>  $shipmentMap
     * @return array<string, mixed>
     */
    protected function mapRow(Payment $payment, QueryEntityRequestDto $request, array $shipmentMap = []): array
    {
        $fields = array_flip($request->fields);
        $typeEnum = $payment->typeEnum();
        $methodEnum = $payment->methodEnum();
        $statusEnum = $payment->statusEnum();
        $order = $payment->relationLoaded('order') ? $payment->order : null;
        $customer = $payment->relationLoaded('customer') ? $payment->customer : null;
        $shipmentId = $payment->shipment_id ? (int) $payment->shipment_id : null;

        $all = [
            'id'                     => (int) $payment->id,
            'payment_code'           => $payment->payment_code,
            'order_id'               => $payment->order_id,
            'order_code'             => $order?->order_code,
            'customer_id'            => $payment->customer_id,
            'customer_name'          => $customer?->name,
            'customer_phone'         => $customer?->phone,
            'shipment_id'            => $shipmentId,
            'shipment_code'          => $shipmentId ? ($shipmentMap[$shipmentId] ?? null) : null,
            'transaction_type'       => $typeEnum->value,
            'transaction_type_label' => $typeEnum->label(),
            'method'                 => $methodEnum->value,
            'method_label'           => $methodEnum->label(),
            'amount'                 => (float) $payment->amount,
            'status'                 => $statusEnum->value,
            'status_label'           => $statusEnum->label(),
            'reference_code'         => $payment->reference_code,
            'paid_at'                => $payment->paid_at?->toIso8601String(),
            'note'                   => $payment->note,
            'created_at'             => $payment->created_at?->toIso8601String(),
        ];

        $row = array_intersect_key($all, $fields);

        if ($request->hasInclude('order') && $order !== null) {
            $row['order'] = [
                'id'               => (int) $order->id,
                'order_code'       => $order->order_code,
                'total_amount'     => (float) $order->total_amount,
                'paid_amount'      => (float) $order->paid_amount,
                'remaining_amount' => round(max(0.0, (float) $order->total_amount - (float) $order->paid_amount), 2),
                'payment_status'   => $order->payment_status,
            ];
        }

        if ($request->hasInclude('customer') && $customer !== null) {
            $row['customer'] = [
                'id'      => (int) $customer->id,
                'name'    => $customer->name,
                'phone'   => $customer->phone,
                'address' => $customer->address,
            ];
        }

        return $row;
    }
}
