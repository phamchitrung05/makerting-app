<?php

namespace Modules\AiAgentStudio\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentSkill;
use Modules\AiAgentStudio\Models\AiAgentSkillVersion;
use Modules\AiAgentStudio\Registries\AgentSkillRegistry;
use Modules\AiAgentStudio\Services\AgentSkillSyncService;
use Modules\AiAgentStudio\Services\Skills\SkillVersionService;
use Modules\Core\Contracts\HasSkillDependenciesContract;
use Modules\Core\Contracts\StudioSkillContract;
use Modules\Core\DTOs\SkillDependencySetDto;
use Modules\Identity\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử Task S4 — `ai_agent_skill_versions`,
 * `SkillVersionService`, API `/versions` + `/rollback/{version}`,
 * và đảm bảo rollback không thay đổi quyền Tool của Agent (`SK15`, `SK16`).
 * =====================================================================
 */
class SkillVersionsAndRollbackTest extends TestCase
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

    public function test_create_update_and_rollback_preserve_agent_tools_and_record_snapshots(): void
    {
        $admin = User::query()->create([
            'name'     => 'Version Admin',
            'email'    => 'ver_admin_' . uniqid() . '@makerting.local',
            'password' => Hash::make('secret12345'),
        ]);
        $admin->givePermissionTo(['agent.view', 'agent.create', 'agent.manage']);
        $headers = ['Authorization' => 'Bearer ' . $admin->createToken('test')->plainTextToken];

        // 1. Tạo Skill v1.
        $createRes = $this->postJson('/api/v1/admin/ai-agent-studio/skills', [
            'code'              => 'custom.versioned',
            'name'              => 'Versioned Skill v1',
            'module_scope'      => 'general',
            'description'       => 'Mô tả v1',
            'instructions'      => '# Instructions v1',
            'files_json'        => ['references/a.md' => 'Nội dung A v1'],
            'dependencies_json' => ['tools' => ['required' => ['studio.query_data']]],
        ], $headers)->assertCreated();

        $skillId = (int) $createRes->json('data.id');

        // Agent đang gắn Skill này kèm bộ Tool riêng (không được bị rollback làm đổi).
        $agent = AiAgent::create([
            'code'                => 'agent.ver_guard',
            'name'                => 'Version Guard Agent',
            'module_scope'        => 'general',
            'system_prompt'       => 'Guard',
            'enabled_tools_json'  => ['studio.query_data', 'studio.search_knowledge'],
            'enabled_skills_json' => ['custom.versioned'],
            'is_active'           => true,
        ]);

        // 2. Cập nhật lên v2.
        $this->putJson("/api/v1/admin/ai-agent-studio/skills/{$skillId}", [
            'name'              => 'Versioned Skill v2',
            'instructions'      => '# Instructions v2 (lỗi)',
            'files_json'        => ['references/a.md' => 'Nội dung A v2'],
            'dependencies_json' => SkillDependencySetDto::empty()->toArray(),
        ], $headers)->assertOk()->assertJsonPath('data.version', 2);

        // 3. Xem lịch sử phiên bản (mới nhất trước: v2, v1).
        $listRes = $this->getJson("/api/v1/admin/ai-agent-studio/skills/{$skillId}/versions", $headers)
            ->assertOk()
            ->assertJsonPath('data.current_version', 2);

        $this->assertCount(2, $listRes->json('data.items'));
        $this->assertSame(2, $listRes->json('data.items.0.version'));
        $this->assertSame(1, $listRes->json('data.items.1.version'));
        $this->assertSame('declared', $listRes->json('data.items.1.mapping_mode'));
        $this->assertSame(1, $listRes->json('data.items.1.files_count'));

        // 4. Rollback về v1 -> tạo v3 mang đúng nội dung v1, giữ nguyên quyền Tool Agent (SK15).
        $this->postJson("/api/v1/admin/ai-agent-studio/skills/{$skillId}/rollback/1", [], $headers)
            ->assertOk()
            ->assertJsonPath('data.version', 3)
            ->assertJsonPath('data.name', 'Versioned Skill v1')
            ->assertJsonPath('data.instructions', '# Instructions v1')
            ->assertJsonPath('data.files_json', ['references/a.md' => 'Nội dung A v1'])
            ->assertJsonPath('data.mapping_mode', 'declared');

        $this->assertSame(['studio.query_data', 'studio.search_knowledge'], $agent->fresh()->enabledTools());
        $this->assertSame(3, AiAgentSkillVersion::query()->where('skill_id', $skillId)->count());

        // 5. Rollback version không tồn tại -> 404.
        $this->postJson("/api/v1/admin/ai-agent-studio/skills/{$skillId}/rollback/99", [], $headers)
            ->assertNotFound();
    }

    public function test_sync_service_snapshots_on_create_and_restore_without_overwriting_admin_edits(): void
    {
        $registry = new AgentSkillRegistry();
        $skill = $this->makeSkill('demo.sync_ver');
        $registry->register($skill);

        $versionService = new SkillVersionService();
        $sync = new AgentSkillSyncService($registry, $versionService);

        $created = $sync->syncOne($skill, false);
        $this->assertSame(1, AiAgentSkillVersion::query()->where('skill_id', $created->id)->count());

        // Admin chỉnh sửa trên UI.
        $created->update(['instructions' => '# Custom by Admin', 'version' => 2]);

        // Sync bình thường (overwrite=false) giữ nguyên bản Admin (SK16).
        $afterKeep = $sync->syncOne($skill, false);
        $this->assertSame('# Custom by Admin', $afterKeep->instructions);

        // Restore (overwrite=true) tự lưu bản Admin v2 trước khi khôi phục mặc định thành v3.
        $restored = $sync->syncOne($skill, true);
        $this->assertSame(3, $restored->version);
        $this->assertSame('# Default', $restored->instructions);

        $versions = AiAgentSkillVersion::query()
            ->where('skill_id', $created->id)
            ->orderBy('version')
            ->pluck('instructions', 'version')
            ->all();

        $this->assertSame('# Default', $versions[1]);
        $this->assertSame('# Custom by Admin', $versions[2]);
        $this->assertSame('# Default', $versions[3]);
    }

    public function test_versions_endpoints_enforce_permissions(): void
    {
        $skill = AiAgentSkill::create([
            'code'         => 'perm.skill',
            'name'         => 'Perm Skill',
            'module_scope' => 'general',
            'description'  => 'Desc',
            'instructions' => '# Body',
            'version'      => 1,
        ]);

        $this->getJson("/api/v1/admin/ai-agent-studio/skills/{$skill->id}/versions")->assertUnauthorized();
        $this->postJson("/api/v1/admin/ai-agent-studio/skills/{$skill->id}/rollback/1")->assertUnauthorized();

        $viewer = User::query()->create([
            'name'     => 'Viewer',
            'email'    => 'ver_viewer_' . uniqid() . '@makerting.local',
            'password' => Hash::make('secret12345'),
        ]);
        $viewer->givePermissionTo('agent.view');
        $headers = ['Authorization' => 'Bearer ' . $viewer->createToken('test')->plainTextToken];

        $this->getJson("/api/v1/admin/ai-agent-studio/skills/{$skill->id}/versions", $headers)->assertOk();
        $this->postJson("/api/v1/admin/ai-agent-studio/skills/{$skill->id}/rollback/1", [], $headers)->assertForbidden();
    }

    private function makeSkill(string $code): StudioSkillContract
    {
        return new class($code) implements StudioSkillContract, HasSkillDependenciesContract
        {
            public function __construct(private readonly string $skillCode) {}

            public function code(): string { return $this->skillCode; }
            public function module(): string { return 'demo'; }
            public function name(): string { return 'Demo Sync Version'; }
            public function description(): string { return 'Demo desc'; }
            public function instructions(): string { return '# Default'; }
            public function files(): array { return []; }
            public function dependencies(): SkillDependencySetDto { return SkillDependencySetDto::empty(); }
        };
    }
}
