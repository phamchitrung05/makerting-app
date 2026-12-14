<?php

namespace Modules\WritingStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Tools\Request as ToolRequest;
use Modules\AiAgentStudio\Agents\DynamicJsonSchemaBuilder;
use Modules\AiAgentStudio\Agents\DynamicStudioAgent;
use Modules\AiAgentStudio\Ai\Tools\QuerySystemDataTool;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\Jobs\RunStudioAgentJob;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentExecution;
use Modules\AiAgentStudio\Models\AiAgentSkill;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\AiAgentStudio\Services\AgentPresetSyncService;
use Modules\AiAgentStudio\Services\AgentSkillSyncService;
use Modules\AiAgentStudio\Tools\AuthorizedSdkToolWrapper;
use Modules\AiAgentStudio\Tools\ToolTraceCollector;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\Services\CredentialVault;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Models\AiProvider;
use Modules\Identity\Models\User;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\WritingStyle\Adapters\WritingProfileLabTaskCenterAdapter;
use Modules\WritingStyle\Ai\Presets\WritingProfileAnalyzerPreset;
use Modules\WritingStyle\Ai\Presets\WritingProfileWriterPreset;
use Modules\WritingStyle\Ai\Skills\VietnameseVoiceCraftSkill;
use Modules\WritingStyle\Enums\WritingContentType;
use Modules\WritingStyle\Enums\WritingProfileStatus;
use Modules\WritingStyle\Models\WritingProfile;
use Modules\WritingStyle\Services\DnaBlueprintService;
use Modules\WritingStyle\Services\WritingStyleLabService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test Phase 3 — Tích hợp AiAgentStudio
 * (Tools, Skill, Writer Preset) và Phòng thử Văn phong (WritingStyleLabService).
 * =====================================================================
 */
class WritingStylePhase3Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'writing.profile.view',
            'writing.profile.create',
            'writing.profile.manage',
            'writing.evaluate',
        ] as $perm) {
            Permission::findOrCreate($perm, 'admin');
        }
    }

    private function makeUser(array $perms = []): User
    {
        static $seq = 0;
        $seq++;

        $user = User::query()->create([
            'name'     => "WS Phase3 User {$seq}",
            'email'    => "ws-phase3-{$seq}@example.test",
            'password' => Hash::make('secret123'),
        ]);

        if ($perms !== []) {
            $user->givePermissionTo($perms);
        }

        return $user;
    }

    /**
     * @return array{0: AiProvider, 1: AiModel, 2: AiModel}
     */
    private function seedModels(): array
    {
        /** @var CredentialVault $vault */
        $vault = app(CredentialVault::class);
        $provider = AiProvider::query()->create([
            'key'               => 'openai-ws-phase3',
            'name'              => 'OpenAI Phase 3',
            'kind'              => AiProvider::KIND_OFFICIAL,
            'driver'            => AiProvider::DRIVER_OPENAI,
            'base_url'          => 'https://api.openai.com/v1',
            'api_key_encrypted' => $vault->encrypt('sk-ws-phase3-fake'),
            'is_active'         => true,
        ]);

        $textToolModel = AiModel::query()->create([
            'ai_provider_id'    => $provider->id,
            'remote_model_id'   => 'gpt-4o-mini-lab',
            'label'             => 'GPT-4o Mini Lab',
            'capabilities_json' => [
                AiModel::CAP_TEXT_GENERATION,
                AiModel::CAP_STRUCTURED_OUTPUT,
                AiModel::CAP_TOOL_CALLING,
            ],
            'is_enabled'        => true,
            'is_available'      => true,
        ]);

        $imageOnlyModel = AiModel::query()->create([
            'ai_provider_id'    => $provider->id,
            'remote_model_id'   => 'gpt-image-1',
            'label'             => 'GPT Image Only',
            'capabilities_json' => [AiModel::CAP_IMAGE_GENERATION],
            'is_enabled'        => true,
            'is_available'      => true,
        ]);

        return [$provider, $textToolModel, $imageOnlyModel];
    }

    private function makeSampleDna(): array
    {
        $dna = app(DnaBlueprintService::class)->emptyDna();
        $dna['persona_stance']['author_role'] = [
            'value'        => 'brand_host',
            'state'        => 'observed',
            'scope'        => 'cross_sample',
            'evidence_ids' => ['ev_01'],
        ];
        $dna['persona_stance']['self_pronouns'] = [
            'value'        => ['nhà em'],
            'state'        => 'observed',
            'scope'        => 'cross_sample',
            'evidence_ids' => ['ev_01'],
        ];
        $dna['persona_stance']['audience_pronouns'] = [
            'value'        => ['cả nhà'],
            'state'        => 'observed',
            'scope'        => 'cross_sample',
            'evidence_ids' => ['ev_01'],
        ];
        $dna['lexicon_mechanics']['particles_and_fillers'] = [
            'value'        => ['nha', 'luôn'],
            'state'        => 'observed',
            'scope'        => 'cross_sample',
            'evidence_ids' => ['ev_01'],
        ];
        $dna['guardrails_anchors']['source_specific_items'] = ['Xưởng Thiệp Hoa Sen', '199k', '0909888777'];
        $dna['guardrails_anchors']['style_anchors'] = [
            ['role' => 'Mở bài', 'excerpt' => 'Cả nhà ơi, nay nhà em lên mẫu mới cực xinh nha!'],
        ];
        $dna['style_summary'] = 'Giọng chủ tiệm thân mật, xưng nhà em - cả nhà, rải trợ từ nha/luôn.';
        $dna['confidence'] = 0.91;

        return $dna;
    }

    private function makeUsableProfile(array $overrides = []): WritingProfile
    {
        return WritingProfile::query()->create(array_merge([
            'name'         => 'Giọng Chủ Tiệm Thân Mật',
            'description'  => 'Văn phong bán hàng gần gũi cho fanpage',
            'content_type' => WritingContentType::SocialPost->value,
            'language'     => 'vi',
            'status'       => WritingProfileStatus::Active->value,
            'is_active'    => true,
            'is_default'   => true,
            'dna_json'     => $this->makeSampleDna(),
            'metrics_json' => ['total_words' => 180, 'avg_words_per_sentence' => 14.5],
        ], $overrides));
    }

    public function test_register_ai_studio_registers_tools_skill_and_presets_and_syncs_cleanly(): void
    {
        /** @var AgentToolRegistryContract $toolRegistry */
        $toolRegistry = app(AgentToolRegistryContract::class);
        /** @var QueryableEntityRegistryContract $entityRegistry */
        $entityRegistry = app(QueryableEntityRegistryContract::class);
        /** @var AgentSkillRegistryContract $skillRegistry */
        $skillRegistry = app(AgentSkillRegistryContract::class);
        /** @var AgentPresetRegistry $presetRegistry */
        $presetRegistry = app(AgentPresetRegistry::class);

        $this->assertFalse($toolRegistry->has('writing_style.list_profiles'));
        $this->assertFalse($toolRegistry->has('writing_style.get_dna'));
        $this->assertTrue($entityRegistry->has('writing_style'));
        $this->assertNotNull($skillRegistry->get(VietnameseVoiceCraftSkill::CODE));
        $this->assertNotNull($presetRegistry->get(WritingProfileAnalyzerPreset::CODE));
        $this->assertNotNull($presetRegistry->get(WritingProfileWriterPreset::CODE));

        app(AgentSkillSyncService::class)->syncAll();
        app(AgentPresetSyncService::class)->syncAll();

        $skill = AiAgentSkill::query()->where('code', VietnameseVoiceCraftSkill::CODE)->first();
        $this->assertNotNull($skill);
        $this->assertSame(AiAgent::SCOPE_WRITING_STYLE, $skill->module_scope);
        $this->assertTrue($skill->is_active);
        $this->assertStringContainsString('Vietnamese Voice Craft', $skill->instructions);

        $writer = AiAgent::query()->where('code', WritingProfileWriterPreset::CODE)->first();
        $this->assertNotNull($writer);
        $this->assertSame(AiAgent::SCOPE_WRITING_STYLE, $writer->module_scope);
        $this->assertSame([QuerySystemDataTool::KEY, 'studio.search_knowledge'], $writer->enabled_tools_json);
        $this->assertSame(['writing_style'], $writer->allowed_query_entities_json);
        $this->assertSame([VietnameseVoiceCraftSkill::CODE], $writer->enabled_skills_json);
        $this->assertNull($writer->output_schema_json);

        $analyzer = AiAgent::query()->where('code', WritingProfileAnalyzerPreset::CODE)->first();
        $this->assertNotNull($analyzer);
        $this->assertIsArray($analyzer->output_schema_json);
        $builtSchema = DynamicJsonSchemaBuilder::build(new JsonSchemaTypeFactory(), $analyzer->output_schema_json);
        $this->assertArrayHasKey('persona_stance', $builtSchema);
        $this->assertArrayHasKey('guardrails_anchors', $builtSchema);
    }

    public function test_tools_enforce_permissions_filter_profiles_and_return_compiled_dna_snapshot(): void
    {
        $activeDefault = $this->makeUsableProfile([
            'name'         => 'Văn phong Bán hàng',
            'content_type' => WritingContentType::SocialPost->value,
            'status'       => WritingProfileStatus::Active->value,
            'is_default'   => true,
        ]);

        $analyzedBlog = $this->makeUsableProfile([
            'name'           => 'Văn phong Chuyên gia Blog',
            'content_type'   => WritingContentType::Article->value,
            'status'         => WritingProfileStatus::Analyzed->value,
            'is_default'     => false,
            'overrides_json' => [
                'persona_stance' => [
                    'self_pronouns' => ['tôi'],
                ],
            ],
        ]);

        $draftProfile = $this->makeUsableProfile([
            'name'       => 'Nháp chưa phân tích',
            'status'     => WritingProfileStatus::Draft->value,
            'is_default' => false,
        ]);

        $unauthorized = $this->makeUser([]);
        $authorized = $this->makeUser(['writing.profile.view']);

        /** @var AgentToolRegistryContract $toolRegistry */
        $toolRegistry = app(AgentToolRegistryContract::class);
        $queryTool = $toolRegistry->get(QuerySystemDataTool::KEY);

        // 1. Chặn user không có quyền `writing.profile.view`.
        $deniedTraces = new ToolTraceCollector();
        $deniedWrapper = new AuthorizedSdkToolWrapper(
            $queryTool,
            new AgentExecutionContext(
                userId: $unauthorized->id,
                variables: ['allowed_query_entities' => ['writing_style']],
            ),
            $deniedTraces,
        );
        $deniedRes = json_decode((string) $deniedWrapper->handle(new ToolRequest([
            'entity' => 'writing_style',
        ])), true);
        $this->assertFalse($deniedRes['ok'] ?? true);
        $this->assertSame('permission_denied', $deniedRes['error'] ?? null);

        // 2. User có quyền gọi `studio.query_data` (`writing_style`): mặc định chỉ lấy `active`.
        $okTraces = new ToolTraceCollector();
        $queryWrapper = new AuthorizedSdkToolWrapper(
            $queryTool,
            new AgentExecutionContext(
                userId: $authorized->id,
                variables: ['allowed_query_entities' => ['writing_style']],
            ),
            $okTraces,
        );
        $activeOnly = json_decode((string) $queryWrapper->handle(new ToolRequest([
            'entity' => 'writing_style',
        ])), true);
        $this->assertTrue($activeOnly['ok'] ?? false);
        $this->assertSame(1, $activeOnly['count']);
        $this->assertSame($activeDefault->id, $activeOnly['items'][0]['id']);

        // Bật `include_analyzed` + lọc `content_type = article`.
        $articleAnalyzed = json_decode((string) $queryWrapper->handle(new ToolRequest([
            'entity'       => 'writing_style',
            'filters_json' => json_encode([
                'include_analyzed' => true,
                'content_type'     => WritingContentType::Article->value,
            ]),
            'keyword'      => 'Chuyên gia',
        ])), true);
        $this->assertTrue($articleAnalyzed['ok'] ?? false);
        $this->assertSame(1, $articleAnalyzed['count']);
        $this->assertSame($analyzedBlog->id, $articleAnalyzed['items'][0]['id']);

        // 3. Đọc chi tiết DNA: bỏ qua hồ sơ Draft, trả snapshot có merge overrides cho hồ sơ usable.
        $draftRes = json_decode((string) $queryWrapper->handle(new ToolRequest([
            'entity' => 'writing_style',
            'id'     => $draftProfile->id,
        ])), true);
        $this->assertTrue($draftRes['ok'] ?? false);
        $this->assertSame(0, $draftRes['count']);

        $dnaRes = json_decode((string) $queryWrapper->handle(new ToolRequest([
            'entity' => 'writing_style',
            'id'     => $analyzedBlog->id,
            'fields' => ['id', 'compiled_system_prompt', 'source_specific_items', 'style_anchors'],
        ])), true);
        $this->assertTrue($dnaRes['ok'] ?? false);
        $this->assertSame($analyzedBlog->id, $dnaRes['items'][0]['id']);
        $this->assertStringContainsString('tôi', $dnaRes['items'][0]['compiled_system_prompt']);
        $this->assertStringContainsString('Xưởng Thiệp Hoa Sen', $dnaRes['items'][0]['compiled_system_prompt']);
        $this->assertSame(['Xưởng Thiệp Hoa Sen', '199k', '0909888777'], $dnaRes['items'][0]['source_specific_items']);
        $this->assertCount(1, $dnaRes['items'][0]['style_anchors']);
    }

    public function test_lab_service_lists_usable_text_models_validates_and_dispatches_to_queue(): void
    {
        Queue::fake();

        [$provider, $textToolModel, $imageOnlyModel] = $this->seedModels();
        $user = $this->makeUser(['writing.profile.view', 'writing.evaluate']);
        $profile = $this->makeUsableProfile();
        $draft = $this->makeUsableProfile([
            'name'       => 'Draft Profile',
            'status'     => WritingProfileStatus::Draft->value,
            'is_default' => false,
        ]);

        /** @var WritingStyleLabService $lab */
        $lab = app(WritingStyleLabService::class);

        // usableTextModels chỉ trả model hỗ trợ text_generation, kèm cờ supports_tool_calling.
        $catalog = $lab->usableTextModels();
        $this->assertCount(1, $catalog['models']);
        $this->assertSame($textToolModel->id, $catalog['models'][0]['id']);
        $this->assertTrue($catalog['models'][0]['supports_tool_calling']);

        // Chặn hồ sơ Draft.
        try {
            $lab->dispatch($draft, ['topic' => 'Ra mắt cà phê rang mộc'], $user->id);
            $this->fail('Phải ném ValidationException cho hồ sơ draft.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('writing_profile_id', $e->errors());
        }

        // Chặn model chỉ sinh ảnh.
        try {
            $lab->dispatch($profile, [
                'topic'       => 'Ra mắt cà phê rang mộc',
                'ai_model_id' => $imageOnlyModel->id,
            ], $user->id);
            $this->fail('Phải ném ValidationException cho model không sinh văn bản.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('ai_model_id', $e->errors());
        }

        // Dispatch hợp lệ với model văn bản được chọn.
        $dispatched = $lab->dispatch($profile, [
            'topic'          => 'Giới thiệu bộ ly sứ vẽ tay mùa thu',
            'platform'       => WritingContentType::SocialPost->value,
            'provided_facts' => "- Ly sứ Bát Tràng men kem\n- Dung tích 320ml",
            'cta'            => 'Nhắn tin để chọn họa tiết',
            'length'         => 'short',
            'ai_model_id'    => $textToolModel->id,
        ], $user->id);

        $this->assertSame(SystemTaskRun::STATUS_QUEUED, $dispatched['status']);
        $this->assertSame($profile->id, $dispatched['writing_profile_id']);
        $this->assertSame(WritingProfileWriterPreset::CODE, $dispatched['agent_code']);

        // Skill + Writer Agent phải tự được đồng bộ trong DB.
        $this->assertDatabaseHas('ai_agent_skills', ['code' => VietnameseVoiceCraftSkill::CODE]);
        $this->assertDatabaseHas('ai_agents', ['code' => WritingProfileWriterPreset::CODE]);

        $taskRun = SystemTaskRun::query()->findOrFail($dispatched['task_run_id']);
        $this->assertSame(WritingProfileLabTaskCenterAdapter::MODULE, $taskRun->module);
        $this->assertSame(WritingProfileLabTaskCenterAdapter::TASK_TYPE, $taskRun->task_type);
        $this->assertStringStartsWith('Thử văn phong:', $taskRun->title);
        $this->assertSame($profile->id, $taskRun->meta_json['writing_profile_id'] ?? null);
        $this->assertSame(['Ly sứ Bát Tràng men kem', 'Dung tích 320ml'], $taskRun->meta_json['provided_facts'] ?? []);

        Queue::assertPushedOn('ai-agent', RunStudioAgentJob::class, function (RunStudioAgentJob $job) use ($provider, $textToolModel, $taskRun): bool {
            return $job->taskRunId === $taskRun->id
                && ($job->inputPayload['override_provider_key'] ?? null) === $provider->key
                && ($job->inputPayload['override_model_id'] ?? null) === $textToolModel->remote_model_id;
        });
    }

    public function test_lab_service_runs_end_to_end_and_detects_missing_tool_and_leaked_source_items(): void
    {
        [, $textToolModel] = $this->seedModels();
        $user = $this->makeUser(['writing.profile.view', 'writing.evaluate']);
        $profile = $this->makeUsableProfile();

        // Lượt 1: Fake Agent trả bài vô tình làm rò `Xưởng Thiệp Hoa Sen` và chưa có trace gọi tool.
        DynamicStudioAgent::fake([
            'Cả nhà ơi, hôm nay nhà em có ly sứ vẽ tay cực xinh từ Xưởng Thiệp Hoa Sen luôn nha! Nhắn tin ngay nhé.',
        ]);

        /** @var WritingStyleLabService $lab */
        $lab = app(WritingStyleLabService::class);
        $dispatched = $lab->dispatch($profile, [
            'topic'          => 'Ly sứ vẽ tay mùa thu',
            'platform'       => WritingContentType::SocialPost->value,
            'provided_facts' => ['Dung tích 320ml', 'Giá bán 199k'], // 199k nằm trong Brief nên không tính là rò rỉ
            'ai_model_id'    => $textToolModel->id,
        ], $user->id);

        $status = $lab->status($dispatched['task_run_id']);
        $this->assertNotNull($status);
        $this->assertSame(SystemTaskRun::STATUS_COMPLETED, $status['status']);
        $this->assertIsArray($status['generated']);
        $this->assertGreaterThan(10, $status['generated']['word_count']);
        $this->assertFalse($status['generated']['used_dna_tool']);
        $this->assertSame(['Xưởng Thiệp Hoa Sen'], $status['generated']['leaked_source_items']);
        $this->assertCount(2, $status['warnings']); // 1 cảnh báo chưa gọi tool + 1 cảnh báo rò rỉ dữ kiện mẫu.

        // Lượt 2: Mô phỏng execution đã gọi thành công `studio.query_data` (`writing_style`) và bài viết sạch không rò rỉ.
        $execution = AiAgentExecution::query()->where('task_run_id', $dispatched['task_run_id'])->firstOrFail();
        $execution->forceFill([
            'output_text'     => 'Cả nhà ơi, nay nhà em về đợt ly sứ 320ml giá 199k cực xinh luôn nha! Nhắn tin chọn màu liền nè.',
            'tool_trace_json' => [[
                'tool_key'    => QuerySystemDataTool::KEY,
                'arguments'   => ['entity' => 'writing_style', 'id' => $profile->id],
                'status'      => 'ok',
                'duration_ms' => 12,
                'error'       => null,
            ]],
        ])->save();

        $cleanStatus = $lab->status($dispatched['task_run_id']);
        $this->assertNotNull($cleanStatus);
        $this->assertTrue($cleanStatus['generated']['used_dna_tool']);
        $this->assertSame([], $cleanStatus['generated']['leaked_source_items']);
        $this->assertSame([], $cleanStatus['warnings']);
        $this->assertNull($cleanStatus['warning']);
    }
}
