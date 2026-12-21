<?php

namespace Modules\AiAgentStudio\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\AiAgentStudio\Agents\DynamicStudioAgent;
use Modules\AiAgentStudio\Ai\Presets\CentralAssistantPreset;
use Modules\AiAgentStudio\Ai\Skills\CentralAssistantSkill;
use Modules\AiAgentStudio\Ai\Tools\DelegateToAgentTool;
use Modules\AiAgentStudio\Ai\Tools\ExecutiveSummaryTool;
use Modules\AiAgentStudio\Ai\Tools\QuerySystemDataTool;
use Modules\AiAgentStudio\Ai\Tools\SaveStudioKnowledgeTool;
use Modules\AiAgentStudio\Ai\Tools\SearchStudioKnowledgeTool;
use Modules\AiAgentStudio\Ai\Tools\SystemHealthCheckTool;
use Modules\AiAgentStudio\Contracts\StudioKnowledgeRepositoryContract;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\Enums\KnowledgeDomain;
use Modules\AiAgentStudio\Enums\KnowledgeSourceType;
use Modules\AiAgentStudio\Enums\KnowledgeType;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentExecution;
use Modules\AiAgentStudio\Models\AiAgentKnowledgeItem;
use Modules\AiAgentStudio\Models\AiAgentSkill;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\AiAgentStudio\Services\AgentPresetSyncService;
use Modules\AiAgentStudio\Services\AgentSkillSyncService;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\Services\CredentialVault;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Models\AiProvider;
use Modules\Identity\Models\User;
use Modules\WritingStyle\Enums\WritingContentType;
use Modules\WritingStyle\Enums\WritingProfileStatus;
use Modules\WritingStyle\Models\WritingProfile;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử Task 3 Center Agent — `CentralAssistantPreset`
 * và `CentralAssistantSkill` trong `Modules/AiAgentStudio`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - setUp(): Khởi tạo bộ quyền Spatie cho guard `admin`.
 * - makeOwner(array $perms): Tạo User chủ shop giả lập kèm quyền yêu cầu.
 * - test_central_assistant_preset_and_skill_sync_cleanly_with_full_management_rights(): Kiểm tra đồng bộ preset/skill, domain tri thức, entity query, tool và tách biệt khỏi dropdown OmniInbox.
 * - test_center_agent_loads_internal_rules_and_runs_end_to_end(): Kiểm tra nạp luật `noi_bo_quan_ly`, danh sách entity quản trị và chạy `AgentStudioRunner::runSync()`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - Input: Registry Preset/Skill, tri thức nội bộ giả lập và Fake LLM response.
 * - Output: PHPUnit assertions xác nhận cấu hình Center Agent và luồng thực thi đầu cuối.
 * =====================================================================
 */
class CentralAssistantPresetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'agent.view',
            'agent.manage',
            'agent.execute',
            'order.view',
            'order.manage',
            'omni_inbox.view',
            'task-center.view',
            'customer.view',
        ] as $perm) {
            Permission::findOrCreate($perm, 'admin');
        }
    }

    protected function makeOwner(array $perms = ['agent.view', 'agent.manage', 'agent.execute']): User
    {
        $user = User::query()->create([
            'name'      => 'Shop Owner Center Test',
            'email'     => 'owner-center-' . uniqid() . '@example.com',
            'password'  => Hash::make('secret123'),
            'is_active' => true,
        ]);

        if ($perms !== []) {
            $user->givePermissionTo($perms);
        }

        return $user;
    }

    public function test_central_assistant_preset_and_skill_sync_cleanly_with_full_management_rights(): void
    {
        /** @var AgentSkillRegistryContract $skillRegistry */
        $skillRegistry = app(AgentSkillRegistryContract::class);
        $this->assertTrue($skillRegistry->has(CentralAssistantSkill::CODE));

        /** @var AgentPresetRegistry $presetRegistry */
        $presetRegistry = app(AgentPresetRegistry::class);
        $preset = $presetRegistry->get(CentralAssistantPreset::CODE);
        $this->assertInstanceOf(CentralAssistantPreset::class, $preset);

        app(AgentSkillSyncService::class)->syncAll();
        app(AgentPresetSyncService::class)->syncAll();

        $skill = AiAgentSkill::query()->where('code', CentralAssistantSkill::CODE)->first();
        $this->assertNotNull($skill);
        $this->assertTrue((bool) $skill->is_system);
        $this->assertTrue((bool) $skill->is_active);
        $this->assertSame(AiAgent::SCOPE_GENERAL, $skill->module_scope);

        $agent = AiAgent::query()->where('code', CentralAssistantPreset::CODE)->first();
        $this->assertNotNull($agent);
        $this->assertTrue((bool) $agent->is_system);
        $this->assertTrue((bool) $agent->is_active);
        $this->assertSame(AiAgent::SCOPE_GENERAL, $agent->module_scope);
        $this->assertNull($agent->output_schema_json);

        $this->assertSame(KnowledgeDomain::values(), $agent->allowedKnowledgeDomains());
        $this->assertContains('noi_bo_quan_ly', $agent->allowedKnowledgeDomains());
        $this->assertContains('inbox_conversation', $agent->allowedQueryEntities());
        $this->assertContains('order_management', $agent->allowedQueryEntities());
        $this->assertContains('task_run', $agent->allowedQueryEntities());

        $this->assertSame([
            ExecutiveSummaryTool::KEY,
            QuerySystemDataTool::KEY,
            \Modules\AiAgentStudio\Ai\Tools\AggregateDataTool::KEY,
            \Modules\AiAgentStudio\Ai\Tools\ListResourcesTool::KEY,
            \Modules\AiAgentStudio\Ai\Tools\DescribeResourceTool::KEY,
            SearchStudioKnowledgeTool::KEY,
            SaveStudioKnowledgeTool::KEY,
            SystemHealthCheckTool::KEY,
            DelegateToAgentTool::KEY,
            'omni_inbox.search_messages',
            'omni_inbox.archive_message_media',
        ], $agent->enabledTools());
        $this->assertSame([
            CentralAssistantSkill::CODE,
            'writing_style.vietnamese_voice_craft',
        ], $agent->enabledSkills());
        $this->assertSame(
            ['references/zalo-report-examples.md'],
            array_keys($skill->files_json ?? [])
        );

        // Không lọt sang dropdown chọn nhân viên tư vấn của OmniInbox (`scope = omni_inbox`).
        $owner = $this->makeOwner();
        $omniOptions = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/admin/omni-inbox/options')
            ->assertOk();
        $omniCodes = collect($omniOptions->json('data.ai_agents'))->pluck('code')->all();
        $this->assertNotContains(CentralAssistantPreset::CODE, $omniCodes);
    }

    public function test_center_agent_loads_internal_rules_and_runs_end_to_end(): void
    {
        $owner = $this->makeOwner([
            'agent.view',
            'agent.manage',
            'agent.execute',
            'order.view',
            'order.manage',
            'omni_inbox.view',
            'task-center.view',
            'customer.view',
        ]);

        app(AgentSkillSyncService::class)->syncAll();
        app(AgentPresetSyncService::class)->syncAll();

        $agent = AiAgent::query()->where('code', CentralAssistantPreset::CODE)->firstOrFail();

        // Tạo luật nội bộ mật thuộc domain `noi_bo_quan_ly`.
        AiAgentKnowledgeItem::query()->create([
            'knowledge_domain'  => KnowledgeDomain::NoiBoQuanLy->value,
            'knowledge_type'    => KnowledgeType::Rule->value,
            'source_type'       => KnowledgeSourceType::OwnerTraining->value,
            'title_or_question' => 'Thói quen báo cáo sáng của Chủ shop',
            'content_or_answer' => 'Luôn ưu tiên liệt kê đơn hàng trễ hẹn giao trước tiên trong báo cáo.',
            'is_approved'       => true,
        ]);

        $sdkAgent = new DynamicStudioAgent(
            $agent,
            [],
            new AgentExecutionContext(
                userId: $owner->id,
                variables: [
                    'allowed_knowledge_domains' => $agent->allowedKnowledgeDomains(),
                    'allowed_query_entities'    => $agent->allowedQueryEntities(),
                ],
            ),
            [],
            app(StudioKnowledgeRepositoryContract::class),
            app(QueryableEntityRegistryContract::class),
        );

        $instructions = (string) $sdkAgent->instructions();
        $this->assertStringContainsString('Luôn ưu tiên liệt kê đơn hàng trễ hẹn giao trước tiên trong báo cáo.', $instructions);
        $this->assertStringContainsString('**inbox_conversation**', $instructions);
        $this->assertStringContainsString('**order_management**', $instructions);
        $this->assertStringContainsString('**task_run**', $instructions);

        // Chạy AgentStudioRunner::runSync() với LLM fake.
        $vault = app(CredentialVault::class);
        $provider = AiProvider::query()->create([
            'key'               => 'openai-center-test',
            'name'              => 'OpenAI Center Test',
            'kind'              => AiProvider::KIND_OFFICIAL,
            'driver'            => AiProvider::DRIVER_OPENAI,
            'base_url'          => 'https://api.openai.com/v1',
            'api_key_encrypted' => $vault->encrypt('sk-center-test'),
            'is_active'         => true,
        ]);
        AiModel::query()->create([
            'ai_provider_id'    => $provider->id,
            'remote_model_id'   => 'gpt-4o-mini',
            'label'             => 'GPT-4o Mini Center Test',
            'capabilities_json' => [AiModel::CAP_TEXT_GENERATION, AiModel::CAP_TOOL_CALLING],
            'pricing_json'      => ['input_per_mtok' => 0.15, 'output_per_mtok' => 0.60],
            'is_enabled'        => true,
            'is_available'      => true,
        ]);

        DynamicStudioAgent::fake([
            'Dạ em gửi anh/chị báo cáo nhanh: hiện có 0 đơn trễ hẹn giao và toàn bộ ô chat ổn định ạ.',
        ]);

        /** @var AgentStudioRunner $runner */
        $runner = app(AgentStudioRunner::class);
        $res = $runner->runSync(new AgentRunInputDto(
            agentCodeOrId: CentralAssistantPreset::CODE,
            prompt: 'Sáng nay có đơn nào trễ hẹn không em?',
            context: new AgentExecutionContext(userId: $owner->id),
        ));

        $this->assertStringContainsString('đơn trễ hẹn giao', $res->text);
        $execution = AiAgentExecution::query()->findOrFail($res->executionId);
        $this->assertSame(AiAgentExecution::STATUS_COMPLETED, $execution->status);
    }

    public function test_ai_agent_default_writing_profile_persists_lists_in_options_and_injects_into_instructions(): void
    {
        $owner = $this->makeOwner(['agent.view', 'agent.manage', 'agent.execute']);

        app(AgentSkillSyncService::class)->syncAll();
        app(AgentPresetSyncService::class)->syncAll();

        $agent = AiAgent::query()->where('code', CentralAssistantPreset::CODE)->firstOrFail();

        $articleProfile = WritingProfile::query()->create([
            'name'         => 'Bài SEO',
            'content_type' => WritingContentType::Article->value,
            'language'     => 'vi',
            'status'       => WritingProfileStatus::Active->value,
            'is_active'    => true,
        ]);

        $agentProfile = WritingProfile::query()->create([
            'name'         => 'Văn phong Trợ lý Sếp Icon',
            'content_type' => WritingContentType::Agent->value,
            'language'     => 'vi',
            'status'       => WritingProfileStatus::Active->value,
            'is_active'    => true,
            'dna_json'     => [
                'schema_version' => 2,
                'persona_stance' => [
                    'self_pronouns'     => ['value' => ['em'], 'state' => 'observed'],
                    'audience_pronouns' => ['value' => ['anh'], 'state' => 'observed'],
                ],
                'guardrails_anchors' => [
                    'style_anchors' => [
                        ['role' => 'Mở đầu', 'excerpt' => '📌 Hôm nay có 【2 ca chờ gấp】 anh nha.'],
                    ],
                ],
            ],
        ]);

        $draftProfile = WritingProfile::query()->create([
            'name'         => 'Hồ sơ Nháp chưa phân tích',
            'content_type' => WritingContentType::Agent->value,
            'language'     => 'vi',
            'status'       => WritingProfileStatus::Draft->value,
            'is_active'    => true,
        ]);

        // 1. Endpoint options của AI Agent Studio trả `writing_profiles` ưu tiên loại `agent` lên đầu và loại bỏ bản `draft`.
        $optRes = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/admin/ai-agent-studio/agents/options')
            ->assertOk();

        $profiles = $optRes->json('data.writing_profiles');
        $this->assertCount(2, $profiles);
        $this->assertSame($agentProfile->id, $profiles[0]['id']);
        $this->assertSame(WritingContentType::Agent->value, $profiles[0]['content_type']);
        $this->assertSame($articleProfile->id, $profiles[1]['id']);

        // 2. Chặn 422 khi gắn hồ sơ nháp chưa usable.
        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/v1/admin/ai-agent-studio/agents/{$agent->id}", [
                'writing_profile_id' => $draftProfile->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['writing_profile_id']);

        // 3. Lưu hồ sơ loại `agent` thành công.
        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/v1/admin/ai-agent-studio/agents/{$agent->id}", [
                'writing_profile_id' => $agentProfile->id,
            ])
            ->assertOk()
            ->assertJsonPath('data.writing_profile_id', $agentProfile->id);

        $agent->refresh();

        // 4. DynamicStudioAgent tự tiêm Hồ sơ Văn phong mặc định khi runtime chưa áp dụng văn phong riêng.
        $sdkAgentDefault = new DynamicStudioAgent(
            $agent,
            [],
            new AgentExecutionContext(userId: $owner->id),
            [],
            app(StudioKnowledgeRepositoryContract::class),
            app(QueryableEntityRegistryContract::class),
        );
        $instructionsDefault = (string) $sdkAgentDefault->instructions();
        $this->assertStringContainsString('HỒ SƠ VĂN PHONG MẶC ĐỊNH CỦA AGENT', $instructionsDefault);
        $this->assertStringContainsString('Văn phong Trợ lý Sếp Icon', $instructionsDefault);
        $this->assertStringContainsString('📌 Hôm nay có 【2 ca chờ gấp】 anh nha.', $instructionsDefault);

        // 5. Khi kênh/hội thoại đã áp dụng Writing Style riêng (`writing_profile_applied = true`) -> không tiêm trùng lặp.
        $sdkAgentOverridden = new DynamicStudioAgent(
            $agent,
            [],
            new AgentExecutionContext(
                userId: $owner->id,
                variables: ['writing_profile_applied' => true],
            ),
            [],
            app(StudioKnowledgeRepositoryContract::class),
            app(QueryableEntityRegistryContract::class),
        );
        $this->assertStringNotContainsString('HỒ SƠ VĂN PHONG MẶC ĐỊNH CỦA AGENT', (string) $sdkAgentOverridden->instructions());
    }
}
