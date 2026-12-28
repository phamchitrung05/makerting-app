<?php

namespace Modules\Order\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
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
 * =====================================================================
 */
class RenderOrderQuoteImageTool implements StudioToolContract, HasToolMetadataContract
{
    public function __construct(
        protected ?OrderQuoteImageService $quoteImageService = null,
    ) {}

    public function key(): string
    {
        return 'order.render_quote_image';
    }

    public function module(): string
    {
        return 'order';
    }

    public function label(): string
    {
        return 'Kết xuất Ảnh Đơn Đặt Hàng';
    }

    public function description(): string
    {
        return 'Kết xuất HTML đơn đặt hàng / phiếu tính tiền Malibu Print (kèm mã QR thanh toán và bảng tính tiền chính xác) thành ảnh PNG nét cao, lưu vào thư viện Media thư mục "Ảnh Đơn Đặt Hàng" và tự động đính kèm gửi khách xem lại. Nếu hội thoại đã có đơn hàng (như liệt kê ở mục 1) hoặc không nhớ mã đơn, có thể truyền `order_id`/`order_code` hoặc để trống cả hai — hệ thống tự lấy đơn mới nhất chưa hủy của hội thoại hiện tại.';
    }

    public function requiredPermission(): ?string
    {
        return 'order.view';
    }

    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_SPECIFIC;
    }

    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_WRITE;
    }

    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        return new class($owner, $context) implements Tool
        {
            public function __construct(
                protected RenderOrderQuoteImageTool $owner,
                protected AgentExecutionContextContract $context,
            ) {}

            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            public function handle(Request $request): Stringable|string
            {
                return $this->owner->execute($request->all(), $this->context);
            }

            public function schema(JsonSchema $schema): array
            {
                return [
                    'order_id' => $schema->integer()
                        ->min(0)
                        ->nullable()
                        ->description('ID đơn hàng thật trong hệ thống (tùy chọn; xem mục "Đơn hàng hiện có của hội thoại này". Nếu để trống/0 và không truyền order_code/items_json, hệ thống tự lấy đơn mới nhất chưa hủy của hội thoại hiện tại).'),
                    'order_code' => $schema->string()
                        ->nullable()
                        ->description('Mã đơn hàng thật (ví dụ: ODR-251226-007) — ưu tiên nếu bạn không chắc order_id chính xác.'),
                    'mode' => $schema->string()
                        ->enum(['quote', 'order'])
                        ->description('Loại tiêu đề phiếu: "quote" (PHIẾU BÁO GIÁ, mặc định) hoặc "order" (ĐƠN ĐẶT HÀNG).'),
                    'quote_code' => $schema->string()
                        ->description('Mã phiếu báo giá tùy chọn khi chưa có order_id.'),
                    'customer_name' => $schema->string()
                        ->description('Tên khách hàng hiển thị trên phiếu (dùng khi báo giá tạm tính chưa có order_id).'),
                    'customer_phone' => $schema->string()
                        ->description('SĐT khách hàng hiển thị trên phiếu.'),
                    'customer_address' => $schema->string()
                        ->description('Địa chỉ khách hàng hiển thị trên phiếu.'),
                    'payment_status' => $schema->string()
                        ->description('Nhãn trạng thái thanh toán (mặc định "Báo giá tham khảo" hoặc "Chưa thanh toán").'),
                    'expected_delivery_at' => $schema->string()
                        ->description('Ngày giao hàng dự kiến (YYYY-MM-DD, tùy chọn).'),
                    'note' => $schema->string()
                        ->description('Ghi chú chung hiển thị trên phiếu.'),
                    'discount_amount' => $schema->number()
                        ->min(0)
                        ->description('Tiền giảm giá VNĐ (tùy chọn).'),
                    'shipping_fee' => $schema->number()
                        ->min(0)
                        ->description('Phí giao hàng VNĐ (tùy chọn).'),
                    'items_json' => $schema->string()
                        ->description('Chuỗi JSON danh sách sản phẩm khi báo giá tạm tính (chưa có order_id): [{"product_name":"Ly PP 650ml","sku":"A-650ml","quantity":1000,"unit":"cái","unit_price":510,"service_name":"Dịch vụ in ly","service_unit_price":170,"note":""}].'),
                    'force_refresh' => $schema->boolean()
                        ->description('Đặt true nếu muốn ép kết xuất lại ảnh mới thay vì dùng bản cache.'),
                ];
            }
        };
    }

    /**
     * @param  array<string, mixed>  $args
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

    protected function service(): OrderQuoteImageService
    {
        return $this->quoteImageService ?? app(OrderQuoteImageService::class);
    }
}
