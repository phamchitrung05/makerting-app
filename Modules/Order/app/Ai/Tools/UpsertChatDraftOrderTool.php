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
use Modules\Core\Exceptions\PossibleDuplicateCustomerException;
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

    private const CENTER_AGENT_CODE = 'studio.central_assistant';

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
        return 'Tạo mới hoặc cập nhật 1 Đơn nháp (status="draft", source="ai_agent") khi chủ shop @tag giao việc lên đơn hoặc khách chốt rõ ràng. Không giữ chỗ tồn kho. Ưu tiên đơn giá Chủ shop/Nhân viên chốt trực tiếp trong box chat (truyền unit_price + price_source="owner_chat"); nếu không có giá riêng thì server tự khóa giá DB. Riêng Center Agent (Mai) được phép tạo đơn nháp trực tiếp bằng customer_id (không cần inbox_conversation_id khi khách CRM chưa có ô chat). Khi hội thoại đã có đơn được xác nhận và khách nói rõ muốn đặt THÊM đơn khác, truyền is_new_order=true để tạo đơn nháp mới mà không đụng đơn cũ (không bật nếu khách chỉ muốn sửa đơn cũ). Nếu server trả về code="POSSIBLE_DUPLICATE_CUSTOMER", hãy đối chiếu danh sách candidates: nếu khớp rõ với khách cũ thì gọi lại với customer_id đó; nếu còn phân vân giữa nhiều khách thì hỏi lại chủ shop chọn; chỉ đặt confirm_create_new_customer=true khi chắc chắn là khách mới hoàn toàn. Trả về order_id và order_code để gọi tiếp order.render_quote_image.';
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
                        ->min(0)
                        ->nullable()
                        ->description('ID hội thoại khách hàng OmniInbox (Agent tư vấn tự lấy từ ngữ cảnh; Center Agent BẮT BUỘC để null hoặc 0 khi lên đơn trực tiếp theo customer_id, TUYỆT ĐỐI không truyền ID phòng Báo cáo/Điều hành).'),
                    'customer_id' => $schema->integer()
                        ->min(0)
                        ->nullable()
                        ->description('ID khách hàng CRM lấy từ studio.query_data(entity="customer") — CHỈ dành riêng cho Center Agent (Mai) tạo đơn nháp trực tiếp cho khách chưa có ô chat. Để null nếu không dùng.'),
                    'order_id' => $schema->integer()
                        ->min(0)
                        ->nullable()
                        ->description('Chỉ truyền ID đơn nháp AI có sẵn khi cần CẬP NHẬT lại; khi TẠO ĐƠN MỚI BẮT BUỘC để null hoặc 0 (TUYỆT ĐỐI không điền 1).'),
                    'items_json' => $schema->string()
                        ->required()
                        ->description('Chuỗi JSON danh sách sản phẩm lấy đúng ID thật từ studio.query_data(entity="product", includes=["variants"]): [{"product_id":8,"product_variant_id":null,"quantity":1000,"product_service_id":1,"note":"Nội dung in / thiết kế"}]. Lấy product_service_id từ available_services của sản phẩm (hoặc truyền service_name:"in ly") khi có dịch vụ đi kèm. Nếu Chủ shop/Nhân viên đã chủ động chốt đơn giá riêng trong box chat (vd "giá 19.000đ/tờ"), BẮT BUỘC truyền thêm "unit_price":19000,"price_source":"owner_chat","price_override_reason":"Chủ shop chốt 19k/tờ trong chat". Khi không có giá riêng từ Chủ shop thì KHÔNG truyền price_source để server khóa giá DB.'),
                    'note' => $schema->string()
                        ->nullable()
                        ->description('Ghi chú chung của đơn nháp (tùy chọn, để null nếu không có).'),
                    'expected_delivery_at' => $schema->string()
                        ->nullable()
                        ->description('Ngày giao dự kiến dạng YYYY-MM-DD (tùy chọn, để null nếu không có).'),
                    'shipping_method_id' => $schema->integer()
                        ->min(0)
                        ->nullable()
                        ->description('ID phương thức vận chuyển (tùy chọn; để null hoặc 0 nếu dùng mặc định, không tự đoán số 1).'),
                    'customer_name' => $schema->string()
                        ->nullable()
                        ->description('Tên khách fallback khi contact chưa có tên hoặc chưa liên kết CRM (tùy chọn, để null nếu đã có customer_id).'),
                    'customer_phone' => $schema->string()
                        ->nullable()
                        ->description('SĐT khách fallback khi contact chưa có SĐT (tùy chọn, để null nếu đã có customer_id).'),
                    'customer_address' => $schema->string()
                        ->nullable()
                        ->description('Địa chỉ khách fallback khi contact chưa có địa chỉ (tùy chọn, để null nếu đã có customer_id).'),
                    'confirm_create_new_customer' => $schema->boolean()
                        ->nullable()
                        ->description('Mặc định false. CHỈ đặt true khi server đã cảnh báo POSSIBLE_DUPLICATE_CUSTOMER nhưng chủ shop xác nhận đây là khách hàng hoàn toàn mới khác với danh sách gợi ý.'),
                    'is_new_order' => $schema->boolean()
                        ->nullable()
                        ->description('Mặc định false. CHỈ đặt true khi khách nói rõ muốn đặt THÊM một đơn khác trong khi đơn trước đã được xác nhận; khách đổi số lượng hoặc nội dung đơn cũ thì KHÔNG bật.'),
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

        $isCenterAgent = trim((string) $context->variable('agent_code', '')) === self::CENTER_AGENT_CODE;
        $isExecutiveRoom = (bool) $context->variable('is_executive_room', false);

        $contextConvId = $context->variable('inbox_conversation_id') ?? $context->variable('conversation_id');
        $explicitConvId = isset($args['inbox_conversation_id']) && is_numeric($args['inbox_conversation_id'])
            ? (int) $args['inbox_conversation_id']
            : 0;
        $explicitCustomerId = isset($args['customer_id']) && is_numeric($args['customer_id'])
            ? (int) $args['customer_id']
            : 0;
        $explicitOrderId = isset($args['order_id']) && is_numeric($args['order_id'])
            ? (int) $args['order_id']
            : 0;

        $rawItems = $args['items'] ?? ($args['items_json'] ?? null);
        if (is_string($rawItems)) {
            $decoded = json_decode($rawItems, true);
            $rawItems = is_array($decoded) ? $decoded : [];
        }

        $explicitShippingMethodId = isset($args['shipping_method_id']) && is_numeric($args['shipping_method_id']) && (int) $args['shipping_method_id'] > 0
            ? (int) $args['shipping_method_id']
            : null;

        $payload = [
            'items'                => is_array($rawItems) ? $rawItems : [],
            'note'                 => $args['note'] ?? null,
            'expected_delivery_at' => $args['expected_delivery_at'] ?? null,
            'shipping_method_id'   => $explicitShippingMethodId,
            'customer_id'          => $explicitCustomerId > 0 ? $explicitCustomerId : null,
            'order_id'             => $explicitOrderId > 0 ? $explicitOrderId : null,
            'customer_name'               => $args['customer_name'] ?? null,
            'customer_phone'              => $args['customer_phone'] ?? null,
            'customer_address'            => $args['customer_address'] ?? null,
            'confirm_create_new_customer' => (bool) ($args['confirm_create_new_customer'] ?? false),
        ];

        // Chế độ tạo đơn nháp độc lập theo `customer_id` — CHỈ MỞ DUY NHẤT cho Center Agent (`studio.central_assistant`).
        $shouldUseStandaloneMode = false;
        if ($isCenterAgent) {
            $passedExecutiveRoomId = $isExecutiveRoom
                && is_numeric($contextConvId)
                && (int) $contextConvId > 0
                && $explicitConvId === (int) $contextConvId;

            if ($explicitConvId <= 0 || $passedExecutiveRoomId || $explicitCustomerId > 0 || $explicitOrderId > 0) {
                $shouldUseStandaloneMode = true;
            }
        } elseif ($explicitCustomerId > 0 && $explicitConvId <= 0 && (! is_numeric($contextConvId) || (int) $contextConvId <= 0)) {
            throw new InvalidArgumentException('Chỉ Center Agent (Mai) mới được phép tạo đơn nháp trực tiếp theo customer_id không gắn hội thoại.');
        }

        $conversationId = 0;
        if (! $shouldUseStandaloneMode) {
            $rawConvId = $explicitConvId > 0 ? $explicitConvId : $contextConvId;
            $conversationId = is_numeric($rawConvId) ? (int) $rawConvId : 0;

            if ($conversationId <= 0) {
                throw new InvalidArgumentException('Thiếu inbox_conversation_id hợp lệ để tạo đơn nháp từ hội thoại.');
            }

            // Chặn tạo nhầm sang hội thoại khác khi Agent tư vấn đang gắn cứng vào 1 cuộc chat cụ thể.
            if (! $isCenterAgent && is_numeric($contextConvId) && (int) $contextConvId > 0 && $conversationId !== (int) $contextConvId) {
                throw new InvalidArgumentException('Không thể thao tác đơn nháp cho hội thoại khác với phiên chat hiện tại.');
            }

            $payload['is_new_order'] = (bool) ($args['is_new_order'] ?? false);
        }

        try {
            $result = $shouldUseStandaloneMode
                ? $this->service()->upsertStandaloneDraftForCenterAgent(
                    payload: $payload,
                    userId: $context->userId(),
                )
                : $this->service()->upsertDraftFromChat(
                    conversationId: $conversationId,
                    payload: $payload,
                    userId: $context->userId(),
                );
        } catch (PossibleDuplicateCustomerException $e) {
            return (string) json_encode([
                'ok'         => false,
                'code'       => 'POSSIBLE_DUPLICATE_CUSTOMER',
                'error'      => $e->getMessage(),
                'candidates' => $e->candidates,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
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
