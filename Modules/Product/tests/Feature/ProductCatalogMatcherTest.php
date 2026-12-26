<?php

namespace Modules\Product\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\Core\DTOs\QueryEntityRequestDto;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Modules\CoreAi\DTOs\AiStructuredResponse;
use Modules\Product\Ai\Entities\ProductQueryEntity;
use Modules\Product\Ai\Tools\MatchProductCatalogTool;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductVariant;
use Modules\Product\Services\ProductCatalogMatcherService;
use RuntimeException;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm chứng `ProductCatalogMatcherService`, fallback
 * chấm điểm trên `ProductQueryEntity` và Tool `product.match_catalog`.
 * =====================================================================
 */
class ProductCatalogMatcherTest extends TestCase
{
    use RefreshDatabase;

    protected function seedCupCatalog(): array
    {
        $bau = Product::query()->create([
            'name'   => 'Ly nhựa PP 500ml đáy bầu dày - M95',
            'sku'    => 'LYPP-500-BAU-DAY-M95',
            'price'  => 510,
            'unit'   => 'cái',
            'status' => ProductStatus::Active->value,
        ]);

        $thuong = Product::query()->create([
            'name'   => 'Ly nhựa PP 500ml thường - M95 (Keo trong)',
            'sku'    => 'LYPP-500-TRONG-M95',
            'price'  => 460,
            'unit'   => 'cái',
            'status' => ProductStatus::Active->value,
        ]);

        $day = Product::query()->create([
            'name'   => 'Ly nhựa PP 500ml dày - M95 (UKP #7)',
            'sku'    => 'LYPP-500-DAY-UKP7-M95',
            'price'  => 505,
            'unit'   => 'cái',
            'status' => ProductStatus::Active->value,
        ]);

        $cup700 = Product::query()->create([
            'name'   => 'Ly nhựa PP 700ml thường - M95',
            'sku'    => 'LYPP-700-M95',
            'price'  => 555,
            'unit'   => 'cái',
            'status' => ProductStatus::Active->value,
        ]);

        return compact('bau', 'thuong', 'day', 'cup700');
    }

    public function test_normalize_query_strips_punctuation_stopwords_and_detects_hard_specs(): void
    {
        $parsed = app(ProductCatalogMatcherService::class)
            ->normalizeQuery('Ly nhựa 500 ml loại thông dụng, gồm in nhé!');

        $this->assertContains('500ml', $parsed['hard_specs']);
        $this->assertContains('ly', $parsed['tokens']);
        $this->assertContains('nhựa', $parsed['tokens']);
        $this->assertNotContains('loại', $parsed['tokens']);
        $this->assertNotContains('gồm', $parsed['tokens']);
    }

    public function test_product_query_entity_matches_chippi_phrase_and_excludes_wrong_volume(): void
    {
        $cups = $this->seedCupCatalog();

        $entity = new ProductQueryEntity();
        $rows = $entity->executeQuery(new QueryEntityRequestDto(
            entity: 'product',
            keyword: 'Ly nhựa 500ml loại thông dụng, gồm in',
            fields: ['id', 'name', 'price'],
            limit: 5,
        ));

        $ids = array_column($rows, 'id');

        $this->assertCount(3, $rows);
        $this->assertSame($cups['thuong']->id, $ids[0]);
        $this->assertContains($cups['bau']->id, $ids);
        $this->assertContains($cups['day']->id, $ids);
        $this->assertNotContains($cups['cup700']->id, $ids);
    }

    public function test_match_with_llm_validates_ids_and_ignores_hallucinated_ids(): void
    {
        $cups = $this->seedCupCatalog();

        $mockGateway = Mockery::mock(CoreAiGatewayContract::class);
        $mockGateway->shouldReceive('executeStructured')
            ->once()
            ->with(Mockery::type(AiStructuredRequest::class))
            ->andReturn(new AiStructuredResponse(
                text: '',
                data: [
                    'matched_product_id' => $cups['thuong']->id,
                    'candidate_ids'      => [$cups['thuong']->id, 999999],
                    'confidence'         => 'high',
                    'reason'             => 'Khớp ly PP 500ml thường thông dụng',
                ],
            ));

        $this->app->instance(CoreAiGatewayContract::class, $mockGateway);

        $raw = (new MatchProductCatalogTool())->execute(
            ['query' => 'Ly nhựa 500ml loại thông dụng', 'size' => '500ml'],
            new AgentExecutionContext(userId: null, channelGroupId: null),
        );

        $decoded = json_decode($raw, true);

        $this->assertTrue($decoded['ok']);
        $this->assertSame('llm', $decoded['source']);
        $this->assertSame('high', $decoded['confidence']);
        $this->assertSame($cups['thuong']->id, $decoded['matched_product_id']);
        $this->assertSame([$cups['thuong']->id], array_column($decoded['items'], 'id'));
    }

    public function test_match_with_llm_falls_back_to_php_scoring_on_gateway_error(): void
    {
        $cups = $this->seedCupCatalog();

        $mockGateway = Mockery::mock(CoreAiGatewayContract::class);
        $mockGateway->shouldReceive('executeStructured')
            ->once()
            ->andThrow(new RuntimeException('Gateway timeout'));

        $this->app->instance(CoreAiGatewayContract::class, $mockGateway);

        $result = app(ProductCatalogMatcherService::class)
            ->matchWithLlm('Ly nhựa 500ml loại thông dụng, gồm in');

        $this->assertTrue($result['ok']);
        $this->assertSame('php_fallback', $result['source']);
        $this->assertSame($cups['thuong']->id, $result['items']->first()->id);
        $this->assertNotContains($cups['cup700']->id, $result['candidate_ids']);
    }

    public function test_product_query_entity_ranked_fallback_supports_eager_loading_variants(): void
    {
        $combo = Product::query()->create([
            'name'         => 'Combo 1000 tem tròn / vuông',
            'sku'          => 'CB-TEM-1000',
            'price'        => 150000,
            'unit'         => 'combo',
            'has_variants' => true,
            'status'       => ProductStatus::Active->value,
        ]);

        ProductVariant::query()->create([
            'product_id' => $combo->id,
            'name'       => '4x4cm',
            'sku'        => 'CB-TEM-1000-4X4',
            'price'      => 250000,
            'unit'       => 'combo',
            'is_active'  => true,
        ]);

        $entity = new ProductQueryEntity();
        $rows = $entity->executeQuery(new QueryEntityRequestDto(
            entity: 'product',
            keyword: 'Tem in màu',
            fields: ['id', 'name', 'sku', 'price', 'has_variants'],
            includes: ['variants'],
            limit: 5,
        ));

        $this->assertNotEmpty($rows);
        $this->assertSame($combo->id, $rows[0]['id']);
        $this->assertArrayHasKey('variants', $rows[0]);
        $this->assertCount(1, $rows[0]['variants']);
        $this->assertSame('CB-TEM-1000-4X4', $rows[0]['variants'][0]['sku']);
    }
}
