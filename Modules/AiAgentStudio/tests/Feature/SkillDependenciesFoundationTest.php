<?php

namespace Modules\AiAgentStudio\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Modules\AiAgentStudio\Models\AiAgentSkill;
use Modules\AiAgentStudio\Registries\AgentSkillRegistry;
use Modules\AiAgentStudio\Rules\ValidSkillDependenciesRule;
use Modules\AiAgentStudio\Services\AgentSkillSyncService;
use Modules\Core\Contracts\HasSkillDependenciesContract;
use Modules\Core\Contracts\StudioSkillContract;
use Modules\Core\DTOs\SkillDependencySetDto;
use Modules\Core\DTOs\SkillReadinessResultDto;
use Modules\Identity\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử Task S1 — Contract phụ thuộc Skill tùy chọn
 * (`HasSkillDependenciesContract`), DTOs, chống ghi đè `AgentSkillRegistry`,
 * `ValidSkillDependenciesRule`, sync bảo vệ bản Admin (`SK01`, `SK02`,
 * `SK03`, `SK16`) và HTTP API Skills.
 * =====================================================================
 */
class SkillDependenciesFoundationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['agent.view', 'agent.create', 'agent.manage'] as $perm) {
            Permission::findOrCreate($perm, 'admin');
        }
    }

    public function test_registry_distinguishes_legacy_pure_instruction_and_declared_skills(): void
    {
        $registry = new AgentSkillRegistry();
        $registry->register($this->makeLegacySkill('demo.legacy'));
        $registry->register($this->makePureSkill('demo.pure'));
        $registry->register($this->makeDeclaredSkill('demo.declared'));

        $byCode = [];
        foreach ($registry->toMetadataList() as $item) {
            $byCode[$item['code']] = $item;
        }

        // SK01: legacy không khai báo -> null & legacy_unmapped.
        $this->assertNull($byCode['demo.legacy']['dependencies']);
        $this->assertSame(SkillReadinessResultDto::MAPPING_LEGACY_UNMAPPED, $byCode['demo.legacy']['mapping_mode']);

        // SK03: thuần hướng dẫn -> cấu trúc rỗng & pure_instruction.
        $this->assertSame(SkillDependencySetDto::empty()->toArray(), $byCode['demo.pure']['dependencies']);
        $this->assertSame(SkillReadinessResultDto::MAPPING_PURE_INSTRUCTION, $byCode['demo.pure']['mapping_mode']);

        // Khai báo đầy đủ -> declared.
        $this->assertSame(SkillReadinessResultDto::MAPPING_DECLARED, $byCode['demo.declared']['mapping_mode']);
        $this->assertSame(['studio.query_data'], $byCode['demo.declared']['dependencies']['tools']['required']);
        $this->assertSame([['resource' => 'order', 'operation' => 'count', 'required' => true]], $byCode['demo.declared']['dependencies']['resources']);
    }

    public function test_skill_registry_is_idempotent_for_same_class_and_rejects_collision(): void
    {
        $registry = new AgentSkillRegistry();
        $first = $this->makeLegacySkill('demo.dup');
        $same = $this->makeLegacySkill('demo.dup');

        $registry->register($first);
        $registry->register($same);
        $this->assertCount(1, $registry->all());

        $otherClass = $this->makePureSkill('demo.dup');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Xung đột mã StudioSkill 'demo.dup'");
        $registry->register($otherClass);
    }

    public function test_valid_skill_dependencies_rule_enforces_schema(): void
    {
        $rule = new ValidSkillDependenciesRule();

        // Hợp lệ: null, [], và cấu trúc đầy đủ.
        $this->assertTrue(Validator::make(['dependencies_json' => null], ['dependencies_json' => [$rule]])->passes());
        $this->assertTrue(Validator::make(['dependencies_json' => []], ['dependencies_json' => [$rule]])->passes());
        $this->assertTrue(Validator::make([
            'dependencies_json' => [
                'tools' => [
                    'required'    => ['studio.aggregate_data'],
                    'optional'    => ['studio.query_data'],
                    'conditional' => [['tool' => 'media.generate_image', 'when' => 'auto_generate_image_enabled']],
                ],
                'resources' => [
                    ['resource' => 'order', 'operation' => 'count', 'required' => true],
                ],
                'knowledge_domains' => ['chung_toan_shop'],
                'skills'            => ['writing_style.vietnamese_voice_craft'],
            ],
        ], ['dependencies_json' => [$rule]])->passes());

        // Không hợp lệ: khóa lạ, operation sai, required sai kiểu, mã có path traversal.
        $this->assertTrue(Validator::make(['dependencies_json' => ['unknown' => []]], ['dependencies_json' => [$rule]])->fails());
        $this->assertTrue(Validator::make(['dependencies_json' => ['tools' => ['invalid_group' => []]]], ['dependencies_json' => [$rule]])->fails());
        $this->assertTrue(Validator::make(['dependencies_json' => ['resources' => [['resource' => 'order', 'operation' => 'delete']]]], ['dependencies_json' => [$rule]])->fails());
        $this->assertTrue(Validator::make(['dependencies_json' => ['resources' => [['resource' => 'order', 'operation' => 'count', 'required' => 'yes']]]], ['dependencies_json' => [$rule]])->fails());
        $this->assertTrue(Validator::make(['dependencies_json' => ['tools' => ['required' => ['../hack']]]], ['dependencies_json' => [$rule]])->fails());
    }

    public function test_sync_service_persists_dependencies_and_preserves_admin_customization(): void
    {
        $registry = new AgentSkillRegistry();
        $declared = $this->makeDeclaredSkill('demo.sync_dep');
        $registry->register($declared);

        $sync = new AgentSkillSyncService($registry);
        $record = $sync->syncOne($declared, false);

        $this->assertSame(SkillReadinessResultDto::MAPPING_DECLARED, $record->mappingMode());
        $this->assertSame(['studio.query_data'], $record->dependencySet()?->requiredTools);

        // Admin chỉnh tùy biến trên UI.
        $customDeps = SkillDependencySetDto::empty()->toArray();
        $record->update(['dependencies_json' => $customDeps]);

        // Sync bình thường (overwrite=false) KHÔNG ghi đè bản Admin.
        $sync->syncOne($declared, false);
        $this->assertSame(SkillReadinessResultDto::MAPPING_PURE_INSTRUCTION, $record->fresh()->mappingMode());

        // Restore (overwrite=true) khôi phục lại khai báo gốc & tăng version.
        $restored = $sync->syncOne($declared, true);
        $this->assertSame(SkillReadinessResultDto::MAPPING_DECLARED, $restored->mappingMode());
        $this->assertSame(2, $restored->version);
    }

    public function test_skill_http_api_stores_validates_and_exposes_mapping_mode(): void
    {
        $admin = User::query()->create([
            'name'     => 'Skill Admin',
            'email'    => 'skill_s1_' . uniqid() . '@makerting.local',
            'password' => Hash::make('secret12345'),
        ]);
        $admin->givePermissionTo(['agent.view', 'agent.create', 'agent.manage']);
        $headers = ['Authorization' => 'Bearer ' . $admin->createToken('test')->plainTextToken];

        // Tạo Skill thuần hướng dẫn.
        $res = $this->postJson('/api/v1/admin/ai-agent-studio/skills', [
            'code'              => 'custom.pure_guide',
            'name'              => 'Pure Guide Skill',
            'module_scope'      => 'general',
            'description'       => 'Chỉ hướng dẫn không cần Tool.',
            'instructions'      => '# Guide',
            'dependencies_json' => SkillDependencySetDto::empty()->toArray(),
        ], $headers)->assertCreated();

        $skillId = $res->json('data.id');
        $this->assertSame(SkillReadinessResultDto::MAPPING_PURE_INSTRUCTION, $res->json('data.mapping_mode'));

        // Cập nhật dependencies hợp lệ -> chuyển sang declared.
        $this->putJson("/api/v1/admin/ai-agent-studio/skills/{$skillId}", [
            'dependencies_json' => [
                'tools'     => ['required' => ['studio.aggregate_data']],
                'resources' => [['resource' => 'order', 'operation' => 'count', 'required' => true]],
            ],
        ], $headers)
            ->assertOk()
            ->assertJsonPath('data.mapping_mode', SkillReadinessResultDto::MAPPING_DECLARED);

        // Truyền operation sai -> 422.
        $this->putJson("/api/v1/admin/ai-agent-studio/skills/{$skillId}", [
            'dependencies_json' => [
                'resources' => [['resource' => 'order', 'operation' => 'drop']],
            ],
        ], $headers)->assertStatus(422);

        $this->assertSame(1, AiAgentSkill::query()->whereKey($skillId)->count());
    }

    private function makeLegacySkill(string $code): StudioSkillContract
    {
        return new class($code) implements StudioSkillContract
        {
            public function __construct(private readonly string $skillCode) {}

            public function code(): string { return $this->skillCode; }
            public function module(): string { return 'demo'; }
            public function name(): string { return 'Legacy Skill'; }
            public function description(): string { return 'Legacy skill without dependencies.'; }
            public function instructions(): string { return '# Legacy'; }
            public function files(): array { return []; }
        };
    }

    private function makePureSkill(string $code): StudioSkillContract
    {
        return new class($code) implements StudioSkillContract, HasSkillDependenciesContract
        {
            public function __construct(private readonly string $skillCode) {}

            public function code(): string { return $this->skillCode; }
            public function module(): string { return 'demo'; }
            public function name(): string { return 'Pure Instruction Skill'; }
            public function description(): string { return 'Skill thuần hướng dẫn.'; }
            public function instructions(): string { return '# Pure'; }
            public function files(): array { return []; }
            public function dependencies(): SkillDependencySetDto { return SkillDependencySetDto::empty(); }
        };
    }

    private function makeDeclaredSkill(string $code): StudioSkillContract
    {
        return new class($code) implements StudioSkillContract, HasSkillDependenciesContract
        {
            public function __construct(private readonly string $skillCode) {}

            public function code(): string { return $this->skillCode; }
            public function module(): string { return 'demo'; }
            public function name(): string { return 'Declared Skill'; }
            public function description(): string { return 'Skill có phụ thuộc rõ ràng.'; }
            public function instructions(): string { return '# Declared'; }
            public function files(): array { return []; }

            public function dependencies(): SkillDependencySetDto
            {
                return new SkillDependencySetDto(
                    requiredTools: ['studio.query_data'],
                    optionalTools: ['studio.search_knowledge'],
                    conditionalTools: [['tool' => 'media.generate_image', 'when' => 'auto_generate_image_enabled']],
                    resources: [['resource' => 'order', 'operation' => 'count', 'required' => true]],
                );
            }
        };
    }
}
