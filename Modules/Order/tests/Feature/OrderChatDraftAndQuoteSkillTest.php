<?php

namespace Modules\Order\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentSkill;
use Modules\AiAgentStudio\Services\AgentSkillSyncService;
use Modules\AiAgentStudio\Services\Skills\SkillDependencyValidator;
use Modules\AiAgentStudio\Services\Skills\SkillReadinessResolver;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Core\DTOs\SkillReadinessResultDto;
use Modules\OmniInbox\Ai\Presets\SalesConsultantPreset;
use Modules\Order\Ai\Skills\OrderChatDraftAndQuoteSkill;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test đăng ký, đồng bộ, validate phụ thuộc và
 * readiness cho Skill `order.chat_draft_and_quote` + `SalesConsultantPreset`.
 * =====================================================================
 */
class OrderChatDraftAndQuoteSkillTest extends TestCase
{
    use RefreshDatabase;

    public function test_skill_is_registered_syncs_cleanly_and_validates_dependencies(): void
    {
        $registry = app(AgentSkillRegistryContract::class);
        $this->assertTrue($registry->has(OrderChatDraftAndQuoteSkill::CODE));

        $skill = $registry->get(OrderChatDraftAndQuoteSkill::CODE);
        $this->assertInstanceOf(OrderChatDraftAndQuoteSkill::class, $skill);
        $this->assertArrayHasKey('references/examples-draft-and-quote.md', $skill->files());

        $validation = app(SkillDependencyValidator::class)->validateDto(
            $skill->dependencies(),
            $skill->code(),
        );
        $this->assertTrue($validation['valid'], json_encode($validation['errors']));
        $this->assertSame([], $validation['errors']);

        app(AgentSkillSyncService::class)->syncAll();
        $dbSkill = AiAgentSkill::query()->where('code', OrderChatDraftAndQuoteSkill::CODE)->first();
        $this->assertNotNull($dbSkill);
        $this->assertTrue((bool) $dbSkill->is_system);
        $this->assertTrue((bool) $dbSkill->is_active);
        $this->assertArrayHasKey('references/examples-draft-and-quote.md', $dbSkill->files_json ?? []);
    }

    public function test_readiness_reflects_required_tools_product_entity_and_optional_draft_tool(): void
    {
        app(AgentSkillSyncService::class)->syncAll();
        $resolver = app(SkillReadinessResolver::class);

        // Thiếu tool bắt buộc `order.render_quote_image` -> blocked.
        $missingQuoteTool = AiAgent::query()->create([
            'code'                        => 'test.order_missing_quote',
            'name'                        => 'Test Missing Quote',
            'module_scope'                => AiAgent::SCOPE_OMNI_INBOX,
            'system_prompt'               => 'Prompt',
            'enabled_tools_json'          => ['studio.query_data'],
            'enabled_skills_json'         => [OrderChatDraftAndQuoteSkill::CODE],
            'allowed_query_entities_json' => ['product'],
            'is_active'                   => true,
        ]);
        $this->assertSame(
            SkillReadinessResultDto::STATUS_BLOCKED,
            $resolver->resolveForCode($missingQuoteTool, OrderChatDraftAndQuoteSkill::CODE)->status,
        );

        // Đủ tool bắt buộc + product nhưng thiếu tool tùy chọn `order.upsert_draft_from_chat` -> degraded.
        $missingOptionalTool = AiAgent::query()->create([
            'code'                        => 'test.order_missing_optional',
            'name'                        => 'Test Missing Optional',
            'module_scope'                => AiAgent::SCOPE_OMNI_INBOX,
            'system_prompt'               => 'Prompt',
            'enabled_tools_json'          => ['studio.query_data', 'order.render_quote_image'],
            'enabled_skills_json'         => [OrderChatDraftAndQuoteSkill::CODE],
            'allowed_query_entities_json' => ['product'],
            'is_active'                   => true,
        ]);
        $this->assertSame(
            SkillReadinessResultDto::STATUS_DEGRADED,
            $resolver->resolveForCode($missingOptionalTool, OrderChatDraftAndQuoteSkill::CODE)->status,
        );

        // Đủ toàn bộ tool & nguồn `product` + `media` -> ready.
        $fullAgent = AiAgent::query()->create([
            'code'                        => 'test.order_full_ready',
            'name'                        => 'Test Full Ready',
            'module_scope'                => AiAgent::SCOPE_OMNI_INBOX,
            'system_prompt'               => 'Prompt',
            'enabled_tools_json'          => ['studio.query_data', 'order.render_quote_image', 'order.upsert_draft_from_chat', 'media.attach_library_image'],
            'enabled_skills_json'         => [OrderChatDraftAndQuoteSkill::CODE],
            'allowed_query_entities_json' => ['product', 'media'],
            'is_active'                   => true,
        ]);
        $this->assertSame(
            SkillReadinessResultDto::STATUS_READY,
            $resolver->resolveForCode($fullAgent, OrderChatDraftAndQuoteSkill::CODE)->status,
        );
    }

    public function test_sales_consultant_preset_includes_quote_and_draft_tools_and_skill(): void
    {
        $def = (new SalesConsultantPreset())->definition();

        $this->assertContains('order.render_quote_image', $def['enabled_tools_json']);
        $this->assertContains('order.upsert_draft_from_chat', $def['enabled_tools_json']);
        $this->assertContains('media.attach_library_image', $def['enabled_tools_json']);
        $this->assertContains(OrderChatDraftAndQuoteSkill::CODE, $def['enabled_skills_json']);
        $this->assertContains('product', $def['allowed_query_entities_json']);
        $this->assertContains('media', $def['allowed_query_entities_json']);
    }
}
