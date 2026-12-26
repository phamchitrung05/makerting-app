<?php

namespace Modules\AiAgentStudio\Tests\Feature;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request as ToolRequest;
use Modules\AiAgentStudio\Agents\DynamicStudioAgent;
use Modules\AiAgentStudio\Contracts\AgentPresetContract;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\Services\CredentialVault;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Models\AiProvider;
use Modules\Identity\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Stringable;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử HTTP Admin API của `Modules/AiAgentStudio` (Gate 2).
 * =====================================================================
 *
 * Kiểm chứng đầy đủ:
 * - Xác thực `401` và phân quyền Spatie `403` cho `agent.view`, `agent.create`,
 *   `agent.manage`, `agent.execute`.
 * - CRUD `ai_agents`, lọc/phân trang `BaseResponse::dataTable`, validate
 *   provider/model khớp nhau và không lộ `api_key`.
 * - Bảo vệ Agent hệ thống (`is_system = true` cấm đổi `code`, cấm `DELETE`)
 *   và nhân bản nhanh (`duplicate`).
 * - Endpoint `/tools`, `/agents/options`, `/agents/sync-presets`.
 * - Chạy `POST /agents/{id}/run` cả 2 chế độ `sync` (`200`) và `async` (`202`),
 *   cùng `GET /agents/{id}/executions` & `GET /executions/{id|task_run_id}`.
 * =====================================================================
 */
class AiAgentStudioHttpTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/admin/ai-agent-studio';

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['agent.view', 'agent.create', 'agent.manage', 'agent.execute'] as $perm) {
            Permission::findOrCreate($perm, 'admin');
        }
    }

    private function admin(array $perms): User
    {
        $u = User::create([
            'name' => 'Admin Studio',
            'email' => 'studio_' . uniqid() . '@makerting.local',
            'password' => Hash::make('secret12345'),
        ]);

        if ($perms !== []) {
            $u->givePermissionTo($perms);
        }

        return $u;
    }

    private function authHeader(User $user): array
    {
        return ['Authorization' => 'Bearer ' . $user->createToken('studio-test')->plainTextToken];
    }

    private function seedProviderAndModel(string $key = 'openai-http'): array
    {
        /** @var CredentialVault $vault */
        $vault = app(CredentialVault::class);

        $provider = AiProvider::create([
            'key' => $key,
            'name' => 'Provider ' . $key,
            'kind' => AiProvider::KIND_OFFICIAL,
            'driver' => AiProvider::DRIVER_OPENAI,
            'base_url' => 'https://api.openai.com/v1',
            'api_key_encrypted' => $vault->encrypt('sk-secret-http-999'),
            'is_active' => true,
        ]);

        $model = AiModel::create([
            'ai_provider_id' => $provider->id,
            'remote_model_id' => 'gpt-4o-mini',
            'label' => 'GPT-4o Mini',
            'capabilities_json' => [AiModel::CAP_TEXT_GENERATION, AiModel::CAP_TOOL_CALLING],
            'pricing_json' => ['input_per_mtok' => 0.15, 'output_per_mtok' => 0.60],
            'is_enabled' => true,
            'is_available' => true,
        ]);

        return [$provider, $model];
    }

    public function test_unauthenticated_requests_return_401(): void
    {
        $this->getJson(self::BASE . '/agents')->assertStatus(401);
        $this->getJson(self::BASE . '/tools')->assertStatus(401);
        $this->postJson(self::BASE . '/agents', [])->assertStatus(401);
    }

    public function test_user_without_permissions_gets_403(): void
    {
        $noPerm = $this->authHeader($this->admin([]));
        $this->getJson(self::BASE . '/agents', $noPerm)->assertStatus(403);
        $this->getJson(self::BASE . '/tools', $noPerm)->assertStatus(403);
    }

    public function test_viewer_can_read_only_and_cannot_mutate_or_run(): void
    {
        $agent = AiAgent::create([
            'code' => 'general.perm_check',
            'name' => 'Perm Check',
            'module_scope' => AiAgent::SCOPE_GENERAL,
            'system_prompt' => 'Prompt',
            'is_active' => true,
        ]);

        $viewer = $this->authHeader($this->admin(['agent.view']));
        $this->getJson(self::BASE . '/agents', $viewer)->assertStatus(200);
        $this->getJson(self::BASE . '/agents/options', $viewer)->assertStatus(200);
        $this->getJson(self::BASE . '/tools', $viewer)->assertStatus(200);
        $this->getJson(self::BASE . "/agents/{$agent->id}", $viewer)->assertStatus(200);
        $this->getJson(self::BASE . "/agents/{$agent->id}/executions", $viewer)->assertStatus(200);

        $this->postJson(self::BASE . '/agents', [
            'code' => 'custom.denied',
            'name' => 'Denied',
            'system_prompt' => 'Test',
        ], $viewer)->assertStatus(403);
        $this->putJson(self::BASE . "/agents/{$agent->id}", ['name' => 'Nope'], $viewer)->assertStatus(403);
        $this->deleteJson(self::BASE . "/agents/{$agent->id}", [], $viewer)->assertStatus(403);
        $this->postJson(self::BASE . "/agents/{$agent->id}/duplicate", [], $viewer)->assertStatus(403);
        $this->postJson(self::BASE . '/agents/sync-presets', [], $viewer)->assertStatus(403);
        $this->postJson(self::BASE . "/agents/{$agent->id}/run", ['prompt' => 'hi'], $viewer)->assertStatus(403);
    }

    public function test_crud_filtering_and_provider_model_validation(): void
    {
        [$provider1, $model1] = $this->seedProviderAndModel('oa-1');
        [$provider2, $model2] = $this->seedProviderAndModel('oa-2');

        $headers = $this->authHeader($this->admin(['agent.view', 'agent.create', 'agent.manage']));

        // Model thuộc provider khác -> 422.
        $this->postJson(self::BASE . '/agents', [
            'code' => 'blog.bad_pair',
            'name' => 'Bad Pair',
            'system_prompt' => 'Hello',
            'ai_provider_id' => $provider1->id,
            'ai_model_id' => $model2->id,
        ], $headers)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['ai_model_id']);

        // Tạo hợp lệ -> 201.
        $createResp = $this->postJson(self::BASE . '/agents', [
            'code' => 'blog.seo_helper',
            'name' => 'Trợ lý Blog SEO',
            'module_scope' => AiAgent::SCOPE_BLOG,
            'description' => 'Hỗ trợ viết bài chuẩn SEO',
            'system_prompt' => 'Bạn là chuyên gia SEO.',
            'ai_provider_id' => $provider1->id,
            'ai_model_id' => $model1->id,
            'temperature' => 0.5,
            'max_steps' => 8,
            'max_tokens' => 3000,
            'enabled_tools_json' => ['media.search', 'media.search'],
        ], $headers)
            ->assertStatus(201)
            ->assertJsonPath('data.code', 'blog.seo_helper')
            ->assertJsonPath('data.slug', 'tro-ly-blog-seo')
            ->assertJsonPath('data.is_system', false)
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.enabled_tools_json', ['media.search']);

        // Không được lộ API key trong response.
        $this->assertStringNotContainsString('sk-secret-http-999', (string) $createResp->getContent());

        $agentId = $createResp->json('data.id');

        // Trùng code -> 422.
        $this->postJson(self::BASE . '/agents', [
            'code' => 'blog.seo_helper',
            'name' => 'Duplicate Code',
            'system_prompt' => 'Prompt',
        ], $headers)->assertStatus(422)->assertJsonValidationErrors(['code']);

        // Lọc index dataTable.
        $this->getJson(self::BASE . '/agents?search=Blog&module_scope=blog&is_active=1', $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.itemsLength', 1)
            ->assertJsonPath('data.items.0.code', 'blog.seo_helper');

        // Update partial tăng version.
        $this->putJson(self::BASE . "/agents/{$agentId}", [
            'name' => 'Trợ lý Blog SEO v2',
            'temperature' => 0.7,
        ], $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.name', 'Trợ lý Blog SEO v2')
            ->assertJsonPath('data.version', 2);

        // Xóa Agent custom -> 200.
        $this->deleteJson(self::BASE . "/agents/{$agentId}", [], $headers)
            ->assertStatus(200);

        $this->assertDatabaseMissing('ai_agents', ['id' => $agentId]);
    }

    public function test_system_agent_is_protected_and_can_be_duplicated(): void
    {
        $systemAgent = AiAgent::create([
            'code' => 'writing.system_core',
            'name' => 'System Core Writer',
            'module_scope' => AiAgent::SCOPE_WRITING_STYLE,
            'system_prompt' => 'Prompt gốc',
            'is_system' => true,
            'is_active' => true,
        ]);

        $headers = $this->authHeader($this->admin(['agent.view', 'agent.create', 'agent.manage']));

        // Cấm đổi code của Agent hệ thống.
        $this->putJson(self::BASE . "/agents/{$systemAgent->id}", [
            'code' => 'writing.renamed',
        ], $headers)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);

        // Vẫn cho phép sửa prompt/temperature.
        $this->putJson(self::BASE . "/agents/{$systemAgent->id}", [
            'system_prompt' => 'Prompt tinh chỉnh',
            'temperature' => 0.3,
        ], $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.system_prompt', 'Prompt tinh chỉnh');

        // Cấm xóa cứng Agent hệ thống.
        $this->deleteJson(self::BASE . "/agents/{$systemAgent->id}", [], $headers)
            ->assertStatus(422);

        $this->assertDatabaseHas('ai_agents', ['id' => $systemAgent->id]);

        // Nhân bản thành Agent custom mới (is_system = false).
        $this->postJson(self::BASE . "/agents/{$systemAgent->id}/duplicate", [], $headers)
            ->assertStatus(201)
            ->assertJsonPath('data.code', 'writing.system_core_copy')
            ->assertJsonPath('data.is_system', false);
    }

    public function test_tools_options_and_sync_presets_endpoints(): void
    {
        app(AgentToolRegistryContract::class)->register(new class implements StudioToolContract
        {
            public function key(): string { return 'media.http_search'; }
            public function module(): string { return 'media'; }
            public function label(): string { return 'Tìm Media HTTP'; }
            public function description(): string { return 'Tìm tài nguyên media'; }
            public function requiredPermission(): ?string { return 'media.view'; }
            public function toSdkTool(AgentExecutionContextContract $context): Tool
            {
                return new class implements Tool
                {
                    public function description(): Stringable|string { return 'Search'; }
                    public function handle(ToolRequest $request): Stringable|string { return '[]'; }
                    public function schema(JsonSchema $schema): array { return []; }
                };
            }
        });

        app(AgentPresetRegistry::class)->register(new class implements AgentPresetContract
        {
            public function code(): string { return 'writing.http_preset'; }
            public function moduleScope(): string { return AiAgent::SCOPE_WRITING_STYLE; }
            public function definition(): array
            {
                return [
                    'name' => 'HTTP Preset Agent',
                    'system_prompt' => 'Prompt preset HTTP',
                    'enabled_tools_json' => ['media.http_search'],
                ];
            }
        });

        $headers = $this->authHeader($this->admin(['agent.view', 'agent.manage']));

        $this->getJson(self::BASE . '/tools', $headers)
            ->assertStatus(200)
            ->assertJsonFragment(['key' => 'media.http_search', 'module' => 'media']);

        $expectedPresetsTotal = count(app(AgentPresetRegistry::class)->all());

        $this->postJson(self::BASE . '/agents/sync-presets', [], $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.created', $expectedPresetsTotal);

        $this->getJson(self::BASE . '/agents/options', $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.summary.total', $expectedPresetsTotal)
            ->assertJsonPath('data.summary.system', $expectedPresetsTotal)
            ->assertJsonFragment(['code' => 'writing.http_preset']);
    }

    public function test_run_sync_async_and_execution_history_endpoints(): void
    {
        $this->seedProviderAndModel('openai-run-http');

        $agent = AiAgent::create([
            'code' => 'social.post_assistant',
            'name' => 'Social Post Assistant',
            'module_scope' => AiAgent::SCOPE_SOCIAL,
            'system_prompt' => 'Viết caption mạng xã hội.',
            'is_active' => true,
        ]);

        $headers = $this->authHeader($this->admin(['agent.view', 'agent.execute']));

        // 1. Chạy sync -> 200.
        DynamicStudioAgent::fake(['Caption sync hoàn chỉnh!']);

        $syncResp = $this->postJson(self::BASE . "/agents/{$agent->id}/run", [
            'prompt' => 'Viết caption ra mắt tính năng mới',
            'mode' => 'sync',
        ], $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.text', 'Caption sync hoàn chỉnh!')
            ->assertJsonPath('data.agent_code', 'social.post_assistant');

        $syncExecId = $syncResp->json('data.execution_id');
        $this->assertNotEmpty($syncExecId);

        // Xem chi tiết execution theo execution_id -> 200 kèm usage và compiled_prompt_json đầy đủ.
        $detailResp = $this->getJson(self::BASE . "/executions/{$syncExecId}", $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.id', $syncExecId)
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.has_compiled_prompt', true)
            ->assertJsonPath('data.compiled_prompt_json.user_prompt', 'Viết caption ra mắt tính năng mới')
            ->assertJsonPath('data.usage.provider', 'openai-run-http');
        $this->assertStringContainsString(
            'Viết caption mạng xã hội.',
            (string) $detailResp->json('data.compiled_prompt_json.system_instructions'),
        );

        // 2. Chạy async qua TaskCenter -> 202 Accepted.
        DynamicStudioAgent::fake(['Caption async từ Queue Job!']);

        $asyncResp = $this->postJson(self::BASE . "/agents/{$agent->id}/run", [
            'prompt' => 'Chạy nền tạo bộ caption',
            'mode' => 'async',
        ], $headers)
            ->assertStatus(202)
            ->assertJsonPath('data.agent_code', 'social.post_assistant');

        $taskRunId = $asyncResp->json('data.task_run_id');
        $this->assertNotEmpty($taskRunId);

        // Tra cứu execution bằng chính task_run_id -> 200.
        $this->getJson(self::BASE . "/executions/{$taskRunId}", $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.task_run_id', $taskRunId)
            ->assertJsonPath('data.output_text', 'Caption async từ Queue Job!');

        // Danh sách executions của Agent -> có đủ 2 lượt chạy, có cờ has_compiled_prompt và không phình payload list.
        $listResp = $this->getJson(self::BASE . "/agents/{$agent->id}/executions", $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.itemsLength', 2)
            ->assertJsonPath('data.items.0.has_compiled_prompt', true);
        $this->assertArrayNotHasKey('compiled_prompt_json', $listResp->json('data.items.0'));

        // Execution không tồn tại -> 404.
        $this->getJson(self::BASE . '/executions/00000000-0000-0000-0000-000000000000', $headers)
            ->assertStatus(404);

        // Chạy Agent đã bị tắt -> 422.
        $agent->update(['is_active' => false]);
        $this->postJson(self::BASE . "/agents/{$agent->id}/run", [
            'prompt' => 'Chạy khi đang tắt',
            'mode' => 'sync',
        ], $headers)
            ->assertStatus(422)
            ->assertJsonPath('meta.error_code', 'agent_inactive');
    }
}
