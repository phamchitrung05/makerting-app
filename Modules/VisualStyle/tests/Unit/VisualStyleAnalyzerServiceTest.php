<?php

namespace Modules\VisualStyle\Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Files\Base64Image;
use Modules\AiAgentStudio\Agents\DynamicStructuredStudioAgent;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentExecution;
use Modules\Core\Services\CredentialVault;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Models\AiProvider;
use Modules\CoreAi\Models\AiRun;
use Modules\VisualStyle\Ai\Presets\VisualStyleDnaAnalyzerPreset;
use Modules\VisualStyle\Services\VisualStyleAnalyzerService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ kiểm thử Vision Analyzer Service (chạy qua Agent `visual_style.dna_analyzer`).
 * =====================================================================
 */
class VisualStyleAnalyzerServiceTest extends TestCase
{
    use RefreshDatabase;

    private function seedVisionModel(bool $withCheaperTextOnly = false): array
    {
        /** @var CredentialVault $vault */
        $vault = app(CredentialVault::class);

        $provider = AiProvider::create([
            'key' => 'fake-vision-provider',
            'name' => 'Fake Vision Provider',
            'kind' => AiProvider::KIND_OFFICIAL,
            'driver' => AiProvider::DRIVER_OPENAI,
            'base_url' => 'https://api.openai.com/v1',
            'api_key_encrypted' => $vault->encrypt('sk-vision-test'),
            'is_active' => true,
        ]);

        if ($withCheaperTextOnly) {
            AiModel::create([
                'ai_provider_id' => $provider->id,
                'remote_model_id' => 'text-only-cheap',
                'label' => 'Text Only Cheap',
                'capabilities_json' => [AiModel::CAP_TEXT_GENERATION, AiModel::CAP_TOOL_CALLING, AiModel::CAP_STRUCTURED_OUTPUT],
                'pricing_json' => ['input_per_mtok' => 0.01, 'output_per_mtok' => 0.02],
                'is_enabled' => true,
                'is_available' => true,
            ]);
        }

        $visionModel = AiModel::create([
            'ai_provider_id' => $provider->id,
            'remote_model_id' => 'vision-fake-model',
            'label' => 'Vision Fake Model',
            'capabilities_json' => [
                AiModel::CAP_VISION,
                AiModel::CAP_TOOL_CALLING,
                AiModel::CAP_STRUCTURED_OUTPUT,
                AiModel::CAP_TEXT_GENERATION,
            ],
            'pricing_json' => ['input_per_mtok' => 0.25, 'output_per_mtok' => 0.75],
            'is_enabled' => true,
            'is_available' => true,
        ]);

        return [$provider, $visionModel];
    }

    private function dnaPayload(array $overrides = []): array
    {
        return array_replace([
            'composition' => [
                'camera_angle'    => 'low_angle',
                'framing_rule'    => 'rule_of_thirds',
                'depth_of_field'  => 'shallow_dof',
            ],
            'camera' => [
                'lens_type'    => '85mm',
                'shot_medium'  => 'photograph',
                'perspective'  => 'medium',
            ],
            'lighting' => [
                'tone'      => 'warm_golden',
                'key_light' => 'rim_light',
            ],
            'environment' => [
                'setting'    => 'studio',
                'backdrop'   => 'Nền xám nhạt tối giản.',
                'atmosphere' => 'clean',
            ],
            'color_mood' => [
                'palette_hex' => ['#1A1A2E', '#E94560', '#F5F5F5'],
                'temperature' => 'warm',
                'contrast'    => 'high',
                'grade'       => 'teal_orange',
            ],
            'subject_rules' => [
                'preserve'  => ['Giữ đúng logo', 'Giữ dáng sản phẩm'],
                'forbidden' => ['Không watermark', 'Không biến dạng bàn tay'],
            ],
            'style_constraints'   => 'Chất ảnh điện ảnh ấm áp.',
            'style_summary'       => 'Phong cách điện ảnh ấm áp phù hợp quảng cáo sản phẩm.',
            'confidence'          => 0.85,
            'taxonomy_suggestion' => [],
        ], $overrides);
    }

    public function test_analyze_dna_syncs_agent_routes_to_vision_model_and_records_traces(): void
    {
        $this->seedVisionModel(withCheaperTextOnly: true);
        DynamicStructuredStudioAgent::fake([$this->dnaPayload()]);

        $attachment = ['mime' => 'image/png', 'data' => base64_encode('FAKEPNG')];
        $out = app(VisualStyleAnalyzerService::class)->analyzeDna($attachment);

        $dna = $out['dna'];
        $diag = $out['diagnostics'];

        $this->assertTrue($dna->isComplete());
        $this->assertSame('low_angle', $dna->composition['camera_angle']);
        $this->assertSame('85mm', $dna->camera['lens_type']);
        $this->assertSame('Phong cách điện ảnh ấm áp phù hợp quảng cáo sản phẩm.', $dna->styleSummary);
        $this->assertSame(0.85, $dna->confidence);
        $this->assertSame(VisualStyleDnaAnalyzerPreset::CODE, $diag['agent_code']);
        $this->assertSame('vision-fake-model', $diag['model']);
        $this->assertSame('fake-vision-provider', $diag['provider']);
        $this->assertNotEmpty($diag['ai_run_id']);
        $this->assertNotEmpty($diag['execution_id']);

        $this->assertDatabaseHas('ai_agents', ['code' => VisualStyleDnaAnalyzerPreset::CODE]);
        $this->assertDatabaseHas('ai_agent_executions', [
            'id' => $diag['execution_id'],
            'ai_run_id' => $diag['ai_run_id'],
            'status' => AiAgentExecution::STATUS_COMPLETED,
        ]);
        $this->assertNotNull(AiRun::query()->find($diag['ai_run_id']));

        DynamicStructuredStudioAgent::assertPrompted(function ($prompt): bool {
            return count($prompt->attachments) === 1
                && $prompt->attachments[0] instanceof Base64Image;
        });
    }

    public function test_analyze_dna_normalizes_dna_and_filters_taxonomy(): void
    {
        $this->seedVisionModel();

        \Modules\Taxonomy\Models\Category::create([
            'scope' => 'visual_style', 'name' => 'Sản phẩm', 'status' => 'active',
        ]);
        \Modules\Taxonomy\Models\Category::create([
            'scope' => 'blog', 'name' => 'Blog Cat', 'status' => 'active',
        ]);
        \Modules\Taxonomy\Models\Tag::create([
            'scope' => null, 'name' => 'Giờ vàng', 'status' => 'active',
        ]);
        \Modules\Taxonomy\Models\Tag::create([
            'scope' => 'blog', 'name' => 'Blog tag', 'status' => 'active',
        ]);

        $payload = $this->dnaPayload([
            'composition' => ['camera_angle' => 'low_angle', 'framing_rule' => 'rule_of_thirds', 'depth_of_field' => 'deep', 'extra_key' => 'drop_me'],
            'category_suggestions' => ['sản phẩm', 'Thương mại mới', 'Blog Cat', 'Sản phẩm'],
            'tag_suggestions'      => ['giờ vàng', 'Tối giản mới', 'Blog tag', 'Giờ vàng'],
            'taxonomy_suggestion'  => ['Sản phẩm', 'giờ vàng', 'Blog tag', 'không tồn tại', 'Sản phẩm'],
        ]);
        DynamicStructuredStudioAgent::fake([$payload]);

        $out = app(VisualStyleAnalyzerService::class)->analyzeDna(
            ['mime' => 'image/png', 'data' => base64_encode('FAKE')],
        );

        $dna = $out['dna'];
        $this->assertArrayNotHasKey('extra_key', $dna->composition);

        // category_suggestions & tag_suggestions: khớp hoa/thường DB, giữ gợi ý mới hợp lệ, loại scope khác.
        $this->assertSame(['Sản phẩm', 'Thương mại mới'], $dna->categorySuggestions);
        $this->assertSame(['Giờ vàng', 'Tối giản mới'], $dna->tagSuggestions);

        // Legacy taxonomy_suggestion chỉ giữ mục đã tồn tại trong scope visual_style/null.
        $sug = $dna->taxonomySuggestion;
        $this->assertContains('Sản phẩm', $sug);
        $this->assertContains('giờ vàng', $sug);
        $this->assertNotContains('Blog tag', $sug);
        $this->assertNotContains('không tồn tại', $sug);
        $this->assertLessThanOrEqual(5, count($sug));
    }

    public function test_analyze_dna_rejects_empty_or_invalid_structured_output(): void
    {
        $this->seedVisionModel();
        DynamicStructuredStudioAgent::fake([[]]);

        try {
            app(VisualStyleAnalyzerService::class)->analyzeDna(
                ['mime' => 'image/png', 'data' => base64_encode('FAKE')],
            );
            $this->fail('Kỳ vọng AiGatewayException truncated_output.');
        } catch (AiGatewayException $e) {
            $this->assertSame('truncated_output', $e->errorCode());
        }
    }

    public function test_analyze_media_reads_stream_and_respects_customized_agent_prompt(): void
    {
        $this->seedVisionModel();

        AiAgent::query()->create([
            'code' => VisualStyleDnaAnalyzerPreset::CODE,
            'name' => 'Custom Analyzer',
            'module_scope' => AiAgent::SCOPE_VISUAL_STYLE,
            'system_prompt' => 'CUSTOM STUDIO ANALYZER PROMPT',
            'output_schema_json' => \Modules\VisualStyle\Services\VisualStyleDnaDefinition::schema(),
            'is_system' => true,
            'is_active' => true,
        ]);

        DynamicStructuredStudioAgent::fake([$this->dnaPayload()]);

        $asset = \Modules\Media\Models\MediaAsset::create([
            'kind' => \Modules\Media\Models\MediaAsset::KIND_IMAGE,
            'title' => 'Ref image',
            'visibility' => 'public',
            'checksum_sha256' => hash('sha256', 'dummy'),
        ]);

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $tmp = tempnam(sys_get_temp_dir(), 'tst_');
        file_put_contents($tmp, $png);
        $asset->addMedia($tmp)->toMediaCollection(\Modules\Media\Models\MediaAsset::COLLECTION_LIBRARY, 'media_public');

        $out = app(VisualStyleAnalyzerService::class)->analyzeMedia($asset->id);

        $this->assertTrue($out['dna']->isComplete());
        $this->assertSame('vision-fake-model', $out['diagnostics']['model']);

        DynamicStructuredStudioAgent::assertPrompted(function ($prompt): bool {
            return str_contains((string) $prompt->agent->instructions(), 'CUSTOM STUDIO ANALYZER PROMPT');
        });
    }

    public function test_analyze_media_v2_uses_unified_dna_analyzer_agent_with_8_dna_schema_and_taxonomy_filtering(): void
    {
        $this->seedVisionModel();

        \Modules\Taxonomy\Models\Category::create([
            'scope' => 'visual_style', 'name' => 'Tem Nhãn 2D', 'status' => 'active',
        ]);
        \Modules\Taxonomy\Models\Category::create([
            'scope' => 'blog', 'name' => 'Tin tức Blog', 'status' => 'active',
        ]);
        \Modules\Taxonomy\Models\Tag::create([
            'scope' => 'visual_style', 'name' => 'Màu nước', 'status' => 'active',
        ]);

        DynamicStructuredStudioAgent::fake([[
            'composition'  => ['layout_mode' => 'badge', 'alignment' => 'center'],
            'camera'       => ['render_mode' => 'flat_2d', 'lens_type' => null],
            'lighting'     => ['lighting_mode' => 'flat'],
            'environment'  => ['background_type' => 'solid', 'backdrop' => 'Nền giấy kem nhạt.'],
            'color_mood'   => ['palette_hex' => ['#F5EBD2', '#E66414', '#2C1E16'], 'temperature' => 'warm'],
            'typography'   => ['font_group' => 'handwritten', 'letter_shape' => 'rounded'],
            'illustration' => ['technique' => 'watercolor'],
            'decoration'   => ['frame_style' => 'scalloped'],
            'section_states' => [
                'composition'  => 'applicable',
                'camera'       => 'applicable',
                'lighting'     => 'applicable',
                'environment'  => 'applicable',
                'color_mood'   => 'applicable',
                'typography'   => 'applicable',
                'illustration' => 'applicable',
                'decoration'   => 'applicable',
            ],
            'subject_rules' => [
                'preserve'  => ['Chữ sắc nét'],
                'forbidden' => ['Không watermark'],
            ],
            'content_exclusions' => [
                'brand_names'           => ['TIỆM DÂU MẪU'],
                'product_names'         => ['Sữa chua dâu'],
                'contact_info'          => ['0909123456'],
                'characters_or_mascots' => [],
                'sample_text'           => [],
            ],
            'style_constraints'    => 'Chất giấy mỹ thuật ấm, nét cọ màu nước mềm.',
            'style_summary'        => 'Phong cách tem nhãn màu nước thủ công ấm áp.',
            'confidence'           => 0.91,
            'category_suggestions' => ['tem nhãn 2d', 'Tin tức Blog', 'Bao bì F&B'],
            'tag_suggestions'      => ['màu nước', 'Thủ công'],
        ]]);

        $asset = \Modules\Media\Models\MediaAsset::create([
            'kind' => \Modules\Media\Models\MediaAsset::KIND_IMAGE,
            'title' => 'Ref sticker',
            'visibility' => 'public',
            'checksum_sha256' => hash('sha256', 'dummy-v2'),
        ]);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $tmp = tempnam(sys_get_temp_dir(), 'tst_v2_');
        file_put_contents($tmp, $png);
        $asset->addMedia($tmp)->toMediaCollection(\Modules\Media\Models\MediaAsset::COLLECTION_LIBRARY, 'media_public');

        $out = app(VisualStyleAnalyzerService::class)->analyzeMediaV2($asset->id, 'print_label');

        $this->assertSame(VisualStyleDnaAnalyzerPreset::CODE, $out['diagnostics']['agent_code']);
        $this->assertDatabaseMissing('ai_agents', ['code' => 'visual_style.dna_analyzer_v2']);
        $this->assertSame('2.0', $out['dna']['schema_version']);
        $this->assertSame('handwritten', $out['dna']['typography']['font_group']);
        $this->assertSame(['TIỆM DÂU MẪU'], $out['dna']['content_exclusions']['brand_names']);
        $this->assertSame(['Tem Nhãn 2D', 'Bao bì F&B'], $out['dna']['category_suggestions']);
        $this->assertSame(['Màu nước', 'Thủ công'], $out['dna']['tag_suggestions']);
    }
}
