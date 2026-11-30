<?php

namespace Modules\CoreAi\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Str;
use Laravel\Ai\AiManager;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\AgentInput;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Contracts\Providers\Provider;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\AgentResponse;
use Modules\CoreAi\DTOs\AiResolvedModelDto;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\CoreAi\Models\AiProvider;
use Modules\CoreAi\Models\AiRun;
use Modules\TaskCenter\Models\AiUsageLog;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cầu nối giữa DB CoreAi (`ai_providers`/`ai_models`)
 * và runtime `laravel/ai` (`AiManager::build()` + `Agent::prompt()`).
 * =====================================================================
 *
 * `laravel/ai` mặc định đọc provider/key tĩnh trong `config/ai.php`.
 * Project này lưu provider, base_url, model và multi-key mã hóa trong DB
 * (`Modules/CoreAi`). Bridge thực hiện:
 * - Chọn model theo năng lực Agent (`CAP_TOOL_CALLING`, fallback text/JSON).
 * - Map `AiProvider::$driver` sang driver của `laravel/ai`, ép kiểm tra
 *   SSRF qua `AiProviderClient::assertUrlAllowed()` trước khi dựng client.
 * - Dựng on-demand provider qua `AiManager::build()` và xoay vòng toàn bộ
 *   `allKeys()` khi gặp lỗi xác thực/rate-limit/quá tải (401/403/429/529).
 * - Đẩy ngữ cảnh vào `LaravelAiTelemetryContext` để `TelemetrySubscriber`
 *   tự động ghi `ai_runs`, `ai_run_steps`, `ai_usage_logs`.
 * - Gọi `AiManager::flushState()` trong `finally` để không rò API key
 *   trong bộ nhớ PHP worker / Octane / Queue.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - resolveForAgent()   : chọn model+provider tối ưu cho Agent.
 * - mapProviderConfig() : validate SSRF + chuyển AiProvider sang mảng SDK.
 * - buildProvider()     : dựng runtime Provider qua AiManager::build().
 * - promptAgent()       : chạy Agent kèm telemetry, multi-key rotation & cleanup.
 * - lastRun()           : lấy AiRun gần nhất tạo qua bridge.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Agent (`Laravel\Ai\Contracts\Agent`), prompt, options module.
 * - OUTPUT: `AgentResponse` của `laravel/ai` (kèm telemetry tự động ở DB).
 * =====================================================================
 */
class LaravelAiProviderBridge
{
    public function __construct(
        protected ModelResolver $resolver,
        protected AiProviderClient $providerClient,
        protected LaravelAiTelemetryContext $telemetry,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Chọn cặp provider+model DB phù hợp để chạy AI Agent.
     * =====================================================================
     * INPUT: ?providerKey, ?modelId, bool $structured.
     * OUTPUT: AiResolvedModelDto.
     * EXCEPTION: AiGatewayException::unsupported nếu không có model khả dụng.
     * =====================================================================
     */
    public function resolveForAgent(
        ?string $providerKey = null,
        ?string $modelId = null,
        bool $structured = false,
        bool $requiresVision = false,
    ): AiResolvedModelDto {
        return $this->resolver->resolveForAgent($providerKey, $modelId, $structured, $requiresVision);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuyển cấu hình DB `AiProvider` sang mảng cho `Ai::build()`.
     * =====================================================================
     * INPUT: AiProvider, key plaintext, ?runtimeName.
     * OUTPUT: array config hợp lệ cho `Laravel\Ai\AiManager::build()`.
     * SIDE EFFECT: gọi `AiProviderClient::assertUrlAllowed()` nếu có base_url.
     * EXCEPTION: AiGatewayException nếu driver không hỗ trợ hoặc URL không an toàn.
     * =====================================================================
     */
    public function mapProviderConfig(
        AiProvider $provider,
        string $apiKey,
        ?string $runtimeName = null,
    ): array {
        $sdkDriver = match ($provider->driver) {
            AiProvider::DRIVER_OPENAI => 'openai',
            AiProvider::DRIVER_OPENAI_COMPATIBLE => 'openai-compatible',
            AiProvider::DRIVER_GEMINI => 'gemini',
            AiProvider::DRIVER_ANTHROPIC,
            AiProvider::DRIVER_ANTHROPIC_COMPATIBLE => 'anthropic',
            default => throw AiGatewayException::unsupported(
                "Driver '{$provider->driver}' của provider '{$provider->key}' không hỗ trợ chạy AI Agent.",
                ['provider' => $provider->key, 'driver' => $provider->driver]
            ),
        };

        $baseUrl = trim((string) ($provider->base_url ?? ''));
        $requiresBaseUrl = in_array($provider->driver, [
            AiProvider::DRIVER_OPENAI_COMPATIBLE,
            AiProvider::DRIVER_ANTHROPIC_COMPATIBLE,
        ], true);

        if ($requiresBaseUrl && $baseUrl === '') {
            throw AiGatewayException::withCode(
                'invalid_config',
                "Provider '{$provider->key}' (driver '{$provider->driver}') thiếu base_url hợp lệ.",
                ['provider' => $provider->key, 'driver' => $provider->driver]
            );
        }

        if ($baseUrl !== '') {
            $this->providerClient->validateEndpointUrl($baseUrl);
        }

        $config = [
            'driver' => $sdkDriver,
            'key' => $apiKey,
        ];

        if ($baseUrl !== '') {
            $normalizedUrl = rtrim($baseUrl, '/');

            // AnthropicGateway của laravel/ai nối thẳng 'messages' (không có 'v1/'),
            // trong khi AnthropicDriver cũ cho phép nhập origin (vd https://api.apikey.fan).
            // Tự bổ sung '/v1' nếu segment cuối chưa là version segment (v1, v1beta...).
            if ($sdkDriver === 'anthropic') {
                $path = (string) parse_url($normalizedUrl, PHP_URL_PATH);
                $segments = array_values(array_filter(explode('/', trim($path, '/')), static fn ($s) => $s !== ''));
                $lastSegment = $segments !== [] ? (string) end($segments) : '';
                if ($lastSegment === '' || ! preg_match('/^v\d+[a-z]*$/i', $lastSegment)) {
                    $normalizedUrl .= '/v1';
                }
            }

            $config['url'] = $normalizedUrl;
        }

        // Các proxy anthropic-compatible thường bỏ qua `output_config.format` (native structured
        // output mới của Anthropic) khiến model không nhận được schema và tự bịa tên trường.
        // Tắt cờ này để laravel/ai dùng cơ chế tool `output_structured_data` tương thích phổ quát.
        if ($provider->driver === AiProvider::DRIVER_ANTHROPIC_COMPATIBLE) {
            $config['use_native_structured_output'] = false;
        }

        if ($runtimeName !== null && $runtimeName !== '') {
            $config['name'] = $runtimeName;
        }

        return $config;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Dựng instance Provider runtime qua `AiManager::build()`.
     * =====================================================================
     * INPUT: AiProvider, apiKey, ?runtimeName. OUTPUT: Provider của `laravel/ai`.
     * =====================================================================
     */
    public function buildProvider(
        AiProvider $provider,
        string $apiKey,
        ?string $runtimeName = null,
    ): Provider {
        $config = $this->mapProviderConfig($provider, $apiKey, $runtimeName);

        return $this->aiManager()->build($config);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thực thi `Agent::prompt()` trên cấu hình provider DB.
     * =====================================================================
     * INPUT:
     * - Agent $agent : agent `laravel/ai` cần gọi.
     * - $prompt      : chuỗi hoặc input object của `laravel/ai`.
     * - array $options: module, operation, providerKey, modelId, structured,
     *                   attachments, timeout, capability, channel_group_id,
     *                   social_account_id, initiated_by, parent_id, session_id,
     *                   resolved (?AiResolvedModelDto), input_summary (array).
     * OUTPUT: AgentResponse từ `laravel/ai`.
     * SIDE EFFECT:
     * - Ghi `ai_runs`, `ai_run_steps`, `ai_usage_logs` thông qua subscriber.
     * - Xoay vòng key phụ khi key trước gặp 401/403/429/529.
     * - Flush state on-demand provider của `AiManager` khi thoát `finally`.
     * =====================================================================
     */
    public function promptAgent(
        Agent $agent,
        AgentInput|UserMessage|Decisions|string $prompt,
        array $options = [],
    ): AgentResponse {
        $structured = (bool) ($options['structured'] ?? ($agent instanceof HasStructuredOutput));

        $attachments = is_array($options['attachments'] ?? null) ? $options['attachments'] : [];
        $resolved = ($options['resolved'] ?? null) instanceof AiResolvedModelDto
            ? $options['resolved']
            : $this->resolveForAgent(
                providerKey: $options['providerKey'] ?? $options['provider_key'] ?? null,
                modelId: $options['modelId'] ?? $options['model_id'] ?? null,
                structured: $structured,
                requiresVision: (bool) ($options['requiresVision'] ?? $attachments !== []),
            );

        $keys = $this->extractKeys($resolved);
        $timeout = $options['timeout'] ?? ($resolved->provider->request_timeout ? (int) $resolved->provider->request_timeout : null);

        $scope = [
            'module' => (string) ($options['module'] ?? 'ai_agent'),
            'operation' => (string) ($options['operation'] ?? 'agent_prompt'),
            'capability' => (string) ($options['capability'] ?? AiUsageLog::CAP_TEXT),
            'channel_group_id' => $options['channelGroupId'] ?? $options['channel_group_id'] ?? null,
            'social_account_id' => $options['socialAccountId'] ?? $options['social_account_id'] ?? null,
            'initiated_by' => $options['initiatedBy'] ?? $options['initiated_by'] ?? $this->currentUserId(),
            'parent_id' => $options['parentId'] ?? $options['parent_id'] ?? null,
            'session_id' => $options['sessionId'] ?? $options['session_id'] ?? (string) Str::uuid(),
            'input_summary' => is_array($options['input_summary'] ?? null) ? $options['input_summary'] : [],
            'structured' => $structured,
        ];

        $registeredNames = [];

        try {
            return $this->telemetry->withContext($scope, function () use (
                $agent,
                $prompt,
                $attachments,
                $timeout,
                $resolved,
                $keys,
                &$registeredNames,
            ): AgentResponse {
                $totalKeys = count($keys);

                foreach ($keys as $keyIndex => $apiKey) {
                    $keyResolved = new AiResolvedModelDto(
                        $resolved->provider,
                        $resolved->model,
                        $apiKey,
                        $keyIndex,
                    );

                    $runtimeName = $this->makeRuntimeProviderName($resolved->provider->key, $keyIndex);
                    $providerInstance = $this->buildProvider($resolved->provider, $apiKey, $runtimeName);
                    $actualName = $providerInstance->name();
                    $registeredNames[] = $actualName;

                    $this->telemetry->registerRuntimeProvider($actualName, [
                        'resolved' => $keyResolved,
                        'key_index' => $keyIndex,
                        'connection_snapshot' => $keyResolved->connectionSnapshot(),
                    ]);

                    try {
                        return $agent->prompt(
                            $prompt,
                            attachments: $attachments,
                            provider: [$actualName => $resolved->model->remote_model_id],
                            model: null,
                            timeout: $timeout,
                        );
                    } catch (Throwable $e) {
                        $hasNextKey = ($keyIndex + 1) < $totalKeys;
                        if ($hasNextKey && $this->shouldRotateKey($e)) {
                            continue;
                        }

                        throw $this->mapException($e, $keyResolved);
                    }
                }

                throw AiGatewayException::auth(
                    "Provider '{$resolved->provider->key}' không còn API key khả dụng.",
                    ['provider' => $resolved->provider->key]
                );
            });
        } finally {
            $this->telemetry->unregisterRuntimeProviders($registeredNames);
            $this->aiManager()->flushState();
        }
    }

    /**
     * CHỨC NĂNG: Trả AiRun gần nhất vừa chạy qua bridge.
     * INPUT: không. OUTPUT: ?AiRun.
     */
    public function lastRun(): ?AiRun
    {
        return $this->telemetry->lastRun();
    }

    /**
     * CHỨC NĂNG: Lấy AiManager hiện hành từ container (tôn trọng Fake khi test).
     * INPUT: không. OUTPUT: AiManager.
     */
    protected function aiManager(): AiManager
    {
        return app(AiManager::class);
    }

    /**
     * CHỨC NĂNG: Gom danh sách key khả dụng theo thứ tự ưu tiên [chính, phụ...].
     * INPUT: AiResolvedModelDto. OUTPUT: string[].
     * EXCEPTION: AiGatewayException::auth nếu provider không có key nào.
     */
    protected function extractKeys(AiResolvedModelDto $resolved): array
    {
        $keys = array_values(array_filter(
            $resolved->provider->allKeys(),
            static fn ($k): bool => is_string($k) && $k !== ''
        ));

        if ($keys === [] && $resolved->apiKey !== '') {
            $keys = [$resolved->apiKey];
        }

        if ($keys === []) {
            throw AiGatewayException::auth(
                "Provider '{$resolved->provider->key}' chưa cấu hình API key.",
                ['provider' => $resolved->provider->key]
            );
        }

        return $keys;
    }

    /**
     * CHỨC NĂNG: Sinh tên runtime duy nhất cho on-demand provider (tránh trùng config tĩnh).
     * INPUT: string $providerKey, int $keyIndex. OUTPUT: string.
     */
    protected function makeRuntimeProviderName(string $providerKey, int $keyIndex): string
    {
        $safeKey = preg_replace('/[^a-zA-Z0-9_-]+/', '_', $providerKey) ?: 'provider';

        return 'coreai_' . $safeKey . '_k' . $keyIndex . '_' . Str::lower(Str::random(8));
    }

    /**
     * CHỨC NĂNG: Quyết định exception hiện tại có đáng xoay vòng sang key phụ không.
     * INPUT: Throwable $e. OUTPUT: bool.
     */
    protected function shouldRotateKey(Throwable $e): bool
    {
        if (
            $e instanceof InvalidApiKeyException
            || $e instanceof RateLimitedException
            || $e instanceof ProviderOverloadedException
        ) {
            return true;
        }

        if ($e instanceof RequestException) {
            $status = $e->response?->status();

            return in_array($status, [401, 403, 429, 503, 529], true);
        }

        return false;
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa exception của `laravel/ai` thành `AiGatewayException`.
     * INPUT: Throwable $e, AiResolvedModelDto $resolved. OUTPUT: AiGatewayException.
     */
    protected function mapException(Throwable $e, AiResolvedModelDto $resolved): AiGatewayException
    {
        if ($e instanceof AiGatewayException) {
            return $e;
        }

        $context = [
            'provider' => $resolved->provider->key,
            'driver' => $resolved->provider->driver,
            'model' => $resolved->model->remote_model_id,
            'key_index' => $resolved->keyIndex,
        ];

        $code = match (true) {
            $e instanceof RateLimitedException => 'rate_limit',
            $e instanceof InvalidApiKeyException => 'auth',
            $e instanceof ConnectionException => 'network',
            $e instanceof ProviderOverloadedException => 'provider_error',
            $e instanceof RequestException => match ($e->response?->status()) {
                401, 403 => 'auth',
                429 => 'rate_limit',
                default => 'provider_error',
            },
            $e instanceof AiException => 'provider_error',
            default => 'provider_error',
        };

        return new AiGatewayException(
            $e->getMessage() !== '' ? $e->getMessage() : "Lỗi gọi AI Agent ({$code}).",
            $code,
            $context,
            $e
        );
    }

    /**
     * CHỨC NĂNG: Lấy user id hiện tại an toàn khi chạy trong CLI/queue.
     * INPUT: không. OUTPUT: ?int.
     */
    protected function currentUserId(): ?int
    {
        $id = auth()->id();

        return $id !== null ? (int) $id : null;
    }
}
