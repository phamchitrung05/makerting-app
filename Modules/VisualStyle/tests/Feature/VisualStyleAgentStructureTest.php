<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Ai\Tools\Request as ToolRequest;
use Mockery;
use Modules\AiAgentStudio\Agents\DynamicJsonSchemaBuilder;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentSkill;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\AiAgentStudio\Services\AgentPresetSyncService;
use Modules\AiAgentStudio\Services\AgentSkillSyncService;
use Modules\AiAgentStudio\Tools\AuthorizedSdkToolWrapper;
use Modules\AiAgentStudio\Tools\ToolTraceCollector;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiImageRequest;
use Modules\CoreAi\DTOs\AiImageResponse;
use Modules\CoreAi\Models\AiRun;
use Modules\Identity\Models\User;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Tests\Concerns\UsesIsolatedMediaDisks;
use Modules\VisualStyle\Ai\Presets\VisualStyleArtDirectorPreset;
use Modules\VisualStyle\Ai\Presets\VisualStyleDnaAnalyzerPreset;
use Modules\VisualStyle\Ai\Skills\LandscapePhotographySkill;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleShot;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test cấu trúc Agent & Tools cho module VisualStyle.
 * =====================================================================
 *
 * Kiểm chứng:
 * - `VisualStyleServiceProvider` đăng ký đủ 4 Tools vào `AgentToolRegistryContract`
 *   và 2 Agent Presets vào `AgentPresetRegistry`.
 * - `AgentPresetSyncService::syncAll()` tạo được hồ sơ `ai_agents` hoàn chỉnh;
 *   `output_schema_json` của `visual_style.dna_analyzer` dựng sạch qua
 *   `DynamicJsonSchemaBuilder::build()`.
 * - Các Tool `list_active`, `get_dna`, `preview_prompt`, `generate_image`
 *   trả JSON đúng hợp đồng và bị chặn an toàn bởi `AuthorizedSdkToolWrapper`
 *   khi user thiếu quyền Spatie tương ứng.
 * =====================================================================
 */
class VisualStyleAgentStructureTest extends TestCase
{
    use RefreshDatabase;
    use UsesIsolatedMediaDisks;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpIsolatedMediaDisks();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'visual.style.view',
            'visual.style.create',
            'visual.style.manage',
            'visual.generate',
        ] as $perm) {
            Permission::findOrCreate($perm, 'admin');
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownIsolatedMediaDisks();
        parent::tearDown();
    }

    private function makeUser(array $perms = []): User
    {
        static $seq = 0;
        $seq++;

        $user = User::query()->create([
            'name' => "VS Agent User {$seq}",
            'email' => "vs-agent-user-{$seq}@example.test",
            'password' => Hash::make('secret123'),
        ]);

        if ($perms !== []) {
            $user->givePermissionTo($perms);
        }

        return $user;
    }

    private function sampleDna(): array
    {
        return [
            'composition' => [
                'camera_angle' => 'eye_level',
                'framing_rule' => 'rule_of_thirds',
                'depth_of_field' => 'shallow_dof',
                'negative_space' => 'balanced',
            ],
            'camera' => [
                'lens_type' => 'standard_50',
                'shot_medium' => 'photo',
                'perspective' => 'natural',
            ],
            'lighting' => [
                'tone' => 'warm_cinematic',
                'key_light' => 'side_45',
                'shadow_style' => 'soft_gradual',
            ],
            'environment' => [
                'setting' => 'interior',
                'backdrop' => 'Bàn gỗ ấm áp với hậu cảnh mờ nhẹ.',
                'atmosphere' => 'clean',
            ],
            'color_mood' => [
                'palette_hex' => ['#0F172A', '#D97706', '#FEF3C7'],
                'temperature' => 'warm',
                'contrast' => 'high',
                'grade' => 'teal_orange',
            ],
            'subject_rules' => [
                'preserve' => ['Giữ đúng dáng sản phẩm'],
                'forbidden' => ['Không watermark'],
            ],
            'style_constraints' => 'Chất ảnh film mềm mại, ánh sáng nghiêng 45 độ, tương phản ấm áp.',
            'confidence' => 0.92,
            'taxonomy_suggestion' => ['Điện ảnh ấm'],
        ];
    }

    public function test_visual_style_tools_and_presets_are_registered_and_syncable(): void
    {
        /** @var AgentToolRegistryContract $toolRegistry */
        $toolRegistry = app(AgentToolRegistryContract::class);

        foreach ([
            'visual_style.list_active' => 'visual.style.view',
            'visual_style.get_dna' => 'visual.style.view',
            'visual_style.preview_prompt' => 'visual.style.view',
            'visual_style.generate_image' => 'visual.generate',
        ] as $key => $permission) {
            $this->assertTrue($toolRegistry->has($key), "Thiếu tool {$key}");
            $tool = $toolRegistry->get($key);
            $this->assertSame('visualstyle', $tool->module());
            $this->assertSame($permission, $tool->requiredPermission());
        }

        /** @var AgentSkillRegistryContract $skillRegistry */
        $skillRegistry = app(AgentSkillRegistryContract::class);
        $this->assertTrue($skillRegistry->has(LandscapePhotographySkill::CODE));
        $landscapeSkill = $skillRegistry->get(LandscapePhotographySkill::CODE);
        $this->assertSame('visualstyle', $landscapeSkill->module());

        /** @var AgentSkillSyncService $skillSync */
        $skillSync = app(AgentSkillSyncService::class);
        $skillSummary = $skillSync->syncAll();
        $this->assertSame(1, $skillSummary['created']);
        $this->assertDatabaseHas('ai_agent_skills', [
            'code' => LandscapePhotographySkill::CODE,
            'module_scope' => AiAgent::SCOPE_VISUAL_STYLE,
            'is_system' => true,
            'is_active' => true,
        ]);

        /** @var AgentPresetRegistry $presetRegistry */
        $presetRegistry = app(AgentPresetRegistry::class);
        $this->assertTrue($presetRegistry->has(VisualStyleDnaAnalyzerPreset::CODE));
        $this->assertTrue($presetRegistry->has(VisualStyleArtDirectorPreset::CODE));

        /** @var AgentPresetSyncService $syncService */
        $syncService = app(AgentPresetSyncService::class);
        $summary = $syncService->syncAll();

        $this->assertSame(2, $summary['created']);
        $this->assertDatabaseHas('ai_agents', [
            'code' => VisualStyleDnaAnalyzerPreset::CODE,
            'module_scope' => AiAgent::SCOPE_VISUAL_STYLE,
            'is_system' => true,
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('ai_agents', [
            'code' => VisualStyleArtDirectorPreset::CODE,
            'module_scope' => AiAgent::SCOPE_VISUAL_STYLE,
            'is_system' => true,
            'is_active' => true,
        ]);

        $artDirector = AiAgent::query()->where('code', VisualStyleArtDirectorPreset::CODE)->firstOrFail();
        $this->assertContains(LandscapePhotographySkill::CODE, $artDirector->enabledSkills());
        $this->assertInstanceOf(AiAgentSkill::class, AiAgentSkill::query()->where('code', LandscapePhotographySkill::CODE)->first());

        $analyzer = AiAgent::query()->where('code', VisualStyleDnaAnalyzerPreset::CODE)->firstOrFail();
        $schemaFields = DynamicJsonSchemaBuilder::build(new JsonSchemaTypeFactory(), $analyzer->output_schema_json ?? []);
        $this->assertArrayHasKey('composition', $schemaFields);
        $this->assertArrayHasKey('color_mood', $schemaFields);
        $this->assertArrayHasKey('confidence', $schemaFields);
    }

    public function test_list_get_dna_and_preview_tools_work_and_respect_permissions(): void
    {
        $activeStyle = VisualStyle::query()->create([
            'name' => 'Cinematic Coffee Tone',
            'description' => 'Tông ấm điện ảnh cho sản phẩm lifestyle',
            'dna_json' => $this->sampleDna(),
            'negative_prompt' => 'blurry, watermark',
            'status' => VisualStyleStatus::Active->value,
            'is_enabled' => true,
        ]);

        VisualStyleShot::query()->create([
            'visual_style_id' => $activeStyle->id,
            'code' => 'hero',
            'name' => 'Hero Shot',
            'suggested_aspect_ratio' => '16:9',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        VisualStyle::query()->create([
            'name' => 'Draft Style',
            'status' => VisualStyleStatus::Draft->value,
            'is_enabled' => true,
        ]);

        /** @var AgentToolRegistryContract $registry */
        $registry = app(AgentToolRegistryContract::class);

        $noPermUser = $this->makeUser([]);
        $noPermCtx = new AgentExecutionContext(userId: $noPermUser->id);
        $deniedWrapper = new AuthorizedSdkToolWrapper($registry->get('visual_style.list_active'), $noPermCtx, new ToolTraceCollector());
        $denied = json_decode((string) $deniedWrapper->handle(new ToolRequest([])), true);
        $this->assertFalse($denied['ok']);
        $this->assertSame('permission_denied', $denied['error']);

        $viewer = $this->makeUser(['visual.style.view']);
        $viewerCtx = new AgentExecutionContext(userId: $viewer->id);

        $listWrapper = new AuthorizedSdkToolWrapper($registry->get('visual_style.list_active'), $viewerCtx, new ToolTraceCollector());
        $listed = json_decode((string) $listWrapper->handle(new ToolRequest(['keyword' => 'Coffee'])), true);
        $this->assertTrue($listed['ok']);
        $this->assertSame(1, $listed['count']);
        $this->assertSame($activeStyle->id, $listed['items'][0]['visual_style_id']);
        $this->assertSame('hero', $listed['items'][0]['shots'][0]['code']);

        $dnaWrapper = new AuthorizedSdkToolWrapper($registry->get('visual_style.get_dna'), $viewerCtx, new ToolTraceCollector());
        $dnaOut = json_decode((string) $dnaWrapper->handle(new ToolRequest(['visual_style_id' => $activeStyle->id])), true);
        $this->assertTrue($dnaOut['ok']);
        $this->assertSame('photo', $dnaOut['visual_style']['dna']['camera']['shot_medium']);
        $this->assertSame('blurry, watermark', $dnaOut['visual_style']['negative_prompt']);

        $previewWrapper = new AuthorizedSdkToolWrapper($registry->get('visual_style.preview_prompt'), $viewerCtx, new ToolTraceCollector());
        $previewOut = json_decode((string) $previewWrapper->handle(new ToolRequest([
            'visual_style_id' => $activeStyle->id,
            'subject' => 'A ceramic espresso cup',
            'shot_code' => 'hero',
        ])), true);
        $this->assertTrue($previewOut['ok']);
        $this->assertSame('16:9', $previewOut['aspect_ratio']);
        $this->assertStringContainsString('A ceramic espresso cup', $previewOut['prompt']);
        $this->assertNull($activeStyle->fresh()->compiled_prompt_preview);
    }

    public function test_generate_image_from_dna_tool_enforces_permission_and_stores_media(): void
    {
        $style = VisualStyle::query()->create([
            'name' => 'Studio Minimal',
            'dna_json' => $this->sampleDna(),
            'status' => VisualStyleStatus::Active->value,
            'is_enabled' => true,
        ]);

        /** @var AgentToolRegistryContract $registry */
        $registry = app(AgentToolRegistryContract::class);
        $tool = $registry->get('visual_style.generate_image');

        $viewerOnly = $this->makeUser(['visual.style.view']);
        $deniedWrapper = new AuthorizedSdkToolWrapper($tool, new AgentExecutionContext(userId: $viewerOnly->id), new ToolTraceCollector());
        $denied = json_decode((string) $deniedWrapper->handle(new ToolRequest([
            'visual_style_id' => $style->id,
            'subject' => 'A glass bottle',
        ])), true);
        $this->assertFalse($denied['ok']);
        $this->assertSame('permission_denied', $denied['error']);

        $pngBinary = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $fakeRun = new AiRun([
            'id' => (string) Str::uuid(),
            'module' => 'visual-style',
            'operation' => 'generate-image',
            'status' => 'ready',
        ]);

        $mockGateway = Mockery::mock(CoreAiGatewayContract::class);
        $mockGateway->shouldReceive('generateImage')
            ->once()
            ->withArgs(fn (AiImageRequest $req): bool => $req->aspectRatio === '9:16'
                && str_contains($req->prompt, 'Minimal ceramic vase'))
            ->andReturn(new AiImageResponse(
                images: [['mime' => 'image/png', 'data' => $pngBinary]],
                revisedPrompt: 'Minimal ceramic vase, warm cinematic lighting',
                providerKey: 'gemini',
                remoteModelId: 'imagen-3',
            ));
        $mockGateway->shouldReceive('lastRun')->andReturn($fakeRun);
        $this->app->instance(CoreAiGatewayContract::class, $mockGateway);

        $generator = $this->makeUser(['visual.generate']);
        $wrapper = new AuthorizedSdkToolWrapper($tool, new AgentExecutionContext(userId: $generator->id), new ToolTraceCollector());
        $result = json_decode((string) $wrapper->handle(new ToolRequest([
            'visual_style_id' => $style->id,
            'subject' => 'Minimal ceramic vase',
            'aspect_ratio' => '9:16',
        ])), true);

        $this->assertTrue($result['ok']);
        $this->assertSame('9:16', $result['aspect_ratio']);
        $this->assertGreaterThan(0, (int) $result['media_asset_id']);

        $asset = MediaAsset::query()->find($result['media_asset_id']);
        $this->assertNotNull($asset);
        $this->assertSame('visual_style.generate', $asset->mediaFile()?->getCustomProperty('ai_generation')['source'] ?? null);
    }
}
