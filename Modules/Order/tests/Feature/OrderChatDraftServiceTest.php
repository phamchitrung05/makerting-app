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
}
