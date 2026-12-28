<?php

namespace Modules\Customer\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\Core\Contracts\CustomerFuzzyMatcherContract;
use Modules\Core\DTOs\QueryEntityRequestDto;
use Modules\Core\DTOs\TypedQueryPlanDto;
use Modules\Customer\Ai\Entities\CustomerQueryEntity;
use Modules\Customer\Models\Customer;
use Modules\Order\Ai\Tools\UpsertChatDraftOrderTool;
use Modules\Order\Models\Order;
use Modules\Product\Models\Product;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử bộ khớp mờ khách hàng tiếng Việt
 * (`CustomerFuzzyMatcherService`), fallback tìm kiếm trong
 * `CustomerQueryEntity` và chốt chặn chống tạo khách trùng trong
 * `UpsertChatDraftOrderTool` / `OrderChatDraftService`.
 * =====================================================================
 */
class CustomerFuzzyMatcherAndDuplicateGuardTest extends TestCase
{
    use RefreshDatabase;

    private function seedSampleCustomers(): array
    {
        $bapHouse = Customer::query()->create([
            'name'      => 'BẮP HOUSE - FB HƯƠNG GIANG',
            'phone'     => '0985410045',
            'address'   => 'Quy Nhơn',
            'is_active' => true,
        ]);

        $ganhChe = Customer::query()->create([
            'name'       => 'Gánh Chè Bà Ba',
            'brand_name' => 'Gánh Chè',
            'phone'      => '0901234567',
            'is_active'  => true,
        ]);

        $comNam = Customer::query()->create([
            'name'      => 'Cơm Nắm Sài Gòn',
            'phone'     => '0919999888',
            'is_active' => true,
        ]);

        return [$bapHouse, $ganhChe, $comNam];
    }

    public function test_fuzzy_matcher_finds_vietnamese_diacritics_compact_typos_and_phones(): void
    {
        [$bapHouse, $ganhChe] = $this->seedSampleCustomers();

        /** @var CustomerFuzzyMatcherContract $matcher */
        $matcher = app(CustomerFuzzyMatcherContract::class);

        // 1. Viết liền không dấu: "BAPHOUSE" -> khớp chính xác phân đoạn "BẮP HOUSE" (~98%)
        $m1 = $matcher->findBestMatches('BAPHOUSE');
        $this->assertNotEmpty($m1);
        $this->assertSame((int) $bapHouse->id, $m1[0]['customer_id']);
        $this->assertGreaterThanOrEqual(95, $m1[0]['score_percent']);

        // 2. Sai chính tả nhẹ: "Bap Housse"
        $m2 = $matcher->findBestMatches('Bap Housse');
        $this->assertNotEmpty($m2);
        $this->assertSame((int) $bapHouse->id, $m2[0]['customer_id']);
        $this->assertGreaterThanOrEqual(75, $m2[0]['score_percent']);

        // 3. Tìm theo phần tên FB viết liền không dấu: "huonggiang"
        $m3 = $matcher->findBestMatches('huonggiang');
        $this->assertNotEmpty($m3);
        $this->assertSame((int) $bapHouse->id, $m3[0]['customer_id']);

        // 4. Bỏ dấu tiếng Việt: "Ganh Che"
        $m4 = $matcher->findBestMatches('Ganh Che');
        $this->assertNotEmpty($m4);
        $this->assertSame((int) $ganhChe->id, $m4[0]['customer_id']);

        // 5. Chuẩn hóa SĐT có +84 hoặc dấu chấm
        $m5 = $matcher->findBestMatches('+84 985.410.045');
        $this->assertNotEmpty($m5);
        $this->assertSame((int) $bapHouse->id, $m5[0]['customer_id']);
        $this->assertSame(100, $m5[0]['score_percent']);

        // 6. Từ khóa hoàn toàn không liên quan không trả nhầm
        $m6 = $matcher->findBestMatches('Tiệm Bánh Mì Đà Lạt');
        $this->assertSame([], $m6);
    }

    public function test_customer_query_entity_falls_back_to_fuzzy_search_when_sql_like_returns_empty(): void
    {
        [$bapHouse] = $this->seedSampleCustomers();
        $entity = app(CustomerQueryEntity::class);

        // 1. Qua executeQuery()
        $rows = $entity->executeQuery(new QueryEntityRequestDto(
            entity: 'customer',
            fields: ['id', 'name', 'phone'],
            keyword: 'BAPHOUSE',
            limit: 10,
        ));
        $this->assertCount(1, $rows);
        $this->assertSame((int) $bapHouse->id, $rows[0]['id']);
        $this->assertGreaterThanOrEqual(95, $rows[0]['_fuzzy_match_score'] ?? 0);

        // 2. Qua executeTypedQuery() (luồng studio.query_data chuẩn)
        $typedRows = $entity->executeTypedQuery(new TypedQueryPlanDto(
            entity: 'customer',
            fields: ['id', 'name', 'phone'],
            keyword: 'BAPHOUSE',
            limit: 10,
        ));
        $this->assertCount(1, $typedRows);
        $this->assertSame((int) $bapHouse->id, $typedRows[0]['id']);
        $this->assertGreaterThanOrEqual(95, $typedRows[0]['_fuzzy_match_score'] ?? 0);
    }

    public function test_center_agent_draft_order_blocks_duplicate_customer_creation_and_allows_explicit_reuse_or_override(): void
    {
        [$bapHouse] = $this->seedSampleCustomers();

        $product = Product::query()->create([
            'name'          => 'Ly nhựa PP 650ml thường - M95',
            'sku'           => 'LYPP-650-TEST',
            'price'         => 515,
            'unit'          => 'cái',
            'min_order_qty' => 1,
            'status'        => 'active',
        ]);

        $tool = app(UpsertChatDraftOrderTool::class);
        $ctx = new AgentExecutionContext(
            userId: null,
            variables: [
                'agent_code'        => 'studio.central_assistant',
                'is_executive_room' => true,
            ],
        );

        $itemsJson = json_encode([
            ['product_id' => $product->id, 'quantity' => 2000, 'note' => 'Ly PP 650ml'],
        ]);

        // 1. Gọi tạo đơn với customer_id=null, customer_name="BAPHOUSE" -> BỊ CHẶN vì trùng #21 ("BẮP HOUSE - FB HƯƠNG GIANG")
        $blockedRaw = $tool->execute([
            'customer_id'   => null,
            'customer_name' => 'BAPHOUSE',
            'items_json'    => $itemsJson,
        ], $ctx);
        $blocked = json_decode($blockedRaw, true);

        $this->assertFalse($blocked['ok']);
        $this->assertSame('POSSIBLE_DUPLICATE_CUSTOMER', $blocked['code']);
        $this->assertNotEmpty($blocked['candidates']);
        $this->assertSame((int) $bapHouse->id, $blocked['candidates'][0]['customer_id']);
        $this->assertSame(3, Customer::query()->count(), 'Không được tạo thêm khách trùng');
        $this->assertSame(0, Order::query()->count(), 'Không được tạo đơn nháp khi đang chờ xác nhận khách');

        // 2. Agent đọc candidates và gọi lại với customer_id cũ -> tạo đơn nháp thành công, gắn đúng khách cũ
        $okRaw = $tool->execute([
            'customer_id' => $bapHouse->id,
            'items_json'  => $itemsJson,
        ], $ctx);
        $ok = json_decode($okRaw, true);

        $this->assertTrue($ok['ok']);
        $this->assertSame((int) $bapHouse->id, $ok['customer_id']);
        $this->assertSame(3, Customer::query()->count());
        $this->assertSame(1, Order::query()->count());

        // 3. Khi chủ shop xác nhận chắc chắn là khách hoàn toàn mới (`confirm_create_new_customer = true`) -> cho tạo mới
        $forcedRaw = $tool->execute([
            'customer_id'                 => null,
            'customer_name'               => 'BAPHOUSE',
            'confirm_create_new_customer' => true,
            'items_json'                  => $itemsJson,
        ], $ctx);
        $forced = json_decode($forcedRaw, true);

        $this->assertTrue($forced['ok']);
        $this->assertNotSame((int) $bapHouse->id, $forced['customer_id']);
        $this->assertSame(4, Customer::query()->count());
    }
}
