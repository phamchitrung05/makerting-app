<?php

namespace Modules\Product\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentSkill;
use Modules\AiAgentStudio\Services\AgentSkillSyncService;
use Modules\AiAgentStudio\Services\Skills\SkillDependencyValidator;
use Modules\AiAgentStudio\Services\Skills\SkillReadinessResolver;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Core\DTOs\QueryEntityRequestDto;
use Modules\Core\DTOs\SkillReadinessResultDto;
use Modules\Product\Ai\Entities\ProductQueryEntity;
use Modules\Product\Ai\Skills\ProductCatalogLookupSkill;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductVariant;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test cho Skill `product.catalog_lookup` và
 * bộ tìm kiếm đa từ khóa `Product::scopeSearch()` phục vụ `studio.query_data`.
 * =====================================================================
 */
class ProductCatalogLookupSkillTest extends TestCase
{
    use RefreshDatabase;

    public function test_skill_is_registered_syncs_cleanly_and_validates_dependencies(): void
    {
        $registry = app(AgentSkillRegistryContract::class);
        $this->assertTrue($registry->has(ProductCatalogLookupSkill::CODE));

        $skill = $registry->get(ProductCatalogLookupSkill::CODE);
        $this->assertInstanceOf(ProductCatalogLookupSkill::class, $skill);
        $this->assertArrayHasKey('references/query-matching-guide.md', $skill->files());

        $validation = app(SkillDependencyValidator::class)->validateDto(
            $skill->dependencies(),
            $skill->code(),
        );
        $this->assertTrue($validation['valid'], json_encode($validation['errors']));
        $this->assertSame([], $validation['errors']);

        app(AgentSkillSyncService::class)->syncAll();
        $dbSkill = AiAgentSkill::query()->where('code', ProductCatalogLookupSkill::CODE)->first();
        $this->assertNotNull($dbSkill);
        $this->assertTrue((bool) $dbSkill->is_system);
        $this->assertTrue((bool) $dbSkill->is_active);
        $this->assertArrayHasKey('references/query-matching-guide.md', $dbSkill->files_json ?? []);
    }

    public function test_readiness_blocks_agent_without_product_entity_and_passes_when_granted(): void
    {
        app(AgentSkillSyncService::class)->syncAll();
        $resolver = app(SkillReadinessResolver::class);

        $agentWithoutProduct = AiAgent::query()->create([
            'code'                         => 'test.sales_no_product',
            'name'                         => 'Test Sales No Product',
            'module_scope'                 => AiAgent::SCOPE_OMNI_INBOX,
            'system_prompt'                => 'Prompt',
            'enabled_tools_json'           => ['studio.query_data'],
            'enabled_skills_json'          => [ProductCatalogLookupSkill::CODE],
            'allowed_query_entities_json'  => ['writing_style', 'media'],
            'is_active'                    => true,
        ]);

        $blocked = $resolver->resolveForCode($agentWithoutProduct, ProductCatalogLookupSkill::CODE);
        $this->assertSame(SkillReadinessResultDto::STATUS_BLOCKED, $blocked->status);

        $agentWithProduct = AiAgent::query()->create([
            'code'                         => 'test.sales_with_product',
            'name'                         => 'Test Sales With Product',
            'module_scope'                 => AiAgent::SCOPE_OMNI_INBOX,
            'system_prompt'                => 'Prompt',
            'enabled_tools_json'           => ['studio.query_data'],
            'enabled_skills_json'          => [ProductCatalogLookupSkill::CODE],
            'allowed_query_entities_json'  => ['writing_style', 'product'],
            'is_active'                    => true,
        ]);

        $ready = $resolver->resolveForCode($agentWithProduct, ProductCatalogLookupSkill::CODE);
        $this->assertSame(SkillReadinessResultDto::STATUS_READY, $ready->status);
    }

    public function test_product_multi_token_search_matches_across_product_and_variant_fields(): void
    {
        $combo500 = Product::query()->create([
            'name'               => 'Combo 500 tem tròn / vuông',
            'sku'                => 'CB-TEM-500',
            'price'              => 110000,
            'unit'               => 'cái',
            'min_order_qty'      => 1,
            'status'             => ProductStatus::Active->value,
            'has_variants'       => true,
            'consultation_notes' => 'Số lượng khác tư vấn theo tờ decal',
        ]);
        ProductVariant::query()->create([
            'product_id'    => $combo500->id,
            'name'          => '6x6cm',
            'sku'           => 'CB-TEM-500-6X6',
            'price'         => 350000,
            'unit'          => 'cái',
            'min_order_qty' => 1,
            'is_active'     => true,
        ]);

        $combo1000 = Product::query()->create([
            'name'          => 'Combo 1000 tem tròn / vuông',
            'sku'           => 'CB-TEM-1000',
            'price'         => 150000,
            'unit'          => 'cái',
            'min_order_qty' => 1,
            'status'        => ProductStatus::Active->value,
            'has_variants'  => true,
        ]);
        ProductVariant::query()->create([
            'product_id'    => $combo1000->id,
            'name'          => '6x6cm',
            'sku'           => 'CB-TEM-1000-6X6',
            'price'         => 540000,
            'unit'          => 'cái',
            'min_order_qty' => 1,
            'is_active'     => true,
        ]);

        $entity = new ProductQueryEntity();

        // Tìm chéo nhiều token (số lượng ở tên SP + kích thước ở tên/SKU biến thể)
        $rows = $entity->executeQuery(new QueryEntityRequestDto(
            entity: 'product',
            keyword: '500 tem 6x6',
            fields: ['id', 'name', 'sku'],
            includes: ['variants'],
        ));
        $this->assertCount(1, $rows);
        $this->assertSame($combo500->id, $rows[0]['id']);
        $this->assertSame('CB-TEM-500-6X6', $rows[0]['variants'][0]['sku']);

        // Tìm theo consultation_notes
        $rowsNotes = $entity->executeQuery(new QueryEntityRequestDto(
            entity: 'product',
            keyword: 'tư vấn decal',
            fields: ['id', 'name'],
        ));
        $this->assertCount(1, $rowsNotes);
        $this->assertSame($combo500->id, $rowsNotes[0]['id']);

        // Tìm theo nhóm chung trả về cả 2 combo
        $rowsBoth = $entity->executeQuery(new QueryEntityRequestDto(
            entity: 'product',
            keyword: 'tem 6x6',
            fields: ['id'],
        ));
        $this->assertCount(2, $rowsBoth);
    }
}
