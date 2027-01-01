<?php

namespace Modules\Order\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\Contracts\WorkflowCallableToolContract;
use Modules\Core\Traits\ExposesWorkflowToolSchema;
use Modules\Order\DTOs\DueDebtOrderDto;
use Modules\Order\Services\CustomerNotice\OrderNoticeConfig;
use Modules\Order\Services\DebtAlert\OverdueDebtOrderFinder;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Công cụ `order.list_due_debts` — tra cứu chỉ đọc danh
 * sách đơn hàng đã giao quá hạn mà khách chưa thanh toán đủ (dành cho
 * Center Agent khi chủ shop hỏi công nợ).
 * =====================================================================
 *
 * Dùng chung `OverdueDebtOrderFinder` với luồng gửi tin báo nợ để đảm bảo
 * đồng nhất số liệu; không trả số điện thoại, địa chỉ hay ID khách hàng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nhận tùy chọn `OverdueDebtOrderFinder`.
 * - key(), module(), label(), description(), requiredPermission(): khai báo metadata `StudioToolContract`.
 * - toolType(), impactLevel(): khai báo phân loại và mức tác động chỉ đọc (`IMPACT_READ`).
 * - toSdkTool(): dựng adapter `Laravel\Ai\Contracts\Tool` với schema `days` và `limit`.
 * - execute(): kiểm tra tham số, truy vấn đơn nợ quá hạn, tính tổng toàn bộ và trả JSON.
 * - finder(): lấy instance `OverdueDebtOrderFinder` từ thuộc tính hoặc container.
 * - parseDays(): đọc và kiểm tra `days` trong khoảng 1–365 (mặc định 5).
 * - parseLimit(): đọc và kẹp `limit` về khoảng 1–50 (mặc định 20).
 * - sanitizeCustomerName(): làm sạch tên khách hàng (rỗng thì trả "Khách lẻ").
 * - encodeJson(): mã hóa mảng kết quả thành chuỗi JSON UTF-8.
 * - workflowExecutionKind(), workflowCategoryLabel(), workflowFieldsSchema(): loại, nhóm và schema Workflow.
 * - Adapter SDK: __construct(), description(), handle(), schema(): nhận ngữ cảnh, gọi Tool và dựng schema.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): tham số và ngữ cảnh Agent → schema hoặc kết quả nghiệp vụ JSON.
 * =====================================================================
 */
class ListDueDebtsTool implements StudioToolContract, HasToolMetadataContract, WorkflowCallableToolContract
{
    use ExposesWorkflowToolSchema;

    private const DEFAULT_DAYS = 5;

    private const MIN_DAYS = 1;

    private const MAX_DAYS = 365;

    private const DEFAULT_LIMIT = 20;

    private const MIN_LIMIT = 1;

    private const MAX_LIMIT = 50;

    /**
     * CHỨC NĂNG: Khai báo loại thực thi Workflow. INPUT: Không có. OUTPUT: KIND_PHP.
     */
    public function workflowExecutionKind(): string
    {
        return WorkflowCallableToolContract::KIND_PHP;
    }

    /**
     * CHỨC NĂNG: Gom nhóm công cụ trên Workflow. INPUT: Không có. OUTPUT: Nhãn tiếng Việt.
     */
    public function workflowCategoryLabel(): string
    {
        return 'Đơn hàng & Công nợ';
    }

    /**
     * CHỨC NĂNG: Dùng chung tham số cho Workflow và SDK. INPUT: Không có. OUTPUT: Danh sách trường.
     */
    public function workflowFieldsSchema(): array
    {
        return [
            [
                'key' => 'days', 'type' => 'integer', 'label' => 'Số ngày quá hạn sau giao hàng (1-365)', 'default' => 5,
                'description' => 'Số ngày đã trôi qua kể từ ngày giao hàng để coi là nợ quá hạn (từ 1 đến 365, mặc định 5).',
            ],
            [
                'key' => 'limit', 'type' => 'integer', 'label' => 'Số đơn liệt kê tối đa (1-50)', 'default' => 20,
                'description' => 'Số đơn tối đa liệt kê trong `items` (từ 1 đến 50, mặc định 20; `total_orders` và `total_remaining` vẫn tính trên toàn bộ đơn quá hạn).',
            ],
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo công cụ tra cứu đơn nợ quá hạn với bộ tìm kiếm tùy chọn.
     * =====================================================================
     * INPUT : ?OverdueDebtOrderFinder $finder.
     * OUTPUT: instance ListDueDebtsTool.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function __construct(
        protected ?OverdueDebtOrderFinder $finder = null,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả mã định danh duy nhất của công cụ.
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: string `'order.list_due_debts'`.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function key(): string
    {
        return 'order.list_due_debts';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả slug module sở hữu công cụ.
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: string `'order'`.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function module(): string
    {
        return 'order';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả nhãn hiển thị tiếng Việt trên giao diện chọn công cụ.
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: string.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function label(): string
    {
        return 'Danh sách đơn nợ quá hạn';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả mô tả hướng dẫn LLM cách dùng công cụ tra cứu nợ quá hạn.
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: string.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function description(): string
    {
        return 'Dùng khi chủ shop hỏi các đơn hàng đã giao quá N ngày mà khách chưa trả đủ (kể cả đơn đã từng báo nợ). Công cụ chỉ đọc dữ liệu, không gửi tin nhắn và không thay đổi hệ thống. Số lượng đơn và tổng tiền còn thiếu luôn lấy trực tiếp từ trường `total_orders` và `total_remaining`, không tự cộng thủ công từ danh sách `items`.';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả tên quyền Spatie bắt buộc để sử dụng công cụ.
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: ?string `'order.view'`.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function requiredPermission(): ?string
    {
        return 'order.view';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Khai báo phân loại công cụ nghiệp vụ đặc thù của module.
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: string (`TYPE_SPECIFIC`).
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_SPECIFIC;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Khai báo mức tác động chỉ đọc dữ liệu (`IMPACT_READ`).
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: string (`IMPACT_READ`).
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_READ;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Dựng adapter `Laravel\Ai\Contracts\Tool` gắn ngữ cảnh chạy.
     * =====================================================================
     * INPUT : AgentExecutionContextContract $context.
     * OUTPUT: Tool.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        /** CHỨC NĂNG FILE: Adapter SDK; INPUT: owner, context. OUTPUT: mô tả, schema, kết quả handle(). */
        return new class($owner, $context) implements Tool
        {
            /** CHỨC NĂNG: Khởi tạo công cụ với dịch vụ hoặc ngữ cảnh tùy chọn. INPUT: dịch vụ/ngữ cảnh. OUTPUT: đối tượng công cụ. */
            public function __construct(
                protected ListDueDebtsTool $owner,
                protected AgentExecutionContextContract $context,
            ) {}

            /** CHỨC NĂNG: Hướng dẫn Agent sử dụng công cụ. INPUT: không có. OUTPUT: chuỗi mô tả. */
            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            /** CHỨC NĂNG: Chuyển tham số SDK cho công cụ nghiệp vụ. INPUT: $request. OUTPUT: JSON; gọi nghiệp vụ của Tool. */
            public function handle(Request $request): Stringable|string
            {
                return $this->owner->execute($request->all(), $this->context);
            }

            /** CHỨC NĂNG: Dựng schema dùng chung, giữ ràng buộc SDK. INPUT: $schema. OUTPUT: mảng thuộc tính SDK. */
            public function schema(JsonSchema $schema): array
            {
                $props = $this->owner->buildSdkSchemaFromWorkflowFields($schema);
                $props['days']->min(1)->max(365);
                $props['limit']->min(1)->max(50);

                return $props;
            }
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tra cứu danh sách đơn nợ quá hạn và trả JSON tổng hợp kèm chi tiết giới hạn theo `limit`.
     * =====================================================================
     * INPUT : array<string, mixed> $args, AgentExecutionContextContract $context.
     * OUTPUT: string JSON danh sách đơn nợ quá hạn (không chứa SĐT, địa chỉ, ID khách).
     * SIDE EFFECT: Chỉ đọc DB và contract đọc ngày giao / trạng thái tin báo nợ.
     * =====================================================================
     *
     * @param  array<string, mixed>  $args
     */
    public function execute(array $args, AgentExecutionContextContract $context): string
    {
        $days = $this->parseDays($args);
        if ($days === null) {
            return $this->encodeJson([
                'ok'      => false,
                'message' => 'Số ngày phải từ 1 đến 365.',
            ]);
        }

        $limit = $this->parseLimit($args);
        $finder = $this->finder();

        $overdueOrders = $finder->overdue($days);
        $totalOrders = $overdueOrders->count();
        $totalRemaining = round(
            (float) $overdueOrders->sum(static fn (DueDebtOrderDto $item): float => $item->remainingAmount),
            2,
        );

        $sliced = $overdueOrders->take($limit)->values();
        $slicedOrderIds = $sliced
            ->map(static fn (DueDebtOrderDto $item): int => (int) $item->order->id)
            ->all();

        $alertedLookup = $slicedOrderIds !== []
            ? array_flip($finder->alertedOrderIds($slicedOrderIds))
            : [];

        $nowVn = Carbon::now(OrderNoticeConfig::TIMEZONE);
        $items = [];

        foreach ($sliced as $item) {
            $order = $item->order;
            $orderCode = trim((string) $order->order_code) !== '' ? (string) $order->order_code : ('#' . $order->id);
            $deliveredVn = $item->deliveredAt->copy()->timezone(OrderNoticeConfig::TIMEZONE);
            $daysSinceDelivery = max(0, (int) floor($deliveredVn->diffInDays($nowVn)));

            $items[] = [
                'order_code'          => $orderCode,
                'customer_name'       => $this->sanitizeCustomerName($order->customer?->name),
                'delivered_at'        => $deliveredVn->format('Y-m-d'),
                'days_since_delivery' => $daysSinceDelivery,
                'remaining_amount'    => $item->remainingAmount,
                'already_alerted'     => isset($alertedLookup[(int) $order->id]),
            ];
        }

        return $this->encodeJson([
            'ok'              => true,
            'days'            => $days,
            'total_orders'    => $totalOrders,
            'total_remaining' => $totalRemaining,
            'items'           => $items,
        ]);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy bộ tìm kiếm đơn nợ quá hạn từ constructor hoặc container Laravel.
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: OverdueDebtOrderFinder.
     * SIDE EFFECT: Resolve từ service container nếu chưa truyền qua constructor.
     * =====================================================================
     */
    private function finder(): OverdueDebtOrderFinder
    {
        return $this->finder ?? app(OverdueDebtOrderFinder::class);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đọc và kiểm tra hợp lệ tham số `days` trong khoảng 1–365 (bỏ trống trả 5).
     * =====================================================================
     * INPUT : array<string, mixed> $args.
     * OUTPUT: ?int (`null` khi giá trị không phải số nguyên hợp lệ hoặc ngoài 1–365).
     * SIDE EFFECT: Không có.
     * =====================================================================
     *
     * @param  array<string, mixed>  $args
     */
    private function parseDays(array $args): ?int
    {
        if (! array_key_exists('days', $args) || $args['days'] === null) {
            return self::DEFAULT_DAYS;
        }

        $raw = $args['days'];
        if (is_string($raw) && trim($raw) === '') {
            return self::DEFAULT_DAYS;
        }

        if (is_int($raw)) {
            $days = $raw;
        } elseif (is_string($raw) && preg_match('/^-?\d+$/', trim($raw)) === 1) {
            $days = (int) trim($raw);
        } elseif (is_float($raw) && is_finite($raw) && floor($raw) === $raw) {
            $days = (int) $raw;
        } else {
            return null;
        }

        if ($days < self::MIN_DAYS || $days > self::MAX_DAYS) {
            return null;
        }

        return $days;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đọc và kẹp tham số `limit` về khoảng 1–50 (bỏ trống hoặc không hợp lệ trả 20).
     * =====================================================================
     * INPUT : array<string, mixed> $args.
     * OUTPUT: int trong khoảng 1–50.
     * SIDE EFFECT: Không có.
     * =====================================================================
     *
     * @param  array<string, mixed>  $args
     */
    private function parseLimit(array $args): int
    {
        if (! array_key_exists('limit', $args) || $args['limit'] === null) {
            return self::DEFAULT_LIMIT;
        }

        $raw = $args['limit'];
        if (is_bool($raw) || (is_string($raw) && trim($raw) === '') || ! is_numeric($raw)) {
            return self::DEFAULT_LIMIT;
        }

        $limit = (int) $raw;

        return max(self::MIN_LIMIT, min(self::MAX_LIMIT, $limit));
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Làm sạch tên khách hàng (xóa xuống dòng, rỗng thì trả "Khách lẻ").
     * =====================================================================
     * INPUT : ?string $name.
     * OUTPUT: string.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    private function sanitizeCustomerName(?string $name): string
    {
        $clean = trim((string) preg_replace('/\s*[\r\n]+\s*/', ' ', (string) $name));

        return $clean !== '' ? $clean : 'Khách lẻ';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Mã hóa payload phản hồi sang chuỗi JSON giữ nguyên tiếng Việt.
     * =====================================================================
     * INPUT : array<string, mixed> $payload.
     * OUTPUT: string JSON.
     * SIDE EFFECT: Không có.
     * =====================================================================
     *
     * @param  array<string, mixed>  $payload
     */
    private function encodeJson(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    }
}
