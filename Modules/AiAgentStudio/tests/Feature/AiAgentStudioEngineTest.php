<?php

namespace Modules\AiAgentStudio\Tests\Feature;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Hash;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Tools\Request as ToolRequest;
use Laravel\Ai\Tools\ToolNameResolver;
use Modules\AiAgentStudio\Agents\DynamicJsonSchemaBuilder;
use Modules\AiAgentStudio\Agents\DynamicStructuredStudioAgent;
use Modules\AiAgentStudio\Agents\DynamicStudioAgent;
use Modules\AiAgentStudio\Contracts\AgentPresetContract;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentExecution;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\AiAgentStudio\Registries\AgentToolRegistry;
use Modules\AiAgentStudio\Services\AgentPresetSyncService;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\AiAgentStudio\Adapters\StudioAgentTaskCenterAdapter;
use Modules\AiAgentStudio\Tools\AuthorizedSdkToolWrapper;
use Modules\AiAgentStudio\Tools\ToolTraceCollector;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\Services\CredentialVault;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Models\AiProvider;
use Modules\CoreAi\Models\AiRun;
use Modules\Identity\Models\User;
use Modules\TaskCenter\Models\AiUsageLog;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\TaskCenter\Registries\TaskRunAdapterRegistry;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Stringable;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử Task 3 & Task 4 — Registry, Security Wrapper,
 * DynamicStudioAgent, AgentStudioRunner và Job TaskCenter.
 * =====================================================================
 */
class AiAgentStudioEngineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * CHỨC NĂNG: `AgentToolRegistry` & `AgentPresetSyncService` tổng hợp đúng
     * và bảo vệ cấu hình Admin đã chỉnh trên UI.
     */
    public function test_registries_and_preset_sync_preserve_admin_customizations(): void
    {
        /** @var AgentToolRegistryContract $toolRegistry */
        $toolRegistry = app(AgentToolRegistryContract::class);
        $this->assertInstanceOf(AgentToolRegistry::class, $toolRegistry);

        $toolA = new FakeStudioTool('media.search', 'media', 'Tìm Media', 'media.view');
        $toolB = new FakeStudioTool('visual_style.generate_image', 'visualstyle', 'Sinh ảnh DNA', 'visual.generate');
        $toolRegistry->register($toolA);
        $toolRegistry->register($toolB);

        $this->assertTrue($toolRegistry->has('media.search'));
        $this->assertCount(2, $toolRegistry->resolveMany(['media.search', 'unknown.tool', 'visual_style.generate_image', 'media.search']));
        $this->assertArrayHasKey('media', $toolRegistry->byModule());
        $this->assertArrayHasKey('visualstyle', $toolRegistry->byModule());

        $presetRegistry = new AgentPresetRegistry();
        $presetRegistry->register(new FakeAgentPreset('writing.test_preset', AiAgent::SCOPE_WRITING_STYLE));
        $sync = new AgentPresetSyncService($presetRegistry);

        $firstRun = $sync->syncAll();
        $this->assertSame(1, $firstRun['created']);

        $agent = AiAgent::query()->where('code', 'writing.test_preset')->firstOrFail();
        $this->assertTrue($agent->is_system);
        $this->assertSame('Prompt mặc định từ preset', $agent->system_prompt);

        // Admin chỉnh prompt và temperature trên UI -> sync thường không được ghi đè.
        $agent->update([
            'system_prompt' => 'Prompt Admin đã tùy biến',
            'temperature' => 0.75,
        ]);

        $secondRun = $sync->syncAll(overwriteCustomized: false);
        $this->assertSame(0, $secondRun['created']);
        $agent->refresh();
        $this->assertSame('Prompt Admin đã tùy biến', $agent->system_prompt);
        $this->assertSame(0.75, $agent->temperature);

        // Khôi phục mặc định (overwriteCustomized = true) -> quay về preset & tăng version.
        $sync->syncAll(overwriteCustomized: true);
        $agent->refresh();
        $this->assertSame('Prompt mặc định từ preset', $agent->system_prompt);
        $this->assertSame(2, $agent->version);
    }

    /**
     * CHỨC NĂNG: `AuthorizedSdkToolWrapper` kiểm tra quyền Spatie (guard admin),
     * lọc dữ liệu nhạy cảm khỏi trace và chặn vòng lặp gọi Tool lỗi 2 lần liên tiếp.
     */
    public function test_authorized_tool_wrapper_enforces_permissions_redaction_and_loop_guard(): void
    {
        $perm = Permission::findOrCreate('visual.generate', 'admin');
        $superRole = Role::findOrCreate('super-admin', 'admin');

        $unauthorizedUser = $this->createUser('viewer@makerting.local');
        $authorizedUser = $this->createUser('creator@makerting.local');
        $authorizedUser->givePermissionTo($perm);

        $superAdmin = $this->createUser('boss@makerting.local');
        $superAdmin->assignRole($superRole);

        $studioTool = new FakeStudioTool('visual_style.generate_image', 'visualstyle', 'Sinh ảnh', 'visual.generate');

        // 1. User không có quyền -> bị từ chối, inner tool KHÔNG chạy.
        $deniedTraces = new ToolTraceCollector();
        $deniedWrapper = new AuthorizedSdkToolWrapper(
            $studioTool,
            new AgentExecutionContext(userId: $unauthorizedUser->id),
            $deniedTraces
        );

        $this->assertSame('visual_style_generate_image', ToolNameResolver::resolve($deniedWrapper));

        $deniedOut = json_decode((string) $deniedWrapper->handle(new ToolRequest([
            'prompt' => 'Anh bia',
            'api_key' => 'sk-secret-must-be-redacted',
        ])), true);

        $this->assertFalse($deniedOut['ok']);
        $this->assertSame('permission_denied', $deniedOut['error']);
        $this->assertSame(0, $studioTool->executions);
        $this->assertSame('denied', $deniedTraces->all()[0]['status']);
        $this->assertSame('[REDACTED]', $deniedTraces->all()[0]['arguments']['api_key']);

        // 2. User có quyền -> chạy thành công & ghi trace.
        $okTraces = new ToolTraceCollector();
        $okWrapper = new AuthorizedSdkToolWrapper(
            $studioTool,
            new AgentExecutionContext(userId: $authorizedUser->id),
            $okTraces
        );
        $okOut = (string) $okWrapper->handle(new ToolRequest([
            'prompt' => 'Anh san pham',
            'token' => 'secret-token-xyz',
        ]));

        $this->assertStringContainsString('OK:Anh san pham', $okOut);
        $this->assertSame(1, $studioTool->executions);
        $this->assertSame('ok', $okTraces->all()[0]['status']);
        $this->assertSame('[REDACTED]', $okTraces->all()[0]['arguments']['token']);

        // 3. Super-admin luôn được phép chạy.
        $adminTraces = new ToolTraceCollector();
        $adminWrapper = new AuthorizedSdkToolWrapper(
            $studioTool,
            new AgentExecutionContext(userId: $superAdmin->id),
            $adminTraces
        );
        $adminWrapper->handle(new ToolRequest(['prompt' => 'Admin test']));
        $this->assertSame(2, $studioTool->executions);

        // 4. Loop guard: cùng (tool_key + args) lỗi 2 lần liên tiếp -> lần 3 tự chặn!
        $flakyTool = new FakeStudioTool('media.broken', 'media', 'Broken', null, shouldThrow: true);
        $loopTraces = new ToolTraceCollector(maxConsecutiveFailures: 2);
        $loopWrapper = new AuthorizedSdkToolWrapper(
            $flakyTool,
            new AgentExecutionContext(userId: $authorizedUser->id),
            $loopTraces
        );

        $r1 = json_decode((string) $loopWrapper->handle(new ToolRequest(['a' => 1, 'b' => 2])), true);
        $r2 = json_decode((string) $loopWrapper->handle(new ToolRequest(['b' => 2, 'a' => 1])), true);
        $r3 = json_decode((string) $loopWrapper->handle(new ToolRequest(['a' => 1, 'b' => 2])), true);

        $this->assertSame('tool_execution_error', $r1['error']);
        $this->assertSame('tool_execution_error', $r2['error']);
        $this->assertSame('loop_guard_triggered', $r3['error']);
        $this->assertSame(2, $flakyTool->executions);
        $this->assertSame('loop_blocked', $loopTraces->all()[2]['status']);

        // Tham số khác vẫn được chạy bình thường.
        $r4 = json_decode((string) $loopWrapper->handle(new ToolRequest(['a' => 999])), true);
        $this->assertSame('tool_execution_error', $r4['error']);
        $this->assertSame(3, $flakyTool->executions);
    }

    /**
     * CHỨC NĂNG: `DynamicStudioAgent` cấp đúng runtime options (`TextGenerationOptions`)
     * và `DynamicJsonSchemaBuilder` dựng schema hợp lệ.
     */
    public function test_dynamic_agent_exposes_runtime_options_and_schema_builder(): void
    {
        $agent = AiAgent::create([
            'code' => 'studio.options_test',
            'name' => 'Options Test Agent',
            'module_scope' => AiAgent::SCOPE_GENERAL,
            'system_prompt' => 'Chỉ dẫn gốc.',
            'temperature' => 0.65,
            'max_steps' => 99, // vượt trần 15 -> phải bị kẹp về 15
            'max_tokens' => 2048,
            'output_schema_json' => [
                'type' => 'object',
                'properties' => [
                    'title' => ['type' => 'string', 'description' => 'Tiêu đề bài'],
                    'score' => ['type' => 'integer'],
                    'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
                'required' => ['title', 'score'],
            ],
            'is_active' => true,
        ]);

        $sdkAgent = new DynamicStructuredStudioAgent(
            $agent,
            [],
            new AgentExecutionContext(variables: ['brand' => 'Makerting'])
        );

        $options = TextGenerationOptions::forAgent($sdkAgent);
        $this->assertSame(15, $options->maxSteps);
        $this->assertSame(2048, $options->maxTokens);
        $this->assertEqualsWithDelta(0.65, $options->temperature, 0.001);
        $this->assertStringContainsString('Chỉ dẫn gốc.', (string) $sdkAgent->instructions());
        $this->assertStringContainsString('Makerting', (string) $sdkAgent->instructions());

        $schemaFactory = new JsonSchemaTypeFactory();
        $fields = DynamicJsonSchemaBuilder::build($schemaFactory, $agent->output_schema_json);
        $this->assertArrayHasKey('title', $fields);
        $this->assertArrayHasKey('score', $fields);
        $this->assertArrayHasKey('tags', $fields);
        $this->assertSame('string', $fields['title']->toArray()['type']);
        $this->assertSame('integer', $fields['score']->toArray()['type']);
        $this->assertSame('array', $fields['tags']->toArray()['type']);
    }

    /**
     * CHỨC NĂNG: `AgentStudioRunner::runSync()` chạy Agent thường và Agent Structured
     * qua `LaravelAiProviderBridge` + ghi đủ `ai_agent_executions`, `ai_runs`, `ai_usage_logs`.
     */
    public function test_runner_executes_sync_and_structured_agents_with_coreai_telemetry(): void
    {
        [$provider, $model] = $this->seedProviderAndModel();
        $user = $this->createUser('runner@makerting.local');

        $freeAgent = AiAgent::create([
            'code' => 'writing.free_composer',
            'name' => 'Free Composer',
            'module_scope' => AiAgent::SCOPE_WRITING_STYLE,
            'system_prompt' => 'Viết nội dung marketing ngắn gọn.',
            'ai_provider_id' => $provider->id,
            'ai_model_id' => $model->id,
            'temperature' => 0.4,
            'max_steps' => 5,
            'max_tokens' => 1024,
            'is_active' => true,
        ]);

        DynamicStudioAgent::fake(['Bài viết đã hoàn thiện!']);

        /** @var AgentStudioRunner $runner */
        $runner = app(AgentStudioRunner::class);
        $result = $runner->runSync(new AgentRunInputDto(
            agentCodeOrId: $freeAgent->code,
            prompt: 'Hãy viết mở bài cho sản phẩm mới',
            context: new AgentExecutionContext(userId: $user->id),
        ));

        $this->assertSame('Bài viết đã hoàn thiện!', $result->text);
        $this->assertNull($result->structuredData);
        $this->assertNotNull($result->aiRunId);

        $execution = AiAgentExecution::query()->find($result->executionId);
        $this->assertNotNull($execution);
        $this->assertSame(AiAgentExecution::STATUS_COMPLETED, $execution->status);
        $this->assertSame($result->aiRunId, $execution->ai_run_id);

        $this->assertNotNull(AiRun::query()->find($result->aiRunId));
        $this->assertTrue(AiUsageLog::query()->where('ai_run_id', $result->aiRunId)->exists());

        // Agent có output_schema_json -> chạy DynamicStructuredStudioAgent.
        $structuredAgent = AiAgent::create([
            'code' => 'writing.structured_analyzer',
            'name' => 'Structured Analyzer',
            'module_scope' => AiAgent::SCOPE_WRITING_STYLE,
            'system_prompt' => 'Trả về JSON phân tích.',
            'output_schema_json' => [
                'headline' => ['type' => 'string', 'required' => true],
                'score' => ['type' => 'integer', 'required' => true],
            ],
            'is_active' => true,
        ]);

        DynamicStructuredStudioAgent::fake([
            ['headline' => 'Tiêu đề chuẩn SEO', 'score' => 92],
        ]);

        $structuredResult = $runner->runSync(new AgentRunInputDto(
            agentCodeOrId: $structuredAgent->id,
            prompt: 'Phân tích bài viết',
        ));

        $this->assertSame(['headline' => 'Tiêu đề chuẩn SEO', 'score' => 92], $structuredResult->structuredData);
        $structuredExec = AiAgentExecution::query()->findOrFail($structuredResult->executionId);
        $this->assertSame(92, $structuredExec->output_data_json['score']);

        // Agent bị tắt -> chặn ngay bằng AiGatewayException('agent_inactive').
        $freeAgent->update(['is_active' => false]);
        try {
            $runner->runSync(new AgentRunInputDto($freeAgent->code, 'Thử chạy'));
            $this->fail('Phải chặn Agent đang tắt.');
        } catch (AiGatewayException $e) {
            $this->assertSame('agent_inactive', $e->errorCode());
        }
    }

    /**
     * CHỨC NĂNG: `AgentStudioRunner::dispatchJob()` nối `TaskCenter` (`SystemTaskRun`),
     * chạy `RunStudioAgentJob` và chốt đồng bộ cả `system_task_runs` lẫn `ai_agent_executions`.
     */
    public function test_runner_dispatch_job_integrates_with_task_center(): void
    {
        $this->seedProviderAndModel();

        /** @var TaskRunAdapterRegistry $adapters */
        $adapters = app(TaskRunAdapterRegistry::class);
        $this->assertNotNull($adapters->resolve('aiagentstudio', StudioAgentTaskCenterAdapter::TASK_TYPE));

        $agent = AiAgent::create([
            'code' => 'blog.async_writer',
            'name' => 'Async Blog Writer',
            'module_scope' => AiAgent::SCOPE_BLOG,
            'system_prompt' => 'Viết bài chạy nền.',
            'is_active' => true,
        ]);

        DynamicStudioAgent::fake(['Nội dung sinh từ Queue Job!']);

        /** @var AgentStudioRunner $runner */
        $runner = app(AgentStudioRunner::class);
        $taskRun = $runner->dispatchJob(new AgentRunInputDto(
            agentCodeOrId: $agent->code,
            prompt: 'Chạy nền bài blog',
        ));

        $taskRun->refresh();
        $this->assertSame(SystemTaskRun::STATUS_COMPLETED, $taskRun->status);
        $this->assertSame(100, $taskRun->progress);

        $executionId = $taskRun->meta_json['execution_id'] ?? null;
        $this->assertNotNull($executionId);

        $execution = AiAgentExecution::query()->find($executionId);
        $this->assertNotNull($execution);
        $this->assertSame(AiAgentExecution::STATUS_COMPLETED, $execution->status);
        $this->assertSame($taskRun->id, $execution->task_run_id);
        $this->assertSame('Nội dung sinh từ Queue Job!', $execution->output_text);
        $this->assertNotNull($execution->ai_run_id);

        // Kiểm tra nhánh thất bại trên Job (khi provider bị tắt / không có model) -> cả TaskRun lẫn Execution đều failed.
        AiModel::query()->update(['is_enabled' => false]);
        $failedTask = $runner->dispatchJob(new AgentRunInputDto(
            agentCodeOrId: $agent->code,
            prompt: 'Chạy nền khi không có model',
        ));

        $failedTask->refresh();
        $this->assertSame(SystemTaskRun::STATUS_FAILED, $failedTask->status);
        $this->assertSame('unsupported', $failedTask->error_code);

        $failedExec = AiAgentExecution::query()->find($failedTask->meta_json['execution_id']);
        $this->assertNotNull($failedExec);
        $this->assertSame(AiAgentExecution::STATUS_FAILED, $failedExec->status);
        $this->assertSame('unsupported', $failedExec->error_code);
    }

    /**
     * @return array{0: AiProvider, 1: AiModel}
     */
    protected function seedProviderAndModel(): array
    {
        /** @var CredentialVault $vault */
        $vault = app(CredentialVault::class);

        $provider = AiProvider::create([
            'key' => 'openai-engine-test',
            'name' => 'OpenAI Engine Test',
            'kind' => AiProvider::KIND_OFFICIAL,
            'driver' => AiProvider::DRIVER_OPENAI,
            'base_url' => 'https://api.openai.com/v1',
            'api_key_encrypted' => $vault->encrypt('sk-engine-test'),
            'is_active' => true,
        ]);

        $model = AiModel::create([
            'ai_provider_id' => $provider->id,
            'remote_model_id' => 'gpt-4o-mini',
            'label' => 'GPT-4o Mini',
            'capabilities_json' => [AiModel::CAP_TEXT_GENERATION, AiModel::CAP_TOOL_CALLING, AiModel::CAP_STRUCTURED_OUTPUT],
            'pricing_json' => ['input_per_mtok' => 0.15, 'output_per_mtok' => 0.60],
            'is_enabled' => true,
            'is_available' => true,
        ]);

        return [$provider, $model];
    }

    protected function createUser(string $email): User
    {
        return User::create([
            'name' => $email,
            'email' => $email,
            'password' => Hash::make('secret123'),
        ]);
    }
}

class FakeStudioTool implements StudioToolContract
{
    public int $executions = 0;

    public function __construct(
        protected string $toolKey,
        protected string $toolModule,
        protected string $toolLabel,
        protected ?string $permission = null,
        protected bool $shouldThrow = false,
    ) {}

    public function key(): string
    {
        return $this->toolKey;
    }

    public function module(): string
    {
        return $this->toolModule;
    }

    public function label(): string
    {
        return $this->toolLabel;
    }

    public function description(): string
    {
        return 'Mô tả cho ' . $this->toolKey;
    }

    public function requiredPermission(): ?string
    {
        return $this->permission;
    }

    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;
        $throw = $this->shouldThrow;

        return new class($owner, $throw) implements Tool
        {
            public function __construct(
                protected FakeStudioTool $owner,
                protected bool $shouldThrow,
            ) {}

            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            public function handle(ToolRequest $request): Stringable|string
            {
                $this->owner->executions++;

                if ($this->shouldThrow) {
                    throw new RuntimeException('Simulated tool failure');
                }

                return 'OK:' . (string) ($request->all()['prompt'] ?? '');
            }

            public function schema(JsonSchema $schema): array
            {
                return [
                    'prompt' => $schema->string(),
                ];
            }
        };
    }
}

class FakeAgentPreset implements AgentPresetContract
{
    public function __construct(
        protected string $agentCode,
        protected string $scope,
    ) {}

    public function code(): string
    {
        return $this->agentCode;
    }

    public function moduleScope(): string
    {
        return $this->scope;
    }

    public function definition(): array
    {
        return [
            'name' => 'Preset Test Agent',
            'description' => 'Mô tả preset mặc định',
            'system_prompt' => 'Prompt mặc định từ preset',
            'temperature' => 0.35,
            'max_steps' => 6,
            'max_tokens' => 4096,
            'enabled_tools_json' => ['media.search'],
            'output_schema_json' => null,
        ];
    }
}
