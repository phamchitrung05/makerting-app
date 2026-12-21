<?php

namespace Modules\AiAgentStudio\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Contracts\Tool;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentSkill;
use Modules\AiAgentStudio\Registries\AgentSkillRegistry;
use Modules\AiAgentStudio\Registries\AgentToolRegistry;
use Modules\AiAgentStudio\Registries\QueryableEntityRegistry;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\AiAgentStudio\Services\Skills\SkillDependencyValidator;
use Modules\AiAgentStudio\Services\Skills\SkillImpactAnalyzer;
use Modules\AiAgentStudio\Services\Skills\SkillReadinessResolver;
use Modules\AiAgentStudio\Services\Skills\SkillRuntimeLoader;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\QueryableEntityContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\Contracts\SupportsTypedFiltersContract;
use Modules\Core\DTOs\QueryEntityRequestDto;
use Modules\Core\DTOs\SkillDependencySetDto;
use Modules\Core\DTOs\SkillReadinessResultDto;
use Modules\Core\DTOs\TypedQueryPlanDto;
use Modules\Identity\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử Task S2 — `SkillDependencyValidator`,
 * `SkillReadinessResolver`, `SkillImpactAnalyzer`, hook runtime
 * `warn/enforce` trong `AgentStudioRunner` và 3 API S2
 * (`SK01`, `SK03`, `SK04`, `SK05`, `SK06`, `SK07`, `SK13`, `SK20`).
 * =====================================================================
 */
class SkillReadinessAndImpactTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['agent.view', 'order.view', 'secret.tool.exec'] as $perm) {
            Permission::findOrCreate($perm, 'admin');
        }
    }

    public function test_readiness_covers_legacy_pure_disabled_blocked_degraded_and_conditional_branches(): void
    {
        [$toolRegistry, $entityRegistry, $skillRegistry, $resolver] = $this->makeIsolatedStack();

        // SK01: legacy (dependencies_json = null) -> ready & legacy_unmapped.
        AiAgentSkill::create([
            'code'              => 'demo.legacy',
            'name'              => 'Legacy',
            'module_scope'      => 'general',
            'description'       => 'Legacy skill',
            'instructions'      => '# Legacy',
            'dependencies_json' => null,
            'is_active'         => true,
        ]);

        // SK03: pure instruction (empty structure) -> ready & pure_instruction.
        AiAgentSkill::create([
            'code'              => 'demo.pure',
            'name'              => 'Pure',
            'module_scope'      => 'general',
            'description'       => 'Pure skill',
            'instructions'      => '# Pure',
            'dependencies_json' => SkillDependencySetDto::empty()->toArray(),
            'is_active'         => true,
        ]);

        // Skill tắt -> disabled.
        AiAgentSkill::create([
            'code'              => 'demo.off',
            'name'              => 'Disabled',
            'module_scope'      => 'general',
            'description'       => 'Off skill',
            'instructions'      => '# Off',
            'dependencies_json' => SkillDependencySetDto::empty()->toArray(),
            'is_active'         => false,
        ]);

        // SK04 + SK05 + SK06 + SK07: Skill khai báo đầy đủ.
        AiAgentSkill::create([
            'code'              => 'demo.sales',
            'name'              => 'Sales',
            'module_scope'      => 'omni_inbox',
            'description'       => 'Sales skill',
            'instructions'      => '# Sales',
            'dependencies_json' => [
                'tools' => [
                    'required'    => ['demo.required_tool'],
                    'optional'    => ['demo.optional_tool'],
                    'conditional' => [['tool' => 'demo.image_tool', 'when' => 'auto_generate_image_enabled']],
                ],
                'resources' => [
                    ['resource' => 'order', 'operation' => 'count', 'required' => true],
                    ['resource' => 'note', 'operation' => 'query', 'required' => false],
                ],
            ],
            'is_active' => true,
        ]);

        $agent = AiAgent::create([
            'code'                        => 'agent.test_a',
            'name'                        => 'Agent Test A',
            'module_scope'                => 'general',
            'system_prompt'               => 'You are helpful.',
            'enabled_tools_json'          => [],
            'enabled_skills_json'         => ['demo.legacy', 'demo.pure', 'demo.off', 'demo.sales'],
            'allowed_query_entities_json' => [],
            'is_active'                   => true,
        ]);

        // SK01 / SK03 / disabled.
        $legacy = $resolver->resolveForCode($agent, 'demo.legacy');
        $this->assertSame(SkillReadinessResultDto::STATUS_READY, $legacy->status);
        $this->assertSame(SkillReadinessResultDto::MAPPING_LEGACY_UNMAPPED, $legacy->mappingMode);

        $pure = $resolver->resolveForCode($agent, 'demo.pure');
        $this->assertSame(SkillReadinessResultDto::STATUS_READY, $pure->status);
        $this->assertSame(SkillReadinessResultDto::MAPPING_PURE_INSTRUCTION, $pure->mappingMode);

        $off = $resolver->resolveForCode($agent, 'demo.off');
        $this->assertSame(SkillReadinessResultDto::STATUS_DISABLED, $off->status);
        $this->assertFalse($off->executable);

        // SK04: thiếu required tool + required resource -> blocked.
        $blocked = $resolver->resolveForCode($agent, 'demo.sales');
        $this->assertSame(SkillReadinessResultDto::STATUS_BLOCKED, $blocked->status);
        $this->assertFalse($blocked->executable);
        $this->assertSame(['demo.required_tool'], $blocked->missingRequiredTools);
        $this->assertCount(2, $blocked->missingResources);

        // SK05 + SK06: đủ required tool + required resource, thiếu optional & conditional -> degraded.
        $agent->update([
            'enabled_tools_json'          => ['demo.required_tool'],
            'allowed_query_entities_json' => ['order'],
        ]);
        $degraded = $resolver->resolveForCode($agent->fresh(), 'demo.sales');
        $this->assertSame(SkillReadinessResultDto::STATUS_DEGRADED, $degraded->status);
        $this->assertTrue($degraded->executable);
        $this->assertSame(['demo.optional_tool'], $degraded->missingOptionalTools);
        $this->assertCount(1, $degraded->blockedBranches);
        $this->assertSame('auto_generate_image_enabled', $degraded->blockedBranches[0]['when']);

        // SK06 runtime: khi điều kiện tắt tường minh & đủ optional/resource -> ready.
        $agent->update([
            'enabled_tools_json'          => ['demo.required_tool', 'demo.optional_tool'],
            'allowed_query_entities_json' => ['order', 'note'],
        ]);
        $readyWithoutImage = $resolver->resolveForCode(
            $agent->fresh(),
            'demo.sales',
            new AgentExecutionContext(variables: ['auto_generate_image_enabled' => false]),
        );
        $this->assertSame(SkillReadinessResultDto::STATUS_READY, $readyWithoutImage->status);
        $this->assertSame([], $readyWithoutImage->blockedBranches);

        // Quyền Spatie của user: Agent có đủ tool nhưng user thiếu quyền 'secret.tool.exec' -> blocked.
        $lowUser = User::query()->create([
            'name'     => 'Low User',
            'email'    => 'low_' . uniqid() . '@makerting.local',
            'password' => Hash::make('secret12345'),
        ]);
        $lowUser->givePermissionTo('agent.view');

        $denied = $resolver->resolveForCode(
            $agent->fresh(),
            'demo.sales',
            new AgentExecutionContext(userId: $lowUser->id, variables: ['auto_generate_image_enabled' => false]),
        );
        $this->assertSame(SkillReadinessResultDto::STATUS_BLOCKED, $denied->status);
        $this->assertSame(['demo.required_tool'], $denied->missingRequiredTools);

        // Cấp đủ quyền cho user -> ready.
        $lowUser->givePermissionTo(['secret.tool.exec', 'order.view']);
        $resolver->flushUserCache();
        $allowed = $resolver->resolveForCode(
            $agent->fresh(),
            'demo.sales',
            new AgentExecutionContext(userId: $lowUser->id, variables: ['auto_generate_image_enabled' => false]),
        );
        $this->assertSame(SkillReadinessResultDto::STATUS_READY, $allowed->status);

        $this->assertNotNull($toolRegistry);
        $this->assertNotNull($entityRegistry);
        $this->assertNotNull($skillRegistry);
    }

    public function test_validator_detects_unknown_refs_bad_condition_unsupported_op_and_skill_cycles(): void
    {
        [, , , $resolver, $validator] = $this->makeIsolatedStack();

        // Unknown tool, unknown when, unsupported resource operation ('note' only supports 'query').
        $invalid = $validator->validatePayload([
            'tools' => [
                'required'    => ['ghost.tool'],
                'conditional' => [['tool' => 'demo.image_tool', 'when' => 'unsafe_eval_expr']],
            ],
            'resources' => [
                ['resource' => 'note', 'operation' => 'sum', 'required' => true],
            ],
        ], 'demo.check');

        $this->assertFalse($invalid['valid']);
        $errorCodes = array_column($invalid['errors'], 'code');
        $this->assertContains('unknown_tool', $errorCodes);
        $this->assertContains('unknown_condition', $errorCodes);
        $this->assertContains('unsupported_operation', $errorCodes);

        // SK13: Vòng lặp Skill A -> B -> A.
        AiAgentSkill::create([
            'code'              => 'cycle.a',
            'name'              => 'Cycle A',
            'module_scope'      => 'general',
            'description'       => 'A',
            'instructions'      => '# A',
            'dependencies_json' => ['skills' => ['cycle.b']],
            'is_active'         => true,
        ]);
        AiAgentSkill::create([
            'code'              => 'cycle.b',
            'name'              => 'Cycle B',
            'module_scope'      => 'general',
            'description'       => 'B',
            'instructions'      => '# B',
            'dependencies_json' => ['skills' => ['cycle.a']],
            'is_active'         => true,
        ]);

        $cycleCheck = $validator->validatePayload([
            'skills' => ['cycle.b'],
        ], 'cycle.a');
        $this->assertFalse($cycleCheck['valid']);
        $this->assertSame(['cycle.a', 'cycle.b', 'cycle.a'], $cycleCheck['cycle']);

        $agent = AiAgent::create([
            'code'                => 'agent.cycle',
            'name'                => 'Agent Cycle',
            'module_scope'        => 'general',
            'system_prompt'       => 'Cycle',
            'enabled_skills_json' => ['cycle.a'],
            'is_active'           => true,
        ]);
        $readiness = $resolver->resolveForCode($agent, 'cycle.a');
        $this->assertSame(SkillReadinessResultDto::STATUS_INCOMPATIBLE, $readiness->status);
    }

    public function test_impact_analyzer_simulates_tool_resource_and_skill_changes_without_mutating_db(): void
    {
        [, , , $resolver] = $this->makeIsolatedStack();
        $analyzer = new SkillImpactAnalyzer($resolver);

        AiAgentSkill::create([
            'code'              => 'shared.sales',
            'name'              => 'Shared Sales',
            'module_scope'      => 'omni_inbox',
            'description'       => 'Shared',
            'instructions'      => '# Shared',
            'dependencies_json' => [
                'tools'     => ['required' => ['demo.required_tool'], 'optional' => ['demo.optional_tool']],
                'resources' => [['resource' => 'order', 'operation' => 'count', 'required' => true]],
            ],
            'is_active' => true,
        ]);

        $agent1 = AiAgent::create([
            'code'                        => 'agent.one',
            'name'                        => 'Agent One',
            'module_scope'                => 'general',
            'system_prompt'               => 'One',
            'enabled_tools_json'          => ['demo.required_tool', 'demo.optional_tool'],
            'enabled_skills_json'         => ['shared.sales'],
            'allowed_query_entities_json' => ['order'],
            'is_active'                   => true,
        ]);

        $agent2 = AiAgent::create([
            'code'                        => 'agent.two',
            'name'                        => 'Agent Two',
            'module_scope'                => 'general',
            'system_prompt'               => 'Two',
            'enabled_tools_json'          => ['demo.required_tool'],
            'enabled_skills_json'         => ['shared.sales'],
            'allowed_query_entities_json' => ['order'],
            'is_active'                   => true,
        ]);

        // Gỡ Tool required -> cả 2 Agent đều chuyển sang blocked (breaking).
        $toolImpact = $analyzer->analyze(toolKeysRemoved: ['demo.required_tool']);
        $this->assertTrue($toolImpact['has_breaking_impact']);
        $this->assertSame(2, $toolImpact['summary']['affected_agents_count']);
        $this->assertSame(2, $toolImpact['summary']['became_blocked']);

        // Gỡ Tool optional -> chỉ agent1 chuyển ready -> degraded (warning, không breaking).
        $optImpact = $analyzer->analyze(toolKeysRemoved: ['demo.optional_tool']);
        $this->assertFalse($optImpact['has_breaking_impact']);
        $this->assertSame(1, $optImpact['summary']['became_degraded']);
        $this->assertSame('agent.one', $optImpact['impacts'][0]['agent_code']);

        // Tắt Skill dùng chung -> cả 2 Agent đều bị disabled.
        $skillImpact = $analyzer->analyze(skillCodeDisabled: 'shared.sales');
        $this->assertTrue($skillImpact['has_breaking_impact']);
        $this->assertSame(2, $skillImpact['summary']['became_disabled']);

        // DB hoàn toàn không bị thay đổi.
        $this->assertSame(['demo.required_tool', 'demo.optional_tool'], $agent1->fresh()->enabledTools());
        $this->assertTrue(AiAgentSkill::query()->where('code', 'shared.sales')->value('is_active'));
        $this->assertNotNull($agent2->id);
    }

    public function test_runner_hook_respects_warn_enforce_and_max_skills_per_run(): void
    {
        [$toolRegistry, , $skillRegistry, $resolver] = $this->makeIsolatedStack();

        AiAgentSkill::create([
            'code'              => 'run.blocked',
            'name'              => 'Blocked',
            'module_scope'      => 'general',
            'description'       => 'Blocked skill',
            'instructions'      => '# Blocked',
            'dependencies_json' => ['tools' => ['required' => ['demo.required_tool']]],
            'is_active'         => true,
        ]);
        AiAgentSkill::create([
            'code'              => 'run.degraded',
            'name'              => 'Degraded',
            'module_scope'      => 'general',
            'description'       => 'Degraded skill',
            'instructions'      => '# Degraded',
            'dependencies_json' => ['tools' => ['optional' => ['demo.optional_tool']]],
            'is_active'         => true,
        ]);
        AiAgentSkill::create([
            'code'              => 'run.ready',
            'name'              => 'Ready',
            'module_scope'      => 'general',
            'description'       => 'Ready skill',
            'instructions'      => '# Ready',
            'dependencies_json' => SkillDependencySetDto::empty()->toArray(),
            'is_active'         => true,
        ]);

        $agent = AiAgent::create([
            'code'                => 'agent.runner_s2',
            'name'                => 'Runner S2',
            'module_scope'        => 'general',
            'system_prompt'       => 'Test',
            'enabled_tools_json'  => [],
            'enabled_skills_json' => ['run.blocked', 'run.degraded', 'run.ready'],
            'is_active'           => true,
        ]);

        $dbSkills = AiAgentSkill::query()->whereIn('code', $agent->enabledSkills())->get()->keyBy('code');
        $loader = new SkillRuntimeLoader($resolver, $skillRegistry);

        // Mode 'warn': giữ nguyên cả 3 Skill và ghi log warning.
        Log::spy();
        config()->set('aiagentstudio.skills.enforcement_mode', 'warn');
        config()->set('aiagentstudio.skills.max_skills_per_run', 5);
        $warnSkills = $loader->loadForRun($agent, $agent->enabledSkills(), $dbSkills);
        $this->assertSame(['run.blocked', 'run.degraded', 'run.ready'], array_map(static fn ($s) => $s->name, $warnSkills));
        Log::shouldHaveReceived('warning')->atLeast()->once();

        // Mode 'enforce': bỏ Skill blocked, giữ degraded & ready.
        config()->set('aiagentstudio.skills.enforcement_mode', 'enforce');
        $enforceSkills = $loader->loadForRun($agent, $agent->enabledSkills(), $dbSkills);
        $this->assertSame(['run.degraded', 'run.ready'], array_map(static fn ($s) => $s->name, $enforceSkills));

        // Giới hạn max_skills_per_run = 1 -> chỉ nạp 1 Skill.
        config()->set('aiagentstudio.skills.max_skills_per_run', 1);
        $limitedSkills = $loader->loadForRun($agent, $agent->enabledSkills(), $dbSkills);
        $this->assertSame(['run.degraded'], array_map(static fn ($s) => $s->name, $limitedSkills));

        // Đảm bảo container resolve AgentStudioRunner thành công với SkillReadinessResolver.
        $runner = app(AgentStudioRunner::class);
        $this->assertInstanceOf(AgentStudioRunner::class, $runner);
        $this->assertNotNull($toolRegistry);
        $this->assertNotNull($skillRegistry);
    }

    public function test_s2_http_endpoints_enforce_permissions_and_return_readiness_validation_impact(): void
    {
        $this->postJson('/api/v1/admin/ai-agent-studio/skills/validate', ['dependencies_json' => null])->assertUnauthorized();
        $this->postJson('/api/v1/admin/ai-agent-studio/skills/impact', [])->assertUnauthorized();

        $noPerm = User::query()->create([
            'name'     => 'No Perm',
            'email'    => 'noperm_' . uniqid() . '@makerting.local',
            'password' => Hash::make('secret12345'),
        ]);
        $noPermHeaders = ['Authorization' => 'Bearer ' . $noPerm->createToken('test')->plainTextToken];
        $this->postJson('/api/v1/admin/ai-agent-studio/skills/validate', ['dependencies_json' => null], $noPermHeaders)->assertForbidden();

        app('auth')->forgetGuards();

        $viewer = User::query()->create([
            'name'     => 'Skill Viewer',
            'email'    => 'viewer_' . uniqid() . '@makerting.local',
            'password' => Hash::make('secret12345'),
        ]);
        $viewer->givePermissionTo('agent.view');
        $headers = ['Authorization' => 'Bearer ' . $viewer->createToken('test')->plainTextToken];

        // Dùng Tool/Resource thật trong app container: studio.query_data, studio.aggregate_data, order.
        AiAgentSkill::create([
            'code'              => 'api.real_dep',
            'name'              => 'Real Dep',
            'module_scope'      => 'general',
            'description'       => 'Test real refs',
            'instructions'      => '# Test',
            'dependencies_json' => [
                'tools'     => ['required' => ['studio.aggregate_data'], 'optional' => ['studio.query_data']],
                'resources' => [['resource' => 'order', 'operation' => 'count', 'required' => true]],
            ],
            'is_active' => true,
        ]);

        $agent = AiAgent::create([
            'code'                        => 'agent.api_s2',
            'name'                        => 'Agent API S2',
            'module_scope'                => 'general',
            'system_prompt'               => 'API test',
            'enabled_tools_json'          => ['studio.aggregate_data'],
            'enabled_skills_json'         => ['api.real_dep'],
            'allowed_query_entities_json' => ['order'],
            'is_active'                   => true,
        ]);

        // 1. Validate hợp lệ với Tool/Resource thật.
        $this->postJson('/api/v1/admin/ai-agent-studio/skills/validate', [
            'code'              => 'api.draft',
            'dependencies_json' => [
                'tools'     => ['required' => ['studio.aggregate_data']],
                'resources' => [['resource' => 'order', 'operation' => 'count', 'required' => true]],
            ],
        ], $headers)
            ->assertOk()
            ->assertJsonPath('data.valid', true);

        // 2. Validate báo lỗi Tool không tồn tại.
        $this->postJson('/api/v1/admin/ai-agent-studio/skills/validate', [
            'code'              => 'api.bad',
            'dependencies_json' => [
                'tools' => ['required' => ['not_existing.tool']],
            ],
        ], $headers)
            ->assertOk()
            ->assertJsonPath('data.valid', false)
            ->assertJsonPath('data.errors.0.code', 'unknown_tool');

        // 3. GET readiness cho Agent (thiếu studio.query_data optional -> degraded).
        $this->getJson("/api/v1/admin/ai-agent-studio/agents/{$agent->id}/skills/readiness", $headers)
            ->assertOk()
            ->assertJsonPath('data.summary.degraded', 1)
            ->assertJsonPath('data.items.0.skill', 'api.real_dep')
            ->assertJsonPath('data.items.0.status', 'degraded')
            ->assertJsonPath('data.items.0.missing_optional_tools.0', 'studio.query_data');

        // 4. POST impact khi gỡ studio.aggregate_data -> breaking.
        $this->postJson('/api/v1/admin/ai-agent-studio/skills/impact', [
            'tool_keys_removed' => ['studio.aggregate_data'],
        ], $headers)
            ->assertOk()
            ->assertJsonPath('data.has_breaking_impact', true)
            ->assertJsonPath('data.summary.became_blocked', 1)
            ->assertJsonPath('data.impacts.0.before_status', 'degraded')
            ->assertJsonPath('data.impacts.0.after_status', 'blocked');
    }

    /**
     * @return array{0: AgentToolRegistry, 1: QueryableEntityRegistry, 2: AgentSkillRegistry, 3: SkillReadinessResolver, 4: SkillDependencyValidator}
     */
    private function makeIsolatedStack(): array
    {
        $tools = new AgentToolRegistry();
        $tools->register($this->makeTool('demo.required_tool', 'secret.tool.exec'));
        $tools->register($this->makeTool('demo.optional_tool', null));
        $tools->register($this->makeTool('demo.image_tool', null));

        $entities = new QueryableEntityRegistry();
        $entities->register($this->makeTypedEntity('order', 'order.view', ['query', 'count', 'sum']));
        $entities->register($this->makeLegacyEntity('note', null));

        $skills = new AgentSkillRegistry();
        $validator = new SkillDependencyValidator($tools, $entities, $skills);
        $resolver = new SkillReadinessResolver($tools, $entities, $validator, $skills);

        return [$tools, $entities, $skills, $resolver, $validator];
    }

    private function makeTool(string $key, ?string $permission): StudioToolContract
    {
        return new class($key, $permission) implements StudioToolContract
        {
            public function __construct(private readonly string $toolKey, private readonly ?string $perm) {}

            public function key(): string { return $this->toolKey; }
            public function module(): string { return 'demo'; }
            public function label(): string { return $this->toolKey; }
            public function description(): string { return 'Test tool'; }
            public function requiredPermission(): ?string { return $this->perm; }
            public function toSdkTool(AgentExecutionContextContract $context): Tool
            {
                throw new \RuntimeException('Not invoked in S2 readiness tests.');
            }
        };
    }

    /**
     * @param  list<string>  $ops
     */
    private function makeTypedEntity(string $key, ?string $permission, array $ops): QueryableEntityContract
    {
        return new class($key, $permission, $ops) implements QueryableEntityContract, SupportsTypedFiltersContract
        {
            /** @param list<string> $ops */
            public function __construct(private readonly string $entityKey, private readonly ?string $perm, private readonly array $ops) {}

            public function entity(): string { return $this->entityKey; }
            public function module(): string { return 'demo'; }
            public function label(): string { return ucfirst($this->entityKey); }
            public function description(): string { return 'Typed test entity'; }
            public function requiredPermission(): ?string { return $this->perm; }
            public function allowedFields(): array { return ['id']; }
            public function defaultFields(): array { return ['id']; }
            public function allowedFilters(): array { return []; }
            public function allowedIncludes(): array { return []; }
            public function allowedSorts(): array { return ['id']; }
            public function executeQuery(QueryEntityRequestDto $request): array { return []; }
            public function fieldDefinitions(): array { return []; }
            public function supportedOperations(): array { return $this->ops; }
            public function maxPageSize(): ?int { return 50; }
            public function executeTypedQuery(TypedQueryPlanDto $plan): array { return []; }
        };
    }

    private function makeLegacyEntity(string $key, ?string $permission): QueryableEntityContract
    {
        return new class($key, $permission) implements QueryableEntityContract
        {
            public function __construct(private readonly string $entityKey, private readonly ?string $perm) {}

            public function entity(): string { return $this->entityKey; }
            public function module(): string { return 'demo'; }
            public function label(): string { return ucfirst($this->entityKey); }
            public function description(): string { return 'Legacy query-only test entity'; }
            public function requiredPermission(): ?string { return $this->perm; }
            public function allowedFields(): array { return ['id']; }
            public function defaultFields(): array { return ['id']; }
            public function allowedFilters(): array { return []; }
            public function allowedIncludes(): array { return []; }
            public function allowedSorts(): array { return ['id']; }
            public function executeQuery(QueryEntityRequestDto $request): array { return []; }
        };
    }
}
