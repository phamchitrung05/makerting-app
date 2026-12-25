<?php

namespace Modules\Order\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Order\Services\OrderChatDraftService;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `order.upsert_draft_from_chat` — cho phép AI Agent
 * tạo mới hoặc cập nhật **Đơn nháp (`status = draft`, `source = ai_agent`)**
 * gắn với hội thoại OmniInbox hiện tại.
 * =====================================================================
 *
 * Bảo vệ an toàn:
 * - Bắt buộc quyền `order.create` (`impact_level = write`).
 * - Chặn tuyệt đối khi đang ở chế độ `analysis_only = true`, phòng
 *   `is_training_room = true`, hoặc thiếu `inbox_conversation_id`.
 * - Không tin đơn giá do LLM gửi: ủy quyền toàn bộ sang `OrderChatDraftService`
 *   (tự khóa giá từ DB, không giữ chỗ tồn kho và không cộng doanh thu KPI
 *   khi đơn còn ở trạng thái `draft`).
 * =====================================================================
 */
class UpsertChatDraftOrderTool implements StudioToolContract, HasToolMetadataContract
{
    public const KEY = 'order.upsert_draft_from_chat';

    public function __construct(
        protected ?OrderChatDraftService $draftService = null,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'order';
    }

    public function label(): string
    {
        return 'Tạo / Cập nhật đơn nháp từ hội thoại';
    }

    public function description(): string
    {
        return 'Tạo mới hoặc cập nhật 1 Đơn nháp (status="draft", source="ai_agent") cho hội thoại hiện tại khi chủ shop @tag giao việc lên đơn hoặc khách chốt rõ ràng. Không giữ chỗ tồn kho. Ưu tiên đơn giá Chủ shop/Nhân viên đã chốt trực tiếp trong box chat (truyền unit_price + price_source="owner_chat"); nếu Chủ shop không chốt giá riêng thì server tự khóa giá từ DB theo product_id/product_variant_id. Trả về order_id và order_code để gọi tiếp order.render_quote_image.';
    }

    public function requiredPermission(): ?string
    {
        return 'order.create';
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
                protected UpsertChatDraftOrderTool $owner,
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
                    'inbox_conversation_id' => $schema->integer()
                        ->min(1)
                        ->description('ID hội thoại OmniInbox (tự động lấy từ ngữ cảnh nếu không truyền).'),
                    'items_json' => $schema->string()
                        ->description('Chuỗi JSON danh sách sản phẩm lấy đúng ID thật từ studio.query_data(entity="product"): [{"product_id":32,"product_variant_id":18,"quantity":1,"product_service_id":null,"note":"Nội dung in / thiết kế"}]. Nếu Chủ shop/Nhân viên đã chủ động chốt đơn giá riêng trong box chat (vd "giá 19.000đ/tờ"), BẮT BUỘC truyền thêm "unit_price":19000,"price_source":"owner_chat","price_override_reason":"Chủ shop chốt 19k/tờ trong chat". Khi khách tự chốt không có giá riêng từ Chủ shop thì KHÔNG truyền price_source để server khóa giá DB.'),
                    'note' => $schema->string()
                        ->description('Ghi chú chung của đơn nháp (tùy chọn).'),
                    'expected_delivery_at' => $schema->string()
                        ->description('Ngày giao dự kiến dạng YYYY-MM-DD (tùy chọn).'),
                    'shipping_method_id' => $schema->integer()
                        ->min(1)
                        ->description('ID phương thức vận chuyển (tùy chọn).'),
                    'customer_name' => $schema->string()
                        ->description('Tên khách fallback khi contact chưa có tên hoặc chưa liên kết CRM (tùy chọn).'),
                    'customer_phone' => $schema->string()
                        ->description('SĐT khách fallback khi contact chưa có SĐT (tùy chọn).'),
                    'customer_address' => $schema->string()
                        ->description('Địa chỉ khách fallback khi contact chưa có địa chỉ (tùy chọn).'),
                ];
            }
        };
    }

    /**
     * @param  array<string, mixed>  $args
     */
    public function execute(array $args, AgentExecutionContextContract $context): string
    {
        if ((bool) $context->variable('analysis_only', false)) {
            throw new InvalidArgumentException('Không được phép tạo hoặc sửa đơn nháp khi đang ở chế độ chỉ phân tích (analysis_only).');
        }

        if ((bool) $context->variable('is_training_room', false)) {
            throw new InvalidArgumentException('Không được phép tạo hoặc sửa đơn nháp trong Phòng Train AI.');
        }

        $contextConvId = $context->variable('inbox_conversation_id') ?? $context->variable('conversation_id');
        $rawConvId = $args['inbox_conversation_id'] ?? $contextConvId;
        $conversationId = is_numeric($rawConvId) ? (int) $rawConvId : 0;

        if ($conversationId <= 0) {
            throw new InvalidArgumentException('Thiếu inbox_conversation_id hợp lệ để tạo đơn nháp từ hội thoại.');
        }

        // Chặn tạo nhầm sang hội thoại khác khi ngữ cảnh đang gắn cứng vào 1 cuộc chat cụ thể.
        if (is_numeric($contextConvId) && (int) $contextConvId > 0 && $conversationId !== (int) $contextConvId) {
            throw new InvalidArgumentException('Không thể thao tác đơn nháp cho hội thoại khác với phiên chat hiện tại.');
        }

        $rawItems = $args['items'] ?? ($args['items_json'] ?? null);
        if (is_string($rawItems)) {
            $decoded = json_decode($rawItems, true);
            $rawItems = is_array($decoded) ? $decoded : [];
        }

        $payload = [
            'items'                => is_array($rawItems) ? $rawItems : [],
            'note'                 => $args['note'] ?? null,
            'expected_delivery_at' => $args['expected_delivery_at'] ?? null,
            'shipping_method_id'   => $args['shipping_method_id'] ?? null,
            'customer_name'        => $args['customer_name'] ?? null,
            'customer_phone'       => $args['customer_phone'] ?? null,
            'customer_address'     => $args['customer_address'] ?? null,
        ];

        try {
            $result = $this->service()->upsertDraftFromChat(
                conversationId: $conversationId,
                payload: $payload,
                userId: $context->userId(),
            );
        } catch (ValidationException $e) {
            $firstMessage = collect($e->errors())->flatten()->first() ?? $e->getMessage();

            return (string) json_encode([
                'ok'     => false,
                'error'  => (string) $firstMessage,
                'errors' => $e->errors(),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $order = $result['order'];
        $itemsSummary = $order->items->map(static fn ($item): array => [
            'product_id'         => $item->product_id ? (int) $item->product_id : null,
            'product_variant_id' => $item->product_variant_id ? (int) $item->product_variant_id : null,
            'product_name'       => (string) $item->product_name,
            'variant_name'       => $item->variant_name,
            'sku'                => $item->sku,
            'quantity'           => (int) $item->quantity,
            'unit'               => (string) ($item->unit ?: 'cái'),
            'unit_price'         => (float) $item->unit_price,
            'line_total'         => (float) $item->line_total,
            'service_name'       => $item->service_name,
            'service_total'      => (float) $item->service_total,
            'note'               => $item->note,
        ])->values()->all();

        return (string) json_encode([
            'ok'           => true,
            'action'       => $result['action'],
            'order_id'     => $result['order_id'],
            'order_code'   => $result['order_code'],
            'status'       => $result['status'],
            'source'       => $result['source'],
            'customer_id'  => $result['customer_id'],
            'subtotal'     => $result['subtotal'],
            'service_fee'  => $result['service_fee'],
            'total_amount' => $result['total_amount'],
            'items_count'  => $result['items_count'],
            'items'        => $itemsSummary,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    protected function service(): OrderChatDraftService
    {
        return $this->draftService ?? app(OrderChatDraftService::class);
    }
}
