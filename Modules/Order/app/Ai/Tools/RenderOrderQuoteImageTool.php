<?php

namespace Modules\Order\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\Contracts\WorkflowCallableToolContract;
use Modules\Core\Traits\ExposesWorkflowToolSchema;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Models\Order;
use Modules\Order\Services\OrderQuoteImageService;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `order.render_quote_image` — kết xuất HTML phiếu
 * đơn đặt hàng / báo giá đơn (`order::print`) thành ảnh PNG sắc nét và lưu
 * thẳng vào thư viện Media folder **`Ảnh Đơn Đặt Hàng`**.
 * =====================================================================
 *
 * Hỗ trợ 2 chế độ:
 * 1. Từ đơn hàng thật (`order_id` hoặc `order_code`).
 * 2. Từ danh sách món tạm tính (`items`) khi chưa tạo đơn hàng (PHP tự tính tiền).
 *
 * Khi chạy thành công, `AiReplyPostProcessor` tự động đính kèm ảnh PNG
 * này vào tin nhắn gửi khách trên Zalo / Facebook Messenger.
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(), key(), module(), label(), description(), requiredPermission(): khởi tạo và metadata.
 * - toolType(), impactLevel(), toSdkTool(): phân loại và adapter SDK.
 * - execute(), service(), hasExplicitItemsPayload(), resolveLatestConversationOrder(): kết xuất phiếu và tìm đơn.
 * - workflowExecutionKind(), workflowCategoryLabel(), workflowFieldsSchema(): loại, nhóm và schema Workflow.
 * - Adapter SDK: __construct(), description(), handle(), schema(): nhận ngữ cảnh, gọi Tool và dựng schema.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): tham số và ngữ cảnh Agent → schema hoặc kết quả nghiệp vụ JSON.
 * =====================================================================
 */
class RenderOrderQuoteImageTool implements StudioToolContract, HasToolMetadataContract, WorkflowCallableToolContract
{
    use ExposesWorkflowToolSchema;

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
                'key' => 'mode', 'type' => 'select', 'label' => 'Loại tiêu đề phiếu', 'default' => 'quote',
                'options' => [['value' => 'quote', 'label' => 'Phiếu báo giá (quote)'], ['value' => 'order', 'label' => 'Đơn đặt hàng (order)']],
                'description' => 'Loại tiêu đề phiếu: "quote" (PHIẾU BÁO GIÁ, mặc định) hoặc "order" (ĐƠN ĐẶT HÀNG).',
            ],
            [
                'key' => 'order_id', 'type' => 'integer', 'label' => 'ID đơn hàng', 'placeholder' => '{{ state.draft_order.order_id }}',
                'description' => 'ID đơn hàng thật trong hệ thống (tùy chọn; xem mục "Đơn hàng hiện có của hội thoại này". Nếu để trống/0 và không truyền order_code/items_json, hệ thống tự lấy đơn mới nhất chưa hủy của hội thoại hiện tại).',
            ],
            [
                'key' => 'order_code', 'type' => 'text', 'label' => 'Mã đơn hàng', 'placeholder' => '{{ state.draft_order.order_code }}',
                'description' => 'Mã đơn hàng thật (ví dụ: ODR-251226-007) — ưu tiên nếu bạn không chắc order_id chính xác.',
            ],
            [
                'key' => 'items_json', 'type' => 'json', 'label' => 'Danh sách món tạm tính (JSON khi chưa tạo đơn)',
                'description' => 'Chuỗi JSON danh sách sản phẩm khi báo giá tạm tính (chưa có order_id): [{"product_name":"Ly PP 650ml","sku":"A-650ml","quantity":1000,"unit":"cái","unit_price":510,"service_name":"Dịch vụ in ly","service_unit_price":170,"note":""}].',
            ],
            [
                'key' => 'quote_code', 'type' => 'text', 'label' => 'Mã phiếu báo giá tạm',
                'description' => 'Mã phiếu báo giá tùy chọn khi chưa có order_id.',
            ],
            [
                'key' => 'customer_name', 'type' => 'text', 'label' => 'Tên khách trên phiếu',
                'description' => 'Tên khách hàng hiển thị trên phiếu (dùng khi báo giá tạm tính chưa có order_id).',
            ],
            [
                'key' => 'customer_phone', 'type' => 'text', 'label' => 'SĐT khách trên phiếu',
                'description' => 'SĐT khách hàng hiển thị trên phiếu.',
            ],
            [
                'key' => 'customer_address', 'type' => 'textarea', 'label' => 'Địa chỉ khách trên phiếu',
                'description' => 'Địa chỉ khách hàng hiển thị trên phiếu.',
            ],
            [
                'key' => 'payment_status', 'type' => 'text', 'label' => 'Nhãn trạng thái thanh toán',
                'description' => 'Nhãn trạng thái thanh toán (mặc định "Báo giá tham khảo" hoặc "Chưa thanh toán").',
            ],
            [
                'key' => 'expected_delivery_at', 'type' => 'text', 'label' => 'Ngày giao dự kiến (YYYY-MM-DD)',
                'description' => 'Ngày giao hàng dự kiến (YYYY-MM-DD, tùy chọn).',
            ],
            [
                'key' => 'discount_amount', 'type' => 'number', 'label' => 'Tiền giảm giá (VNĐ)',
                'description' => 'Tiền giảm giá VNĐ (tùy chọn).',
            ],
            [
                'key' => 'shipping_fee', 'type' => 'number', 'label' => 'Phí giao hàng (VNĐ)',
                'description' => 'Phí giao hàng VNĐ (tùy chọn).',
            ],
            [
                'key' => 'note', 'type' => 'textarea', 'label' => 'Ghi chú trên phiếu',
                'description' => 'Ghi chú chung hiển thị trên phiếu.',
            ],
            [
                'key' => 'force_refresh', 'type' => 'boolean', 'label' => 'Ép kết xuất lại ảnh mới (bỏ cache)', 'default' => false,
                'description' => 'Đặt true nếu muốn ép kết xuất lại ảnh mới thay vì dùng bản cache.',
            ],
        ];
    }

    /** CHỨC NĂNG: Khởi tạo công cụ với dịch vụ hoặc ngữ cảnh tùy chọn. INPUT: dịch vụ/ngữ cảnh. OUTPUT: đối tượng công cụ. */
    public function __construct(
        protected ?OrderQuoteImageService $quoteImageService = null,
    ) {}

    /** CHỨC NĂNG: Trả mã định danh công cụ. INPUT: không có. OUTPUT: string. */
    public function key(): string
    {
        return 'order.render_quote_image';
    }

    /** CHỨC NĂNG: Trả mã module sở hữu. INPUT: không có. OUTPUT: string. */
    public function module(): string
    {
        return 'order';
    }

    /** CHỨC NĂNG: Trả nhãn hiển thị tiếng Việt. INPUT: không có. OUTPUT: string. */
    public function label(): string
    {
        return 'Kết xuất Ảnh Đơn Đặt Hàng';
    }

    /** CHỨC NĂNG: Hướng dẫn Agent sử dụng công cụ. INPUT: không có. OUTPUT: chuỗi mô tả. */
    public function description(): string
    {
        return 'Kết xuất HTML đơn đặt hàng / phiếu tính tiền Malibu Print (kèm mã QR thanh toán và bảng tính tiền chính xác) thành ảnh PNG nét cao, lưu vào thư viện Media thư mục "Ảnh Đơn Đặt Hàng" và tự động đính kèm gửi khách xem lại. Nếu hội thoại đã có đơn hàng (như liệt kê ở mục 1) hoặc không nhớ mã đơn, có thể truyền `order_id`/`order_code` hoặc để trống cả hai — hệ thống tự lấy đơn mới nhất chưa hủy của hội thoại hiện tại.';
    }

    /** CHỨC NĂNG: Trả quyền bắt buộc khi gọi công cụ. INPUT: không có. OUTPUT: tên quyền. */
    public function requiredPermission(): ?string
    {
        return 'order.view';
    }

    /** CHỨC NĂNG: Phân loại công cụ nghiệp vụ. INPUT: không có. OUTPUT: TYPE_SPECIFIC. */
    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_SPECIFIC;
    }

    /** CHỨC NĂNG: Khai báo mức tác động nghiệp vụ. INPUT: không có. OUTPUT: mức tác động. */
    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_WRITE;
    }

    /** CHỨC NĂNG: Tạo adapter SDK gắn ngữ cảnh Agent. INPUT: $context. OUTPUT: Tool. */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        /** CHỨC NĂNG FILE: Adapter SDK; INPUT: owner, context. OUTPUT: mô tả, schema, kết quả handle(). */
        return new class($owner, $context) implements Tool
        {
            /** CHỨC NĂNG: Khởi tạo công cụ với dịch vụ hoặc ngữ cảnh tùy chọn. INPUT: dịch vụ/ngữ cảnh. OUTPUT: đối tượng công cụ. */
            public function __construct(
                protected RenderOrderQuoteImageTool $owner,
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
                $props['order_id']->min(0)->nullable();
                $props['order_code']->nullable();
                $props['discount_amount']->min(0);
                $props['shipping_fee']->min(0);

                return $props;
            }
        };
    }

    /**
     * CHỨC NĂNG: Kết xuất ảnh phiếu từ đơn hàng hoặc danh sách món tạm tính.
     * @param  array<string, mixed>  $args
     * INPUT: tham số và $context. OUTPUT: JSON; gọi dịch vụ đơn hàng.
     */
    public function execute(array $args, AgentExecutionContextContract $context): string
    {
        $service = $this->service();
        $mode = ($args['mode'] ?? 'quote') === 'order' ? 'order' : 'quote';
        $forceRefresh = (bool) ($args['force_refresh'] ?? false);

        $orderId = isset($args['order_id']) && is_numeric($args['order_id']) ? (int) $args['order_id'] : null;
        $orderCode = trim((string) ($args['order_code'] ?? ''));

        $order = null;
        if ($orderCode !== '') {
            $byCode = Order::query()->with(['customer', 'items'])->where('order_code', $orderCode)->first();
            if ($byCode !== null) {
                $order = $byCode;
            }
        }

        if ($order === null && $orderId !== null && $orderId > 0) {
            $order = Order::query()->with(['customer', 'items'])->find($orderId);
            if ($order === null) {
                throw new InvalidArgumentException("Không tìm thấy đơn hàng #{$orderId}.");
            }
        } elseif ($order === null && $orderCode !== '') {
            throw new InvalidArgumentException("Không tìm thấy đơn hàng mã {$orderCode}.");
        }

        // Fallback an toàn: khi AI gọi `order.render_quote_image` mà để trống `order_id`,
        // `order_code` và `items_json`, tự tìm đơn gần nhất (chưa hủy) gắn với hội thoại hiện tại.
        if ($order === null && ! $this->hasExplicitItemsPayload($args)) {
            $order = $this->resolveLatestConversationOrder($context);
        }

        if ($order !== null) {
            $document = $service->buildDocumentFromOrder($order, $mode);
            $meta = [
                'order_id'          => (int) $order->id,
                'order_code'        => (string) $order->order_code,
                'mode'              => $mode,
                'source_updated_at' => (string) ($order->updated_at ?? ''),
            ];
        } else {
            $payload = $args;
            if (! isset($payload['items']) && isset($payload['items_json'])) {
                $payload['items'] = $payload['items_json'];
            }
            $document = $service->buildDocumentFromQuotePayload($payload);
            $meta = [
                'mode'                  => $mode,
                'inbox_conversation_id' => $context->variable('inbox_conversation_id'),
            ];
        }

        $result = $service->renderAndStore(
            document: $document,
            extraMeta: array_filter($meta, static fn ($v): bool => $v !== null && $v !== ''),
            channelGroupId: $context->channelGroupId(),
            userId: $context->userId(),
            forceRefresh: $forceRefresh,
        );

        return (string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * CHỨC NĂNG: Kiểm tra caller có truyền danh sách `items` / `items_json` không rỗng hay không.
     *
     * @param  array<string, mixed>  $args
     * INPUT: $args. OUTPUT: bool.
     */
    protected function hasExplicitItemsPayload(array $args): bool
    {
        $raw = $args['items'] ?? $args['items_json'] ?? null;
        if (is_array($raw)) {
            return count($raw) > 0;
        }

        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '') {
                return false;
            }

            $decoded = json_decode($trimmed, true);

            return is_array($decoded) && count($decoded) > 0;
        }

        return false;
    }

    /**
     * CHỨC NĂNG: Tự tìm đơn gần nhất (không bị hủy) của hội thoại hiện tại để render ảnh
     * khi AI bỏ trống cả `order_id`, `order_code` lẫn `items_json`.
     * INPUT: $context. OUTPUT: đơn hàng hoặc null; chỉ đọc DB.
     */
    protected function resolveLatestConversationOrder(AgentExecutionContextContract $context): ?Order
    {
        if ((bool) $context->variable('is_executive_room', false)) {
            return null;
        }

        $conversationId = $context->variable('inbox_conversation_id');
        if (! is_numeric($conversationId) || (int) $conversationId <= 0) {
            return null;
        }

        return Order::query()
            ->with(['customer', 'items'])
            ->where('conversation_id', (int) $conversationId)
            ->where('status', '!=', OrderStatus::Cancelled->value)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first();
    }

    /** CHỨC NĂNG: Lấy dịch vụ nghiệp vụ từ thuộc tính hoặc container. INPUT: không có. OUTPUT: dịch vụ; có thể resolve container. */
    protected function service(): OrderQuoteImageService
    {
        return $this->quoteImageService ?? app(OrderQuoteImageService::class);
    }
}
