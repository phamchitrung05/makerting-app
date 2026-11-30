<?php

namespace Modules\CoreAi\Tests\Feature;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Ai\AiManager;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Events\AgentFailed;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Events\StepCompleted;
use Laravel\Ai\Events\ToolInvoked;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Promptable;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Tools\Request as ToolRequest;
use Modules\Core\Services\CredentialVault;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\CoreAi\Http\Controllers\AiModelController;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Models\AiProvider;
use Modules\CoreAi\Models\AiRun;
use Modules\CoreAi\Models\AiRunStep;
use Modules\CoreAi\Services\LaravelAiProviderBridge;
use Modules\CoreAi\Services\LaravelAiTelemetryContext;
use Modules\CoreAi\Services\ModelResolver;
use Modules\TaskCenter\Models\AiUsageLog;
use RuntimeException;
use Stringable;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử tích hợp Giai đoạn 1 (CoreAi ↔ Laravel AI SDK).
 * =====================================================================
 *
 * Xác minh toàn bộ hợp đồng tầng 1 sau khi cài `laravel/ai`:
 * - Capability `CAP_TOOL_CALLING` + fallback text/structured ở `ModelResolver`.
 * - Map cấu hình `AiProvider` → SDK (`openai`, `gemini`, `anthropic`, compat),
 *   kèm chặn SSRF và từ chối driver không phải LLM.
 * - Thực thi `LaravelAiProviderBridge::promptAgent()` với `Agent::fake()`,
 *   kiểm tra telemetry `AiRun` / `AiRunStep` / `AiUsageLog` + không lộ API key.
 * - Xoay vòng multi-key qua `Http::fake()` (401/429 ở key chính → key phụ)
 *   và đảm bảo `AiManager::flushState()` dọn on-demand provider.
 * =====================================================================
 */
class LaravelAiBridgeTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        app(LaravelAiTelemetryContext::class)->flush();
        parent::tearDown();
    }

    /**
     * CHỨC NĂNG: `ModelResolver::resolveForAgent()` ưu tiên `tool_calling`
     * và fallback sạch sang `text_generation` / `structured_output`.
     */
    public function test_resolve_for_agent_prioritizes_tool_calling_and_falls_back_cleanly(): void
    {
        $provider = $this->createProvider('openai-main', AiProvider::DRIVER_OPENAI);

        $textOnly = $this->createModel($provider, 'gpt-4o-mini-text', [
            AiModel::CAP_TEXT_GENERATION,
        ], ['input_per_mtok' => 0.10, 'output_per_mtok' => 0.20]);

        $imageOnly = $this->createModel($provider, 'gpt-image-1', [
            AiModel::CAP_IMAGE_GENERATION,
        ]);

        /** @var ModelResolver $resolver */
        $resolver = app(ModelResolver::class);

        // Chưa có model nào tick tool_calling -> fallback sang text_generation.
        $fallback = $resolver->resolveForAgent();
        $this->assertSame($textOnly->id, $fallback->model->id);

        // Khi có model tick tool_calling -> ưu tiên model tool_calling (dù giá cao hơn textOnly).
        $toolModel = $this->createModel($provider, 'gpt-4o-tools', [
            AiModel::CAP_TEXT_GENERATION,
            AiModel::CAP_TOOL_CALLING,
        ], ['input_per_mtok' => 5.0, 'output_per_mtok' => 15.0]);

        $preferred = $resolver->resolveForAgent();
        $this->assertSame($toolModel->id, $preferred->model->id);

        // Hint rõ model image-only không hỗ trợ Agent -> ném unsupported.
        $this->expectException(AiGatewayException::class);
        $resolver->resolveForAgent('openai-main', $imageOnly->remote_model_id);
    }

    /**
     * CHỨC NĂNG: `resolveForAgent(structured: true)` fallback qua `structured_output`
     * trước `text_generation` khi không có `tool_calling`.
     */
    public function test_resolve_for_agent_structured_prefers_structured_capability(): void
    {
        $provider = $this->createProvider('openai-struct', AiProvider::DRIVER_OPENAI);

        $this->createModel($provider, 'cheap-plain-text', [
            AiModel::CAP_TEXT_GENERATION,
        ], ['input_per_mtok' => 0.05, 'output_per_mtok' => 0.10]);

        $structuredModel = $this->createModel($provider, 'gpt-4o-structured', [
            AiModel::CAP_TEXT_GENERATION,
            AiModel::CAP_STRUCTURED_OUTPUT,
        ], ['input_per_mtok' => 1.00, 'output_per_mtok' => 2.00]);

        /** @var ModelResolver $resolver */
        $resolver = app(ModelResolver::class);
        $resolved = $resolver->resolveForAgent(structured: true);

        $this->assertSame($structuredModel->id, $resolved->model->id);
    }

    /**
     * CHỨC NĂNG: `AiModel::CAPABILITIES` và API capabilities trả về `tool_calling`.
     */
    public function test_ai_model_exposes_tool_calling_capability(): void
    {
        $this->assertContains(AiModel::CAP_TOOL_CALLING, AiModel::CAPABILITIES);
        $this->assertSame('tool_calling', AiModel::CAP_TOOL_CALLING);

        $payload = app(AiModelController::class)->capabilities()->getData(true);
        $values = array_column($payload['data'] ?? $payload['capabilities'] ?? [], 'value');
        $this->assertContains('tool_calling', $values);
    }

    /**
     * CHỨC NĂNG: `mapProviderConfig()` chuyển đúng driver & chặn SSRF / driver không hợp lệ.
     */
    public function test_map_provider_config_validates_drivers_and_blocks_ssrf(): void
    {
        /** @var LaravelAiProviderBridge $bridge */
        $bridge = app(LaravelAiProviderBridge::class);

        $openai = $this->createProvider('oa', AiProvider::DRIVER_OPENAI, 'https://api.openai.com/v1');
        $mappedOa = $bridge->mapProviderConfig($openai, 'sk-test-1', 'rt_oa');
        $this->assertSame([
            'driver' => 'openai',
            'key' => 'sk-test-1',
            'url' => 'https://api.openai.com/v1',
            'name' => 'rt_oa',
        ], $mappedOa);

        $compat = $this->createProvider('openrouter', AiProvider::DRIVER_OPENAI_COMPATIBLE, 'https://openrouter.ai/api/v1/');
        $mappedCompat = $bridge->mapProviderConfig($compat, 'sk-or-1');
        $this->assertSame('openai-compatible', $mappedCompat['driver']);
        $this->assertSame('https://openrouter.ai/api/v1', $mappedCompat['url']);

        $anthropicCompat = $this->createProvider('anth-gw', AiProvider::DRIVER_ANTHROPIC_COMPATIBLE, 'https://gateway.example.com/anthropic');
        $mappedAnth = $bridge->mapProviderConfig($anthropicCompat, 'sk-anth-1');
        $this->assertSame('anthropic', $mappedAnth['driver']);
        $this->assertSame('https://gateway.example.com/anthropic/v1', $mappedAnth['url']);
        $this->assertFalse($mappedAnth['use_native_structured_output']);

        $anthropicV1 = $this->createProvider('anth-v1', AiProvider::DRIVER_ANTHROPIC_COMPATIBLE, 'https://gateway.example.com/v1/');
        $mappedAnthV1 = $bridge->mapProviderConfig($anthropicV1, 'sk-anth-2');
        $this->assertSame('https://gateway.example.com/v1', $mappedAnthV1['url']);
        $this->assertFalse($mappedAnthV1['use_native_structured_output']);

        // Chặn driver audio/video không dùng cho LLM Agent.
        $eleven = $this->createProvider('eleven', AiProvider::DRIVER_ELEVENLABS, 'https://api.elevenlabs.io/v1');
        try {
            $bridge->mapProviderConfig($eleven, 'sk-eleven');
            $this->fail('Phải chặn driver elevenlabs.');
        } catch (AiGatewayException $e) {
            $this->assertSame('unsupported', $e->errorCode());
        }

        // Chặn SSRF loopback/metadata URL.
        $ssrfProvider = $this->createProvider('ssrf-gw', AiProvider::DRIVER_OPENAI_COMPATIBLE, 'http://127.0.0.1:8080/v1');
        $this->expectException(\Throwable::class);
        $bridge->mapProviderConfig($ssrfProvider, 'sk-local');
    }

    /**
     * CHỨC NĂNG: `promptAgent()` kết hợp `Agent::fake()` và tự động ghi `AiRun` + `AiUsageLog`
     * mà không để lộ `api_key` vào DB.
     */
    public function test_prompt_agent_with_fake_records_telemetry_without_leaking_secrets(): void
    {
        $secretKey = 'sk-super-secret-do-not-leak-999';
        $provider = $this->createProvider('openai-fake-test', AiProvider::DRIVER_OPENAI, 'https://api.openai.com/v1', $secretKey);
        $model = $this->createModel($provider, 'gpt-4o-tools', [
            AiModel::CAP_TEXT_GENERATION,
            AiModel::CAP_TOOL_CALLING,
        ], ['input_per_mtok' => 2.5, 'output_per_mtok' => 10.0]);

        TestBridgeAgent::fake(['Xin chào từ Agent giả lập!']);

        /** @var LaravelAiProviderBridge $bridge */
        $bridge = app(LaravelAiProviderBridge::class);
        $agent = new TestBridgeAgent();

        $response = $bridge->promptAgent($agent, 'Hãy tóm tắt chiến dịch', [
            'module' => 'writing_style',
            'operation' => 'analyze_tone',
            'providerKey' => $provider->key,
            'modelId' => $model->remote_model_id,
        ]);

        $this->assertSame('Xin chào từ Agent giả lập!', $response->text);
        TestBridgeAgent::assertPrompted('Hãy tóm tắt chiến dịch');

        $run = $bridge->lastRun();
        $this->assertNotNull($run);
        $this->assertSame('writing_style', $run->module);
        $this->assertSame('analyze_tone', $run->operation);
        $this->assertSame('ready', $run->status);
        $this->assertSame(100, $run->progress);
        $this->assertSame($provider->key, $run->connection_snapshot_json['provider_key']);
        $this->assertSame($model->remote_model_id, $run->connection_snapshot_json['remote_model_id']);

        // Bảo mật: secret API key tuyệt đối không được phép xuất hiện ở bất kỳ JSON cột nào.
        $serializedRun = json_encode($run->toArray());
        $this->assertStringNotContainsString($secretKey, (string) $serializedRun);

        $usageLog = AiUsageLog::query()->where('ai_run_id', $run->id)->first();
        $this->assertNotNull($usageLog);
        $this->assertSame($provider->key, $usageLog->provider);
        $this->assertSame($model->remote_model_id, $usageLog->model);
        $this->assertSame(AiUsageLog::CAP_TEXT, $usageLog->capability);
    }

    /**
     * CHỨC NĂNG: TelemetrySubscriber ghi đủ `AiRunStep` (step + tool) + USD cost
     * và đánh dấu `failed` khi nhận `AgentFailed`.
     */
    public function test_telemetry_subscriber_records_steps_tools_usage_and_failures(): void
    {
        $provider = $this->createProvider('anthropic-tel', AiProvider::DRIVER_ANTHROPIC, 'https://api.anthropic.com/v1', 'sk-ant-secret');
        $model = $this->createModel($provider, 'claude-sonnet-4', [
            AiModel::CAP_TEXT_GENERATION,
            AiModel::CAP_TOOL_CALLING,
        ], ['input_per_mtok' => 3.0, 'output_per_mtok' => 15.0]);

        /** @var LaravelAiTelemetryContext $ctx */
        $ctx = app(LaravelAiTelemetryContext::class);
        /** @var LaravelAiProviderBridge $bridge */
        $bridge = app(LaravelAiProviderBridge::class);
        $sdkProvider = $bridge->buildProvider($provider, 'sk-ant-secret', 'rt_tel_1');
        $resolved = $bridge->resolveForAgent($provider->key, $model->remote_model_id);

        $ctx->registerRuntimeProvider('rt_tel_1', [
            'resolved' => $resolved,
            'key_index' => 0,
            'connection_snapshot' => $resolved->connectionSnapshot(),
        ]);

        $agent = new TestBridgeAgent();
        $invocationId = (string) Str::uuid();
        $prompt = new AgentPrompt(
            agent: $agent,
            prompt: 'Chạy 1 tool tìm kiếm',
            attachments: [],
            provider: $sdkProvider,
            model: $model->remote_model_id,
            timeout: 60,
        );

        /** @var Dispatcher $events */
        $events = app(Dispatcher::class);

        $ctx->withContext([
            'module' => 'ai_studio',
            'operation' => 'research_brief',
            'session_id' => (string) Str::uuid(),
        ], function () use ($events, $invocationId, $prompt, $agent, $sdkProvider, $model): void {
            $events->dispatch(new PromptingAgent($invocationId, $prompt));

            $stepResponse = new StepResponse(
                text: 'Đã hoàn thành',
                toolCalls: [],
                finishReason: FinishReason::Stop,
                usage: new TextUsage(inputTokens: 1_000_000, outputTokens: 200_000),
                meta: new Meta(provider: $sdkProvider->name(), model: $model->remote_model_id),
            );

            $events->dispatch(new ToolInvoked(
                invocationId: $invocationId,
                toolInvocationId: 'call_1',
                agent: $agent,
                tool: new TestEchoTool(),
                arguments: ['query' => 'marketing trend'],
                result: 'Kết quả ok',
                time: 42.3,
            ));

            $events->dispatch(new StepCompleted(
                invocationId: $invocationId,
                stepNumber: 1,
                agent: $agent,
                provider: $sdkProvider,
                model: $model->remote_model_id,
                isFinalStep: true,
                response: $stepResponse,
                time: 120.4,
            ));

            $finalResponse = new AgentResponse(
                $invocationId,
                'Đã hoàn thành',
                new TextUsage(inputTokens: 1_000_000, outputTokens: 200_000),
                new Meta(provider: $sdkProvider->name(), model: $model->remote_model_id),
            );

            $events->dispatch(new AgentPrompted($invocationId, $prompt, $finalResponse));
        });

        $run = AiRun::query()->find($invocationId);
        $this->assertNotNull($run);
        $this->assertSame('ready', $run->status);
        $this->assertSame('ai_studio', $run->module);

        $steps = AiRunStep::query()->where('ai_run_id', $run->id)->get()->keyBy('step_key');
        $this->assertTrue($steps->has('step_1'));
        $this->assertTrue($steps->has('tool_TestEchoTool'));
        $this->assertSame(42, $steps->get('tool_TestEchoTool')->latency_ms);
        $this->assertSame(120, $steps->get('step_1')->latency_ms);

        $usage = AiUsageLog::query()->where('ai_run_id', $run->id)->first();
        $this->assertNotNull($usage);
        $this->assertSame(1_000_000, (int) $usage->input_units);
        $this->assertSame(200_000, (int) $usage->output_units);
        // 1M * $3.0 + 0.2M * $15.0 = $6.00 USD
        $this->assertEqualsWithDelta(6.0, (float) $usage->estimated_cost_usd, 0.0001);

        // Kiểm tra nhánh AgentFailed.
        $failedId = (string) Str::uuid();
        $events->dispatch(new PromptingAgent($failedId, $prompt));
        $events->dispatch(new AgentFailed($failedId, $prompt, new RuntimeException('Upstream broken')));

        $failedRun = AiRun::query()->find($failedId);
        $this->assertNotNull($failedRun);
        $this->assertSame('failed', $failedRun->status);
        $this->assertSame('provider_error', $failedRun->error_code);
        $this->assertStringContainsString('Upstream broken', (string) $failedRun->error_message);
    }

    /**
     * CHỨC NĂNG: Multi-key rotation thử key phụ khi key chính lỗi 401/429
     * và dọn on-demand provider sau khi chạy xong.
     */
    public function test_prompt_agent_rotates_extra_keys_and_flushes_state(): void
    {
        $badKey = 'sk-bad-primary-key';
        $goodKey = 'sk-good-backup-key';

        $provider = $this->createProvider(
            'openai-rot',
            AiProvider::DRIVER_OPENAI,
            'https://api.openai.com/v1',
            $badKey,
            [$goodKey]
        );
        $model = $this->createModel($provider, 'gpt-4o-mini', [
            AiModel::CAP_TEXT_GENERATION,
            AiModel::CAP_TOOL_CALLING,
        ]);

        Http::fake(function (HttpRequest $request) use ($badKey) {
            if ($request->hasHeader('Authorization', 'Bearer ' . $badKey)) {
                return Http::response([
                    'error' => [
                        'message' => 'Incorrect API key provided',
                        'type' => 'invalid_request_error',
                        'code' => 'invalid_api_key',
                    ],
                ], 401);
            }

            return Http::response([
                'id' => 'resp_ok_123',
                'object' => 'response',
                'status' => 'completed',
                'model' => 'gpt-4o-mini',
                'output' => [
                    [
                        'id' => 'msg_1',
                        'type' => 'message',
                        'status' => 'completed',
                        'role' => 'assistant',
                        'content' => [
                            [
                                'type' => 'output_text',
                                'text' => 'Key backup hoạt động tốt!',
                                'annotations' => [],
                            ],
                        ],
                    ],
                ],
                'usage' => [
                    'input_tokens' => 12,
                    'output_tokens' => 6,
                    'total_tokens' => 18,
                ],
            ], 200);
        });

        /** @var LaravelAiProviderBridge $bridge */
        $bridge = app(LaravelAiProviderBridge::class);
        $response = $bridge->promptAgent(new TestBridgeAgent(), 'Test failover key', [
            'providerKey' => $provider->key,
            'modelId' => $model->remote_model_id,
            'module' => 'core_ai',
            'operation' => 'key_rotation_test',
        ]);

        $this->assertSame('Key backup hoạt động tốt!', $response->text);

        // Run cuối cùng phải thành công ở key_index = 1 và không lộ key.
        $lastRun = $bridge->lastRun();
        $this->assertNotNull($lastRun);
        $this->assertSame('ready', $lastRun->status);
        $this->assertSame(1, $lastRun->connection_snapshot_json['key_index']);
        $this->assertStringNotContainsString($badKey, (string) json_encode($lastRun->toArray()));
        $this->assertStringNotContainsString($goodKey, (string) json_encode($lastRun->toArray()));

        // Run đầu tiên ứng với key 0 phải lưu lịch sử failed auth.
        $failedRun = AiRun::query()->where('module', 'core_ai')->where('status', 'failed')->first();
        $this->assertNotNull($failedRun);
        $this->assertSame('auth', $failedRun->error_code);

        // Kiểm tra AiManager đã được flushState() — không giữ instance/config on-demand cũ.
        $ai = app(AiManager::class);
        $ref = new \ReflectionClass($ai);
        $prop = $ref->getProperty('onDemandProviders');
        $this->assertSame([], $prop->getValue($ai));
    }

    /**
     * CHỨC NĂNG: Multi-key rotation thử key phụ khi key chính gặp HTTP 429 (rate limit).
     */
    public function test_prompt_agent_rotates_extra_keys_on_rate_limit_429(): void
    {
        $rateLimitedKey = 'sk-rate-limited-primary';
        $goodKey = 'sk-good-backup-429';
        $provider429 = $this->createProvider(
            'openai-rot-429',
            AiProvider::DRIVER_OPENAI,
            'https://api.openai.com/v1',
            $rateLimitedKey,
            [$goodKey]
        );
        $this->createModel($provider429, 'gpt-4o-mini', [
            AiModel::CAP_TEXT_GENERATION,
            AiModel::CAP_TOOL_CALLING,
        ]);

        Http::fake(function (HttpRequest $request) use ($rateLimitedKey) {
            if ($request->hasHeader('Authorization', 'Bearer ' . $rateLimitedKey)) {
                return Http::response([
                    'error' => ['message' => 'Rate limit exceeded', 'type' => 'rate_limit_error'],
                ], 429);
            }

            return Http::response([
                'id' => 'resp_ok_429_fallback',
                'object' => 'response',
                'status' => 'completed',
                'model' => 'gpt-4o-mini',
                'output' => [[
                    'id' => 'msg_2',
                    'type' => 'message',
                    'status' => 'completed',
                    'role' => 'assistant',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => 'Xoay vòng 429 thành công!',
                        'annotations' => [],
                    ]],
                ]],
                'usage' => ['input_tokens' => 8, 'output_tokens' => 4, 'total_tokens' => 12],
            ], 200);
        });

        /** @var LaravelAiProviderBridge $bridge */
        $bridge = app(LaravelAiProviderBridge::class);
        $resp429 = $bridge->promptAgent(new TestBridgeAgent(), 'Test 429 failover', [
            'providerKey' => $provider429->key,
            'modelId' => 'gpt-4o-mini',
            'module' => 'core_ai',
            'operation' => 'key_rotation_429',
        ]);
        $this->assertSame('Xoay vòng 429 thành công!', $resp429->text);
        $this->assertSame(1, $bridge->lastRun()?->connection_snapshot_json['key_index']);
    }

    protected function createProvider(
        string $key,
        string $driver,
        string $baseUrl = 'https://api.openai.com/v1',
        string $apiKey = 'sk-test-default',
        array $extraKeys = [],
    ): AiProvider {
        /** @var CredentialVault $vault */
        $vault = app(CredentialVault::class);

        return AiProvider::create([
            'key' => $key,
            'name' => 'Provider ' . $key,
            'kind' => str_contains($driver, 'compatible') ? AiProvider::KIND_GATEWAY : AiProvider::KIND_OFFICIAL,
            'driver' => $driver,
            'base_url' => $baseUrl,
            'api_key_encrypted' => $vault->encrypt($apiKey),
            'extra_keys_json' => array_map(fn (string $k): string => $vault->encrypt($k), $extraKeys),
            'request_timeout' => 30,
            'is_active' => true,
        ]);
    }

    protected function createModel(
        AiProvider $provider,
        string $remoteId,
        array $capabilities,
        ?array $pricing = null,
    ): AiModel {
        return AiModel::create([
            'ai_provider_id' => $provider->id,
            'remote_model_id' => $remoteId,
            'label' => $remoteId,
            'capabilities_json' => $capabilities,
            'pricing_json' => $pricing,
            'is_enabled' => true,
            'is_available' => true,
        ]);
    }
}

class TestBridgeAgent implements Agent
{
    use Promptable;

    public function instructions(): Stringable|string
    {
        return 'Bạn là trợ lý kiểm thử hệ thống CoreAi.';
    }

    /**
     * @return Message[]
     */
    public function messages(): iterable
    {
        return [];
    }

    /**
     * @return Tool[]
     */
    public function tools(): iterable
    {
        return [];
    }
}

class TestEchoTool implements Tool
{
    public function description(): Stringable|string
    {
        return 'Echo test tool.';
    }

    public function handle(ToolRequest $request): Stringable|string
    {
        return 'ok';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->required(),
        ];
    }
}
