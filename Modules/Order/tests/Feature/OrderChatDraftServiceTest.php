<?php

namespace Modules\Order\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\ConversationCustomerResolverContract;
use Modules\Core\Contracts\ConversationOrderSummaryContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Customer\Models\Customer;
use Modules\Inventory\Models\InventoryItem;
use Modules\OmniInbox\Ai\Memory\CustomerProfileMemory;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\Order\Ai\Tools\RenderOrderQuoteImageTool;
use Modules\Order\Ai\Tools\UpsertChatDraftOrderTool;
use Modules\Order\Contracts\OrderDeliveryWorkflowContract;
use Modules\Order\Enums\OrderDeliveryStatus;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderSource;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Models\Order;
use Modules\Order\Services\OrderChatDraftService;
use Modules\Order\Services\OrderCustomerSummaryService;
use Modules\Order\Services\OrderLookupService;
use Modules\Order\Services\OrderQuoteImageService;
use Modules\Order\Services\OrderService;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductVariant;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test trạng thái `OrderStatus::Draft` (Đơn nháp),
 * `OrderChatDraftService`, `UpsertChatDraftOrderTool` và hợp đồng
 * `ConversationCustomerResolverContract`.
 * =====================================================================
 */
class OrderChatDraftServiceTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{product: Product, variant6x6: ProductVariant, variant4x4: ProductVariant} */
    private function seedTemProduct(int $stockQty = 9999): array
    {
        $product = Product::query()->create([
            'name'          => 'Combo 500 tem tròn / vuông',
            'sku'           => 'CB-TEM-500',
            'price'         => 110000,
            'unit'          => 'cái',
            'min_order_qty' => 1,
            'status'        => ProductStatus::Active->value,
            'has_variants'  => true,
        ]);

        $variant6x6 = ProductVariant::query()->create([
            'product_id'    => $product->id,
            'name'          => '6x6cm',
            'sku'           => 'CB-TEM-500-6X6',
            'price'         => 350000,
            'unit'          => 'cái',
            'min_order_qty' => 1,
            'stock_qty'     => $stockQty,
            'is_active'     => true,
        ]);

        $variant4x4 = ProductVariant::query()->create([
            'product_id'    => $product->id,
            'name'          => '4x4cm',
            'sku'           => 'CB-TEM-500-4X4',
            'price'         => 175000,
            'unit'          => 'cái',
            'min_order_qty' => 1,
            'stock_qty'     => $stockQty,
            'is_active'     => true,
        ]);

        return compact('product', 'variant6x6', 'variant4x4');
    }

    /** @return array{channel: InboxChannel, contact: InboxContact, conversation: InboxConversation} */
    private function seedConversation(array $contactOverrides = [], bool $isTraining = false): array
    {
        $channel = InboxChannel::query()->create([
            'code'                => 'test-zalo-order-draft-' . uniqid(),
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'auth_type'           => 'qr_session',
            'external_channel_id' => 'ext-' . uniqid(),
            'name'                => 'In Ấn Malibu Print',
            'status'              => ChannelStatus::Active->value,
            'default_ai_mode'     => ConversationAiMode::AiAuto->value,
        ]);

        $contact = InboxContact::query()->create(array_merge([
            'inbox_channel_id' => $channel->id,
            'platform'         => $channel->platform,
            'external_user_id' => 'ct-' . uniqid(),
            'display_name'     => 'KHÁCH TÚ CÁ',
            'phone'            => '0962648823',
            'phone_normalized' => '0962648823',
            'address'          => 'Gần Chợ Dinh',
        ], $contactOverrides));

        $conversation = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'thread_type'      => 'group',
            'is_training'      => $isTraining,
            'status'           => 'open',
            'ai_mode'          => ConversationAiMode::AiAuto->value,
        ]);

        return compact('channel', 'contact', 'conversation');
    }

    public function test_draft_order_skips_inventory_lock_and_revenue_kpi_until_promoted_to_pending(): void
    {
        $this->assertTrue(app()->bound(ConversationCustomerResolverContract::class));

        // Cố ý đặt tồn kho = 5 để kiểm chứng đơn nháp KHÔNG khóa tồn kho.
        ['product' => $product, 'variant6x6' => $v6, 'variant4x4' => $v4] = $this->seedTemProduct(stockQty: 5);
        ['contact' => $contact, 'conversation' => $conv] = $this->seedConversation();

        $service = app(OrderChatDraftService::class);
        $lookupService = app(OrderLookupService::class);
        $customerSummary = app(OrderCustomerSummaryService::class);

        // Lượt 1: Tạo đơn nháp (kèm giá giả = 1 để chứng minh server tự khóa giá DB).
        $created = $service->upsertDraftFromChat($conv->id, [
            'items' => [
                [
                    'product_id'         => $product->id,
                    'product_variant_id' => $v6->id,
                    'quantity'           => 10, // lớn hơn tồn kho 5 vẫn tạo được đơn nháp!
                    'unit_price'         => 1,
                    'note'               => 'Tú cá hải sản sạch Quy Nhơn, tông vàng',
                ],
            ],
            'note' => 'Lên đơn khách duyệt',
        ]);

        $this->assertSame('created', $created['action']);
        $this->assertSame(OrderStatus::Draft->value, $created['status']);
        $this->assertSame(OrderSource::AiAgent->value, $created['source']);
        $this->assertSame(3500000.0, $created['total_amount']);
        $this->assertNotNull($created['customer_id']);
        $this->assertSame($created['customer_id'], $contact->fresh()->customer_id);

        // Đơn nháp không giữ chỗ tồn kho và không cộng doanh thu KPI / tổng chi tiêu khách hàng.
        $stockRow = InventoryItem::query()->where('product_variant_id', $v6->id)->first();
        $this->assertSame(0, (int) ($stockRow?->reserved_qty ?? 0));

        $counts = $lookupService->statusCounts();
        $this->assertSame(1, $counts['draft']);
        $this->assertSame(0, $counts['pending']);
        $this->assertSame(0.0, $counts['total_revenue']);
        $this->assertSame(0.0, $customerSummary->summaryForCustomer($created['customer_id'])['total_spent']);

        // Lượt 2: Khách đổi số lượng + thêm biến thể khác -> cập nhật đúng đơn nháp cũ.
        $updated = $service->upsertDraftFromChat($conv->id, [
            'items' => [
                ['product_id' => $product->id, 'product_variant_id' => $v6->id, 'quantity' => 2],
                ['product_id' => $product->id, 'product_variant_id' => $v4->id, 'quantity' => 1],
            ],
        ]);

        $this->assertSame('updated', $updated['action']);
        $this->assertSame($created['order_id'], $updated['order_id']);
        $this->assertSame(875000.0, $updated['total_amount']);
        $this->assertSame(1, Order::query()->where('conversation_id', $conv->id)->count());

        // Khi nhân viên duyệt đơn nháp -> đơn mới (`pending`): bắt đầu giữ chỗ tồn kho & cộng doanh thu KPI.
        $promoted = app(OrderService::class)->update($updated['order'], ['status' => OrderStatus::Pending->value]);
        $this->assertSame(OrderStatus::Pending->value, $promoted->status);

        $stockAfterPromote = InventoryItem::query()->where('product_variant_id', $v6->id)->first();
        $this->assertSame(2, (int) ($stockAfterPromote?->reserved_qty ?? 0));

        $countsAfter = $lookupService->statusCounts();
        $this->assertSame(0, $countsAfter['draft']);
        $this->assertSame(1, $countsAfter['pending']);
        $this->assertSame(875000.0, $countsAfter['total_revenue']);
        $this->assertSame(875000.0, $customerSummary->summaryForCustomer($created['customer_id'])['total_spent']);
    }

    public function test_upsert_blocks_editing_when_order_is_promoted_processing_or_paid(): void
    {
        ['product' => $product, 'variant6x6' => $v6] = $this->seedTemProduct();
        ['conversation' => $conv] = $this->seedConversation();
        $service = app(OrderChatDraftService::class);

        $created = $service->upsertDraftFromChat($conv->id, [
            'items' => [['product_id' => $product->id, 'product_variant_id' => $v6->id, 'quantity' => 1]],
        ]);

        // Đã phát sinh thanh toán -> cấm AI sửa.
        Order::query()->whereKey($created['order_id'])->update([
            'payment_status' => OrderPaymentStatus::Partial->value,
            'paid_amount'    => 100000,
        ]);

        try {
            $service->upsertDraftFromChat($conv->id, [
                'items' => [['product_id' => $product->id, 'product_variant_id' => $v6->id, 'quantity' => 2]],
            ]);
            $this->fail('Expected ValidationException when draft order has payment.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('order', $e->errors());
        }

        // Nhân viên đã duyệt sang `pending` -> cấm AI sửa.
        Order::query()->whereKey($created['order_id'])->update([
            'status'         => OrderStatus::Pending->value,
            'payment_status' => OrderPaymentStatus::Unpaid->value,
            'paid_amount'    => 0,
        ]);

        $this->expectException(ValidationException::class);
        $service->upsertDraftFromChat($conv->id, [
            'items' => [['product_id' => $product->id, 'product_variant_id' => $v6->id, 'quantity' => 2]],
        ]);
    }

    public function test_upsert_tool_is_registered_enforces_guards_and_builds_quote_document(): void
    {
        $registry = app(AgentToolRegistryContract::class);
        $this->assertTrue($registry->has(UpsertChatDraftOrderTool::KEY));

        $tool = $registry->get(UpsertChatDraftOrderTool::KEY);
        $this->assertInstanceOf(UpsertChatDraftOrderTool::class, $tool);
        $this->assertSame('order.create', $tool->requiredPermission());
        $this->assertSame(HasToolMetadataContract::TYPE_SPECIFIC, $tool->toolType());
        $this->assertSame(HasToolMetadataContract::IMPACT_WRITE, $tool->impactLevel());

        ['product' => $product, 'variant6x6' => $v6] = $this->seedTemProduct();
        ['conversation' => $conv] = $this->seedConversation();

        // Guard 1: Chặn analysis_only.
        try {
            $tool->execute(
                ['items_json' => json_encode([['product_id' => $product->id, 'product_variant_id' => $v6->id, 'quantity' => 1]])],
                new AgentExecutionContext(variables: ['inbox_conversation_id' => $conv->id, 'analysis_only' => true]),
            );
            $this->fail('Expected InvalidArgumentException on analysis_only.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }

        // Guard 2: Chặn Phòng Train AI.
        try {
            $tool->execute(
                ['items_json' => json_encode([['product_id' => $product->id, 'product_variant_id' => $v6->id, 'quantity' => 1]])],
                new AgentExecutionContext(variables: ['inbox_conversation_id' => $conv->id, 'is_training_room' => true]),
            );
            $this->fail('Expected InvalidArgumentException on training room.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }

        // Guard 3: Chặn thao tác chéo sang hội thoại khác.
        try {
            $tool->execute(
                [
                    'inbox_conversation_id' => $conv->id + 999,
                    'items_json'            => json_encode([['product_id' => $product->id, 'product_variant_id' => $v6->id, 'quantity' => 1]]),
                ],
                new AgentExecutionContext(variables: ['inbox_conversation_id' => $conv->id]),
            );
            $this->fail('Expected InvalidArgumentException on cross-conversation call.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }

        // Happy path: tạo đơn nháp -> sửa số lượng -> build document phiếu báo giá phản ánh số tiền mới.
        $ctx = new AgentExecutionContext(variables: ['inbox_conversation_id' => $conv->id]);
        $res1 = json_decode($tool->execute([
            'items_json' => json_encode([['product_id' => $product->id, 'product_variant_id' => $v6->id, 'quantity' => 1, 'note' => 'Tú cá tông vàng']]),
        ], $ctx), true);
        $this->assertTrue($res1['ok']);
        $this->assertSame('created', $res1['action']);
        $this->assertSame('draft', $res1['status']);
        $this->assertSame(350000.0, (float) $res1['total_amount']);

        $res2 = json_decode($tool->execute([
            'items_json' => json_encode([['product_id' => $product->id, 'product_variant_id' => $v6->id, 'quantity' => 2, 'note' => 'Tú cá tông vàng']]),
        ], $ctx), true);
        $this->assertTrue($res2['ok']);
        $this->assertSame('updated', $res2['action']);
        $this->assertSame($res1['order_id'], $res2['order_id']);
        $this->assertSame(700000.0, (float) $res2['total_amount']);

        $draftOrder = Order::query()->with(['customer', 'items'])->findOrFail($res2['order_id']);
        $quoteDoc = app(OrderQuoteImageService::class)->buildDocumentFromOrder($draftOrder, 'quote');
        $this->assertSame('PHIẾU BÁO GIÁ', $quoteDoc['document_title']);
        $this->assertSame($draftOrder->order_code, $quoteDoc['code']);
        $this->assertSame(700000.0, (float) $quoteDoc['total']);
    }

    public function test_upsert_honors_owner_chat_price_override_and_records_internal_note(): void
    {
        ['product' => $product, 'variant6x6' => $v6] = $this->seedTemProduct();
        ['conversation' => $conv] = $this->seedConversation();
        $service = app(OrderChatDraftService::class);

        $created = $service->upsertDraftFromChat($conv->id, [
            'items' => [
                [
                    'product_id'            => $product->id,
                    'product_variant_id'    => $v6->id,
                    'quantity'              => 11,
                    'unit_price'            => 19000,
                    'price_source'          => 'owner_chat',
                    'price_override_reason' => 'Chủ shop chốt 19k/tờ cho 2 mẫu tổng 22 tờ',
                    'note'                  => 'Mẫu muối mì 7x5cm',
                ],
                [
                    'product_id'            => $product->id,
                    'product_variant_id'    => $v6->id,
                    'quantity'              => 11,
                    'unit_price'            => 19000,
                    'price_source'          => 'owner_chat',
                    'price_override_reason' => 'Chủ shop chốt 19k/tờ cho 2 mẫu tổng 22 tờ',
                    'note'                  => 'Mẫu caramel 7x5cm',
                ],
            ],
            'note' => 'Khách báo cọc 200.000đ',
        ]);

        $this->assertSame('created', $created['action']);
        $this->assertSame(OrderStatus::Draft->value, $created['status']);
        $this->assertSame(418000.0, $created['total_amount']);
        $this->assertStringContainsString('Ưu tiên giá Chủ shop chốt trong chat', (string) $created['order']->internal_note);
        $this->assertStringContainsString('19.000đ', (string) $created['order']->internal_note);
    }

    public function test_standalone_customer_draft_is_allowed_only_for_center_agent(): void
    {
        ['product' => $product, 'variant6x6' => $v6] = $this->seedTemProduct();
        $customer = Customer::query()->create([
            'name'      => 'GÁNH CHÈ',
            'phone'     => '0939263579',
            'address'   => '255D NGUYỄN THÁI HỌC',
            'is_active' => true,
        ]);

        $tool = app(AgentToolRegistryContract::class)->get(UpsertChatDraftOrderTool::KEY);

        // Agent tư vấn thường KHÔNG được phép tạo đơn nháp độc lập theo `customer_id` khi thiếu `inbox_conversation_id`.
        try {
            $tool->execute([
                'customer_id' => $customer->id,
                'items_json'  => json_encode([['product_id' => $product->id, 'product_variant_id' => $v6->id, 'quantity' => 1]]),
            ], new AgentExecutionContext(variables: ['agent_code' => 'omni_inbox.sales_consultant']));
            $this->fail('Expected InvalidArgumentException for non-center agent.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }

        // Center Agent (`studio.central_assistant`) từ phòng Báo cáo (`is_executive_room = true`)
        // tạo được đơn nháp trực tiếp theo `customer_id` và KHÔNG gắn nhầm `conversation_id` phòng Báo cáo.
        $centerCtx = new AgentExecutionContext(variables: [
            'agent_code'            => 'studio.central_assistant',
            'is_executive_room'     => true,
            'inbox_conversation_id' => 25,
        ]);

        $created = json_decode($tool->execute([
            'customer_id'          => $customer->id,
            'expected_delivery_at' => '2026-12-27',
            'items_json'           => json_encode([
                [
                    'product_id'            => $product->id,
                    'product_variant_id'    => $v6->id,
                    'quantity'              => 2,
                    'unit_price'            => 300000,
                    'price_source'          => 'owner_chat',
                    'price_override_reason' => 'Chủ shop chốt trong phòng Báo cáo',
                ],
            ]),
            'note' => 'Giao sáng 27/12',
        ], $centerCtx), true);

        $this->assertTrue($created['ok']);
        $this->assertSame('created', $created['action']);
        $this->assertSame($customer->id, $created['customer_id']);
        $this->assertSame(600000.0, (float) $created['total_amount']);

        $order = Order::query()->findOrFail($created['order_id']);
        $this->assertNull($order->conversation_id);
        $this->assertSame(OrderStatus::Draft->value, $order->status);
        $this->assertSame('2026-12-27', $order->expected_delivery_at?->format('Y-m-d'));
    }

    public function test_upsert_rejects_hallucinated_product_and_variant_ids(): void
    {
        ['product' => $product] = $this->seedTemProduct();
        ['conversation' => $conv] = $this->seedConversation();
        $service = app(OrderChatDraftService::class);

        $this->expectException(ValidationException::class);
        $service->upsertDraftFromChat($conv->id, [
            'items' => [['product_id' => $product->id, 'product_variant_id' => 999999, 'quantity' => 1]],
        ]);
    }

    public function test_resolver_reuses_existing_customer_by_phone_and_skips_training_room(): void
    {
        $existingCustomer = Customer::query()->create([
            'name'      => 'Anh Tú Cá CRM',
            'phone'     => '0962648823',
            'is_active' => true,
        ]);

        ['contact' => $contact, 'conversation' => $conv] = $this->seedConversation();
        ['conversation' => $trainingConv] = $this->seedConversation([], isTraining: true);

        /** @var ConversationCustomerResolverContract $resolver */
        $resolver = app(ConversationCustomerResolverContract::class);

        $resolvedId = $resolver->resolveOrCreateCustomerIdForConversation($conv->id);
        $this->assertSame($existingCustomer->id, $resolvedId);
        $this->assertSame($existingCustomer->id, $contact->fresh()->customer_id);
        $this->assertNull($resolver->resolveOrCreateCustomerIdForConversation($trainingConv->id));
    }

    public function test_render_quote_image_tool_falls_back_to_latest_conversation_order_when_args_empty(): void
    {
        ['product' => $product, 'variant6x6' => $v6] = $this->seedTemProduct();
        ['conversation' => $conv] = $this->seedConversation();

        $draft = app(OrderChatDraftService::class)->upsertDraftFromChat($conv->id, [
            'items' => [['product_id' => $product->id, 'product_variant_id' => $v6->id, 'quantity' => 2]],
        ]);

        $serviceMock = \Mockery::mock(OrderQuoteImageService::class)->makePartial();
        $serviceMock->shouldReceive('renderAndStore')
            ->once()
            ->withArgs(function (array $document, array $extraMeta) use ($draft): bool {
                return ($extraMeta['order_id'] ?? null) === $draft['order_id']
                    && ($extraMeta['order_code'] ?? null) === $draft['order_code']
                    && ($extraMeta['mode'] ?? null) === 'order';
            })
            ->andReturn([
                'ok'           => true,
                'media_id'     => 999,
                'url'          => '/media/mock-order-quote.png',
                'document_url' => '/media/mock-order-quote.png',
                'folder'       => 'Ảnh Đơn Đặt Hàng',
            ]);

        $tool = new RenderOrderQuoteImageTool($serviceMock);
        $ctx = new AgentExecutionContext(variables: [
            'inbox_conversation_id' => $conv->id,
        ]);

        $raw = $tool->execute([
            'order_id'   => 0,
            'order_code' => '',
            'mode'       => 'order',
            'items_json' => '',
        ], $ctx);

        $decoded = json_decode($raw, true);
        $this->assertTrue($decoded['ok']);
        $this->assertSame(999, $decoded['media_id']);
    }

    public function test_customer_profile_memory_includes_only_current_conversation_orders(): void
    {
        ['product' => $product, 'variant6x6' => $v6] = $this->seedTemProduct();
        ['channel' => $channel, 'conversation' => $convA] = $this->seedConversation();
        ['conversation' => $convB] = $this->seedConversation();

        $orderA = app(OrderChatDraftService::class)->upsertDraftFromChat($convA->id, [
            'items' => [['product_id' => $product->id, 'product_variant_id' => $v6->id, 'quantity' => 2]],
        ]);
        $orderB = app(OrderChatDraftService::class)->upsertDraftFromChat($convB->id, [
            'items' => [['product_id' => $product->id, 'product_variant_id' => $v6->id, 'quantity' => 1]],
        ]);

        $summary = app(ConversationOrderSummaryContract::class)->recentOrdersForConversation($convA->id);
        $this->assertCount(1, $summary);
        $this->assertSame($orderA['order_id'], $summary[0]['id']);
        $this->assertSame($orderA['order_code'], $summary[0]['order_code']);

        $convA->load('contact');
        $section = app(CustomerProfileMemory::class)->formatSection($channel, $convA);
        $this->assertStringContainsString($orderA['order_code'], $section);
        $this->assertStringContainsString('ID: ' . $orderA['order_id'], $section);
        $this->assertStringNotContainsString($orderB['order_code'], $section);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng khi đơn cũ đã `pending` và bật `is_new_order = true`,
     * hệ thống tạo đơn nháp mới khác ID, giữ nguyên đơn cũ và dùng chung `customer_id`.
     */
    public function test_upsert_creates_second_draft_when_previous_order_is_pending_and_is_new_order_is_true(): void
    {
        ['product' => $product, 'variant6x6' => $v6, 'variant4x4' => $v4] = $this->seedTemProduct();
        ['conversation' => $conv] = $this->seedConversation();
        $service = app(OrderChatDraftService::class);

        $first = $service->upsertDraftFromChat($conv->id, [
            'items' => [['product_id' => $product->id, 'product_variant_id' => $v6->id, 'quantity' => 1, 'note' => 'Mẫu đơn 1']],
            'note'  => 'Đơn cũ đã chốt',
        ]);

        Order::query()->whereKey($first['order_id'])->update([
            'status' => OrderStatus::Pending->value,
        ]);

        $second = $service->upsertDraftFromChat($conv->id, [
            'is_new_order' => true,
            'items'        => [['product_id' => $product->id, 'product_variant_id' => $v4->id, 'quantity' => 2, 'note' => 'Mẫu đơn 2']],
            'note'         => 'Đơn đặt thêm',
        ]);

        $this->assertSame('created', $second['action']);
        $this->assertSame(OrderStatus::Draft->value, $second['status']);
        $this->assertNotSame($first['order_id'], $second['order_id']);
        $this->assertSame($first['customer_id'], $second['customer_id']);
        $this->assertSame(350000.0, $second['total_amount']);
        $this->assertSame('Đơn đặt thêm', $second['order']->note);

        $firstReloaded = Order::query()->with('items')->findOrFail($first['order_id']);
        $this->assertSame(OrderStatus::Pending->value, $firstReloaded->status);
        $this->assertSame(350000.0, (float) $firstReloaded->total_amount);
        $this->assertSame('Đơn cũ đã chốt', $firstReloaded->note);
        $this->assertCount(1, $firstReloaded->items);
        $this->assertSame((int) $v6->id, (int) $firstReloaded->items->first()->product_variant_id);
        $this->assertSame(1, (int) $firstReloaded->items->first()->quantity);
        $this->assertSame(2, Order::query()->where('conversation_id', $conv->id)->count());
    }

    /**
     * CHỨC NĂNG: Kiểm chứng khi đã có đơn nháp mở, gọi tiếp với `is_new_order = true`
     * vẫn cập nhật đúng đơn nháp đó (tránh sinh đơn trùng).
     */
    public function test_upsert_updates_open_draft_even_when_is_new_order_is_true_on_second_call(): void
    {
        ['product' => $product, 'variant6x6' => $v6, 'variant4x4' => $v4] = $this->seedTemProduct();
        ['conversation' => $conv] = $this->seedConversation();
        $service = app(OrderChatDraftService::class);

        $first = $service->upsertDraftFromChat($conv->id, [
            'items' => [['product_id' => $product->id, 'product_variant_id' => $v6->id, 'quantity' => 1]],
        ]);
        Order::query()->whereKey($first['order_id'])->update(['status' => OrderStatus::Pending->value]);

        $second = $service->upsertDraftFromChat($conv->id, [
            'is_new_order' => true,
            'items'        => [['product_id' => $product->id, 'product_variant_id' => $v4->id, 'quantity' => 1]],
        ]);
        $this->assertSame('created', $second['action']);

        $updated = $service->upsertDraftFromChat($conv->id, [
            'is_new_order' => true,
            'items'        => [['product_id' => $product->id, 'product_variant_id' => $v4->id, 'quantity' => 3]],
        ]);

        $this->assertSame('updated', $updated['action']);
        $this->assertSame($second['order_id'], $updated['order_id']);
        $this->assertSame(525000.0, $updated['total_amount']);
        $this->assertSame(2, Order::query()->where('conversation_id', $conv->id)->count());
    }

    /**
     * CHỨC NĂNG: Kiểm chứng khi đơn cũ `pending` và không truyền `is_new_order`,
     * ném ValidationException key `order` có hướng dẫn `is_new_order` và không sinh đơn mới.
     */
    public function test_upsert_blocks_without_is_new_order_when_previous_order_is_pending(): void
    {
        ['product' => $product, 'variant6x6' => $v6] = $this->seedTemProduct();
        ['conversation' => $conv] = $this->seedConversation();
        $service = app(OrderChatDraftService::class);

        $first = $service->upsertDraftFromChat($conv->id, [
            'items' => [['product_id' => $product->id, 'product_variant_id' => $v6->id, 'quantity' => 1]],
        ]);
        Order::query()->whereKey($first['order_id'])->update(['status' => OrderStatus::Pending->value]);

        try {
            $service->upsertDraftFromChat($conv->id, [
                'items' => [['product_id' => $product->id, 'product_variant_id' => $v6->id, 'quantity' => 2]],
            ]);
            $this->fail('Expected ValidationException when previous order is pending without is_new_order.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('order', $e->errors());
            $this->assertStringContainsString('is_new_order', implode(' ', $e->errors()['order']));
        }

        $this->assertSame(1, Order::query()->where('conversation_id', $conv->id)->count());
    }

    /**
     * CHỨC NĂNG: Kiểm chứng khi đơn cũ đã hủy (`cancelled`), hệ thống tạo mới đơn nháp
     * mà không cần cờ `is_new_order`.
     */
    public function test_upsert_creates_new_draft_without_flag_when_previous_order_is_cancelled(): void
    {
        ['product' => $product, 'variant6x6' => $v6, 'variant4x4' => $v4] = $this->seedTemProduct();
        ['conversation' => $conv] = $this->seedConversation();
        $service = app(OrderChatDraftService::class);

        $cancelled = $service->upsertDraftFromChat($conv->id, [
            'items' => [['product_id' => $product->id, 'product_variant_id' => $v6->id, 'quantity' => 1]],
        ]);
        Order::query()->whereKey($cancelled['order_id'])->update(['status' => OrderStatus::Cancelled->value]);

        $created = $service->upsertDraftFromChat($conv->id, [
            'items' => [['product_id' => $product->id, 'product_variant_id' => $v4->id, 'quantity' => 1]],
        ]);

        $this->assertSame('created', $created['action']);
        $this->assertSame(OrderStatus::Draft->value, $created['status']);
        $this->assertNotSame($cancelled['order_id'], $created['order_id']);
        $this->assertSame(2, Order::query()->where('conversation_id', $conv->id)->count());
    }

    /**
     * CHỨC NĂNG: Kiểm chứng khi hội thoại có đơn nháp cũ hơn và một đơn đã xác nhận mới hơn,
     * gọi upsert sẽ ưu tiên cập nhật đúng đơn nháp đang mở.
     */
    public function test_upsert_updates_older_draft_when_newer_confirmed_order_exists(): void
    {
        ['product' => $product, 'variant6x6' => $v6, 'variant4x4' => $v4] = $this->seedTemProduct();
        ['conversation' => $conv] = $this->seedConversation();
        $service = app(OrderChatDraftService::class);

        $olderDraft = $service->upsertDraftFromChat($conv->id, [
            'items' => [['product_id' => $product->id, 'product_variant_id' => $v6->id, 'quantity' => 1]],
        ]);
        Order::query()->whereKey($olderDraft['order_id'])->update(['status' => OrderStatus::Pending->value]);

        $newerConfirmed = $service->upsertDraftFromChat($conv->id, [
            'is_new_order' => true,
            'items'        => [['product_id' => $product->id, 'product_variant_id' => $v6->id, 'quantity' => 1]],
        ]);

        // Đảo trạng thái: đơn cũ hơn là `draft`, đơn mới hơn là `pending`.
        Order::query()->whereKey($olderDraft['order_id'])->update(['status' => OrderStatus::Draft->value]);
        Order::query()->whereKey($newerConfirmed['order_id'])->update(['status' => OrderStatus::Pending->value]);

        $updated = $service->upsertDraftFromChat($conv->id, [
            'items' => [['product_id' => $product->id, 'product_variant_id' => $v4->id, 'quantity' => 2]],
        ]);

        $this->assertSame('updated', $updated['action']);
        $this->assertSame($olderDraft['order_id'], $updated['order_id']);
        $this->assertSame(350000.0, $updated['total_amount']);
        $this->assertSame(2, Order::query()->where('conversation_id', $conv->id)->count());
    }

    /**
     * CHỨC NĂNG: Kiểm chứng qua `UpsertChatDraftOrderTool::execute()` với `is_new_order: true`
     * tạo đơn nháp mới thành công (`ok: true`, `action: created`).
     */
    public function test_upsert_tool_execute_creates_new_draft_with_is_new_order_true(): void
    {
        ['product' => $product, 'variant6x6' => $v6, 'variant4x4' => $v4] = $this->seedTemProduct();
        ['conversation' => $conv] = $this->seedConversation();

        $first = app(OrderChatDraftService::class)->upsertDraftFromChat($conv->id, [
            'items' => [['product_id' => $product->id, 'product_variant_id' => $v6->id, 'quantity' => 1]],
        ]);
        Order::query()->whereKey($first['order_id'])->update(['status' => OrderStatus::Pending->value]);

        $tool = app(AgentToolRegistryContract::class)->get(UpsertChatDraftOrderTool::KEY);
        $ctx = new AgentExecutionContext(variables: ['inbox_conversation_id' => $conv->id]);

        $decoded = json_decode($tool->execute([
            'is_new_order' => true,
            'items_json'   => json_encode([
                ['product_id' => $product->id, 'product_variant_id' => $v4->id, 'quantity' => 1],
            ]),
        ], $ctx), true);

        $this->assertTrue($decoded['ok']);
        $this->assertSame('created', $decoded['action']);
        $this->assertSame(OrderStatus::Draft->value, $decoded['status']);
        $this->assertNotSame($first['order_id'], $decoded['order_id']);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng `ConversationOrderSummaryContract` trả `paid_amount`, `remaining_amount`,
     * `delivery_status` và `CustomerProfileMemory` hiển thị số tiền còn lại cùng lưu ý đặt thêm đơn.
     */
    public function test_order_summary_and_customer_profile_memory_include_payment_remaining_and_delivery_status(): void
    {
        ['product' => $product, 'variant6x6' => $v6] = $this->seedTemProduct();
        ['channel' => $channel, 'conversation' => $conv] = $this->seedConversation();

        $order = app(OrderChatDraftService::class)->upsertDraftFromChat($conv->id, [
            'items' => [['product_id' => $product->id, 'product_variant_id' => $v6->id, 'quantity' => 2]],
        ]);

        Order::query()->whereKey($order['order_id'])->update([
            'status'         => OrderStatus::Pending->value,
            'payment_status' => OrderPaymentStatus::Partial->value,
            'paid_amount'    => 200000,
        ]);

        $summaryDefault = app(ConversationOrderSummaryContract::class)->recentOrdersForConversation($conv->id);
        $this->assertCount(1, $summaryDefault);
        $this->assertSame(200000.0, $summaryDefault[0]['paid_amount']);
        $this->assertSame(500000.0, $summaryDefault[0]['remaining_amount']);
        $this->assertSame(OrderDeliveryStatus::NotDelivered->value, $summaryDefault[0]['delivery_status']);
        $this->assertSame(OrderDeliveryStatus::NotDelivered->label(), $summaryDefault[0]['delivery_status_label']);

        $deliveryMock = \Mockery::mock(OrderDeliveryWorkflowContract::class);
        $deliveryMock->shouldReceive('activeShipmentStatusesByOrderIds')
            ->with([$order['order_id']])
            ->andReturn([$order['order_id'] => ['delivered', 'shipping']]);
        $this->app->instance(OrderDeliveryWorkflowContract::class, $deliveryMock);

        $summaryPartial = app(ConversationOrderSummaryContract::class)->recentOrdersForConversation($conv->id);
        $this->assertSame(OrderDeliveryStatus::Partial->value, $summaryPartial[0]['delivery_status']);
        $this->assertSame(OrderDeliveryStatus::Partial->label(), $summaryPartial[0]['delivery_status_label']);

        $conv->load('contact');
        $section = app(CustomerProfileMemory::class)->formatSection($channel, $conv);
        $this->assertStringContainsString('Đã trả: 200.000đ', $section);
        $this->assertStringContainsString('Còn lại: 500.000đ', $section);
        $this->assertStringContainsString('Giao hàng: Giao 1 phần', $section);
        $this->assertStringContainsString('is_new_order=true', $section);
    }
}
