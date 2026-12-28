<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Hash;
use Illuminate\JsonSchema\Types\NumberType;
use Laravel\Ai\Tools\Request as ToolRequest;
use Modules\AiAgentStudio\Agents\DynamicJsonSchemaBuilder;
use Modules\AiAgentStudio\Ai\Tools\QuerySystemDataTool;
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
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Identity\Models\User;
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
 * - `VisualStyleServiceProvider` đăng ký đủ 2 Tools (`list_active`, `get_dna`)
 *   vào `AgentToolRegistryContract` và 2 Agent Presets vào `AgentPresetRegistry`.
 * - `AgentPresetSyncService::syncAll()` tạo được hồ sơ `ai_agents` hoàn chỉnh;
 *   `visual_style.art_director` dùng tool `media.generate_image` thống nhất
 *   từ `Modules/Media`, và `output_schema_json` của `visual_style.dna_analyzer`
 *   dựng sạch qua `DynamicJsonSchemaBuilder::build()`.
 * - Các Tool `list_active`, `get_dna` trả JSON đúng hợp đồng và bị chặn an toàn
 *   bởi `AuthorizedSdkToolWrapper` khi user thiếu quyền Spatie tương ứng.
 * =====================================================================
 */
class VisualStyleAgentStructureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'visual.style.view',
            'visual.style.create',
            'visual.style.manage',
        ] as $perm) {
            Permission::findOrCreate($perm, 'admin');
        }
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
                'lens_type' => '50mm',
                'shot_medium' => 'photograph',
                'perspective' => 'medium',
            ],
            'lighting' => [
                'tone' => 'warm_golden',
                'key_light' => 'rim_light',
                'shadow_style' => 'soft',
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
            'style_constraints' => 'Chất ảnh film mềm mại, ánh sáng ấm áp, tương phản vừa.',
            'confidence' => 0.92,
            'taxonomy_suggestion' => ['Điện ảnh ấm'],
        ];
    }

    public function test_visual_style_tools_and_presets_are_registered_and_syncable(): void
    {
        /** @var AgentToolRegistryContract $toolRegistry */
        $toolRegistry = app(AgentToolRegistryContract::class);

        $this->assertFalse($toolRegistry->has('visual_style.list_active'));
        $this->assertFalse($toolRegistry->has('visual_style.get_dna'));
        $this->assertFalse($toolRegistry->has('visual_style.preview_prompt'));
        $this->assertFalse($toolRegistry->has('visual_style.generate_image'));

        /** @var QueryableEntityRegistryContract $entityRegistry */
        $entityRegistry = app(QueryableEntityRegistryContract::class);
        $this->assertTrue($entityRegistry->has('visual_style'));
        $this->assertSame('visual.style.view', $entityRegistry->get('visual_style')?->requiredPermission());

        /** @var AgentSkillRegistryContract $skillRegistry */
        $skillRegistry = app(AgentSkillRegistryContract::class);
        $this->assertTrue($skillRegistry->has(LandscapePhotographySkill::CODE));
        $landscapeSkill = $skillRegistry->get(LandscapePhotographySkill::CODE);
        $this->assertSame('visualstyle', $landscapeSkill->module());

        /** @var AgentSkillSyncService $skillSync */
        $skillSync = app(AgentSkillSyncService::class);
        $skillSummary = $skillSync->syncAll();
        $this->assertGreaterThanOrEqual(1, $skillSummary['created']);
        $this->assertSame(
            1,
            AiAgentSkill::query()
                ->where('module_scope', AiAgent::SCOPE_VISUAL_STYLE)
                ->where('is_system', true)
                ->count()
        );
        $this->assertDatabaseHas('ai_agent_skills', [
            'code' => LandscapePhotographySkill::CODE,
            'module_scope' => AiAgent::SCOPE_VISUAL_STYLE,
            'is_system' => true,
            'is_active' => true,
        ]);

        /** @var AgentPresetRegistry $presetRegistry */
        $presetRegistry = app(AgentPresetRegistry::class);
        $this->assertTrue($presetRegistry->has(VisualStyleDnaAnalyzerPreset::CODE));
        $this->assertTrue($presetRegistry->has(\Modules\VisualStyle\Ai\Presets\VisualStyleDnaV2AnalyzerPreset::CODE));
        $this->assertTrue($presetRegistry->has(VisualStyleArtDirectorPreset::CODE));

        /** @var AgentPresetSyncService $syncService */
        $syncService = app(AgentPresetSyncService::class);
        $summary = $syncService->syncAll();

        $this->assertGreaterThanOrEqual(3, $summary['created']);
        $this->assertSame(
            3,
            AiAgent::query()
                ->where('module_scope', AiAgent::SCOPE_VISUAL_STYLE)
                ->where('is_system', true)
                ->count()
        );
        $this->assertDatabaseHas('ai_agents', [
            'code' => \Modules\VisualStyle\Ai\Presets\VisualStyleDnaV2AnalyzerPreset::CODE,
            'module_scope' => AiAgent::SCOPE_VISUAL_STYLE,
            'is_system' => true,
            'is_active' => true,
        ]);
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
        $this->assertContains(QuerySystemDataTool::KEY, $artDirector->enabledTools());
        $this->assertContains('media.generate_image', $artDirector->enabledTools());
        $this->assertContains('visual_style', $artDirector->allowedQueryEntities());
        $this->assertContains('media', $artDirector->allowedQueryEntities());
        $this->assertNotContains('visual_style.generate_image', $artDirector->enabledTools());
        $this->assertNotContains('visual_style.preview_prompt', $artDirector->enabledTools());
        $this->assertInstanceOf(AiAgentSkill::class, AiAgentSkill::query()->where('code', LandscapePhotographySkill::CODE)->first());

        $analyzer = AiAgent::query()->where('code', VisualStyleDnaAnalyzerPreset::CODE)->firstOrFail();
        $schemaFields = DynamicJsonSchemaBuilder::build(new JsonSchemaTypeFactory(), $analyzer->output_schema_json ?? []);
        $this->assertArrayHasKey('composition', $schemaFields);
        $this->assertArrayHasKey('color_mood', $schemaFields);
        $this->assertArrayHasKey('confidence', $schemaFields);

        // Kiểm chứng DynamicJsonSchemaBuilder giữ nguyên pattern/minLength/minimum/maximum cho Agent.
        $confidenceSchema = $schemaFields['confidence']->toArray();
        $this->assertInstanceOf(NumberType::class, $schemaFields['confidence']);
        $this->assertSame(0, $confidenceSchema['minimum']);
        $this->assertSame(1, $confidenceSchema['maximum']);
        $envProps = $schemaFields['environment']->toArray()['properties'] ?? [];
        $this->assertSame(1, $envProps['backdrop']['minLength'] ?? null);
        $colorProps = $schemaFields['color_mood']->toArray()['properties'] ?? [];
        $this->assertSame('^#[0-9A-Fa-f]{6}$', $colorProps['palette_hex']['items']['pattern'] ?? null);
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
        $noPermCtx = new AgentExecutionContext(
            userId: $noPermUser->id,
            variables: ['allowed_query_entities' => ['visual_style']],
        );
        $deniedWrapper = new AuthorizedSdkToolWrapper($registry->get(QuerySystemDataTool::KEY), $noPermCtx, new ToolTraceCollector());
        $denied = json_decode((string) $deniedWrapper->handle(new ToolRequest(['entity' => 'visual_style'])), true);
        $this->assertFalse($denied['ok']);
        $this->assertSame('permission_denied', $denied['error']);

        $viewer = $this->makeUser(['visual.style.view']);
        $viewerCtx = new AgentExecutionContext(
            userId: $viewer->id,
            variables: ['allowed_query_entities' => ['visual_style', 'media']],
        );

        // Kiểm chứng mọi tool khả dụng của Art Director dựng được JSON Schema an toàn qua SDK wrapper.
        $schemaFactory = new JsonSchemaTypeFactory();
        foreach ([QuerySystemDataTool::KEY, 'media.generate_image'] as $toolKey) {
            $wrapper = new AuthorizedSdkToolWrapper($registry->get($toolKey), $viewerCtx, new ToolTraceCollector());
            $this->assertIsArray($wrapper->schema($schemaFactory));
        }

        $queryWrapper = new AuthorizedSdkToolWrapper($registry->get(QuerySystemDataTool::KEY), $viewerCtx, new ToolTraceCollector());
        $listed = json_decode((string) $queryWrapper->handle(new ToolRequest([
            'entity' => 'visual_style',
            'keyword' => 'Coffee',
            'includes' => ['shots'],
        ])), true);
        $this->assertTrue($listed['ok']);
        $this->assertSame(1, $listed['count']);
        $this->assertSame($activeStyle->id, $listed['items'][0]['id']);
        $this->assertSame('hero', $listed['items'][0]['shots'][0]['code']);

        $dnaOut = json_decode((string) $queryWrapper->handle(new ToolRequest([
            'entity' => 'visual_style',
            'id' => $activeStyle->id,
            'fields' => ['id', 'dna', 'negative_prompt'],
        ])), true);
        $this->assertTrue($dnaOut['ok']);
        $this->assertSame('photograph', $dnaOut['items'][0]['dna']['camera']['shot_medium']);
        $this->assertSame('blurry, watermark', $dnaOut['items'][0]['negative_prompt']);
    }
}
