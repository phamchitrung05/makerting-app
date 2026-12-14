<?php

namespace Modules\WritingStyle\Tests\Unit;

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Modules\AiAgentStudio\Agents\DynamicJsonSchemaBuilder;
use Modules\WritingStyle\Enums\WritingContentType;
use Modules\WritingStyle\Services\DnaBlueprintService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Unit test cho DnaBlueprintService & dna_blueprint.php.
 * =====================================================================
 *
 * Kiểm chứng:
 * - Đủ 7 trục DNA chuẩn hóa và extra_fields đang bật.
 * - buildSchema() sinh JSON Schema strict tương thích DynamicJsonSchemaBuilder.
 * - buildFieldGuide() chứa hướng dẫn đầy đủ cho mọi field đang bật.
 * - emptyDna() / hydrate() / validate() hoạt động chính xác & tương thích ngược.
 * =====================================================================
 */
class DnaBlueprintServiceTest extends TestCase
{
    public function test_blueprint_has_seven_dna_sections_and_builds_valid_schema(): void
    {
        $service = app(DnaBlueprintService::class);
        $sections = $service->sections();

        $this->assertSame([
            'persona_stance',
            'tone_emotion',
            'syntax_cadence',
            'lexicon_mechanics',
            'rhetoric_reasoning',
            'discourse_structure',
            'guardrails_anchors',
        ], array_keys($sections));

        $schema = $service->buildSchema();
        $this->assertSame('object', $schema['type']);
        $this->assertFalse($schema['additionalProperties']);
        $this->assertContains('persona_stance', $schema['required']);
        $this->assertContains('style_summary', $schema['required']);
        $this->assertContains('evidence', $schema['required']);

        // Bảo đảm schema tương thích 100% với DynamicJsonSchemaBuilder của AiAgentStudio.
        $builtFields = DynamicJsonSchemaBuilder::build(new JsonSchemaTypeFactory(), $schema);
        $this->assertArrayHasKey('persona_stance', $builtFields);
        $this->assertArrayHasKey('tone_emotion', $builtFields);
        $this->assertArrayHasKey('guardrails_anchors', $builtFields);
        $this->assertArrayHasKey('evidence', $builtFields);
    }

    public function test_field_guide_contains_enabled_fields_and_instructions(): void
    {
        $service = app(DnaBlueprintService::class);
        $guide = $service->buildFieldGuide();

        $this->assertStringContainsString('<dna_field_guide', $guide);
        $this->assertStringContainsString('persona_stance.author_role', $guide);
        $this->assertStringContainsString('lexicon_mechanics.particles_and_fillers', $guide);
        $this->assertStringContainsString('guardrails_anchors.source_specific_items', $guide);
        $this->assertStringContainsString('supports_state=true', $guide);
    }

    public function test_empty_dna_hydrate_with_overrides_and_validate(): void
    {
        $service = app(DnaBlueprintService::class);
        $empty = $service->emptyDna();

        $this->assertSame([], $service->validate($empty));

        // Giả lập bản ghi cũ chỉ có 1 vài trường, sau khi hydrate vẫn đủ 7 trục và nhận overrides.
        $legacyPartial = [
            'persona_stance' => [
                'self_pronouns' => ['mình', 'nhà em'],
            ],
        ];
        $overrides = [
            'lexicon_mechanics' => [
                'particles_and_fillers' => [
                    'value' => ['nha', 'thôi mà!'],
                    'state' => DnaBlueprintService::STATE_OBSERVED,
                    'scope' => DnaBlueprintService::SCOPE_CROSS,
                    'evidence_ids' => ['ev_01'],
                ],
            ],
        ];

        $hydrated = $service->hydrate($legacyPartial, $overrides);

        $this->assertSame([], $service->validate($hydrated));
        $this->assertSame(['mình', 'nhà em'], $hydrated['persona_stance']['self_pronouns']['value']);
        $this->assertSame(DnaBlueprintService::STATE_INFERRED, $hydrated['persona_stance']['self_pronouns']['state']);
        $this->assertSame(['nha', 'thôi mà!'], $hydrated['lexicon_mechanics']['particles_and_fillers']['value']);
        $this->assertSame(DnaBlueprintService::STATE_OBSERVED, $hydrated['lexicon_mechanics']['particles_and_fillers']['state']);
        $this->assertSame(DnaBlueprintService::SCOPE_CROSS, $hydrated['lexicon_mechanics']['particles_and_fillers']['scope']);

        // Kiểm tra validate bắt lỗi enum / bipolar_scale ngoài biên.
        $invalid = $hydrated;
        $invalid['persona_stance']['author_role']['value'] = 'invalid_role';
        $invalid['tone_emotion']['formality']['value'] = 99;
        $errors = $service->validate($invalid);
        $this->assertCount(2, $errors);
    }

    public function test_each_content_type_builds_distinct_specialized_dna_blueprint_and_schema(): void
    {
        $service = app(DnaBlueprintService::class);
        $all = $service->forAllContentTypes();

        $this->assertSame([
            WritingContentType::Article->value,
            WritingContentType::SocialPost->value,
            WritingContentType::VideoScript->value,
            WritingContentType::SalesConsultation->value,
            WritingContentType::Agent->value,
        ], array_keys($all));

        $expectedSpecializedSection = [
            WritingContentType::Article->value           => 'article_architecture',
            WritingContentType::SocialPost->value        => 'social_engagement',
            WritingContentType::VideoScript->value       => 'video_production_flow',
            WritingContentType::SalesConsultation->value => 'sales_consultation_flow',
            WritingContentType::Agent->value             => 'agent_communication_flow',
        ];

        foreach ($expectedSpecializedSection as $contentType => $sectionKey) {
            $sections = $service->sections($contentType);
            $this->assertArrayHasKey($sectionKey, $sections);

            $schema = $service->buildSchema($contentType);
            $this->assertContains($sectionKey, $schema['required']);

            $builtFields = DynamicJsonSchemaBuilder::build(new JsonSchemaTypeFactory(), $schema);
            $this->assertArrayHasKey($sectionKey, $builtFields);

            $empty = $service->emptyDna($contentType);
            $this->assertSame([], $service->validate($empty, $contentType));
        }

        // Riêng Văn phong tư vấn bán hàng có thêm trục xử lý từ chối, quy tắc ghép cặp xưng hô & không dùng trục bài viết dài.
        $salesSections = $service->sections(WritingContentType::SalesConsultation->value);
        $this->assertArrayHasKey('objection_and_trust', $salesSections);
        $this->assertArrayHasKey('pronoun_pairing_rules', $salesSections['persona_stance']['fields']);
        $this->assertSame(8, $salesSections['persona_stance']['fields']['pronoun_pairing_rules']['max_items']);
        $this->assertArrayNotHasKey('discourse_structure', $salesSections);
        $this->assertArrayNotHasKey('rhetoric_reasoning', $salesSections);

        $salesGuide = $service->buildFieldGuide(WritingContentType::SalesConsultation->value);
        $this->assertStringContainsString('persona_stance.pronoun_pairing_rules', $salesGuide);

        $socialSections = $service->sections(WritingContentType::SocialPost->value);
        $this->assertArrayNotHasKey('pronoun_pairing_rules', $socialSections['persona_stance']['fields']);

        // Loại Văn phong AI Agent / Trợ lý có 2 trục chuyên biệt cho box chat & không dùng trục bài viết dài.
        $agentSections = $service->sections(WritingContentType::Agent->value);
        $this->assertArrayHasKey('agent_communication_flow', $agentSections);
        $this->assertArrayHasKey('agent_channel_guardrails', $agentSections);
        $this->assertArrayHasKey('pronoun_pairing_rules', $agentSections['persona_stance']['fields']);
        $this->assertArrayHasKey('bubble_split_strategy', $agentSections['syntax_cadence']['fields']);
        $this->assertArrayNotHasKey('discourse_structure', $agentSections);
        $this->assertArrayNotHasKey('rhetoric_reasoning', $agentSections);
    }
}
