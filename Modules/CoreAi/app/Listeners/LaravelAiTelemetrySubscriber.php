<?php

namespace Modules\CoreAi\Listeners;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Events\AgentFailed;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\AgentStreamed;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Events\StepCompleted;
use Laravel\Ai\Events\StepFailed;
use Laravel\Ai\Events\StreamingAgent;
use Laravel\Ai\Events\ToolFailed;
use Laravel\Ai\Events\ToolInvoked;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Prompts\AgentPrompt;
use Modules\CoreAi\DTOs\AiResolvedModelDto;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\CoreAi\Models\AiRun;
use Modules\CoreAi\Models\AiRunStep;
use Modules\CoreAi\Services\LaravelAiTelemetryContext;
use Modules\TaskCenter\Models\AiUsageLog;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Subscriber tự động ghi telemetry từ event `laravel/ai`.
 * =====================================================================
 *
 * Mọi Agent chạy qua `laravel/ai` đều phát các event vòng đời chuẩn
 * (PromptingAgent / StreamingAgent / StepCompleted / StepFailed /
 * ToolInvoked / ToolFailed / AgentPrompted / AgentStreamed / AgentFailed).
 *
 * Subscriber này ánh xạ các event đó sang hệ thống audit/billing sẵn có
 * của CoreAi (`ai_runs`, `ai_run_steps`) và TaskCenter (`ai_usage_logs`),
 * sử dụng ngữ cảnh từ `LaravelAiTelemetryContext` (module, operation,
 * `AiResolvedModelDto` để tính `estimated_cost_usd`) và cam kết KHÔNG
 * bao giờ ghi `api_key` hay secret vào database.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - subscribe()           : đăng ký lắng nghe 9 event vòng đời của `laravel/ai`.
 * - handlePrompting()     : tạo/mở AiRun ở trạng thái `running`.
 * - handleStreaming()     : đồng bộ vòng đời streaming như `handlePrompting`.
 * - handleStepCompleted() : ghi AiRunStep `step_<n>` trạng thái `ready`.
 * - handleStepFailed()    : ghi AiRunStep `step_<n>` trạng thái `failed`.
 * - handleToolInvoked()   : ghi AiRunStep `tool_<name>` trạng thái `ready`.
 * - handleToolFailed()    : ghi AiRunStep `tool_<name>` trạng thái `failed`.
 * - handleAgentPrompted() : hoàn tất AiRun `ready` + tạo AiUsageLog + tính USD.
 * - handleAgentStreamed() : hoàn tất stream tương tự `handleAgentPrompted`.
 * - handleAgentFailed()   : đánh dấu AiRun `failed` với error_code chuẩn hóa.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Các event `Laravel\Ai\Events\*` kèm `LaravelAiTelemetryContext`.
 * - OUTPUT: Bản ghi `ai_runs`, `ai_run_steps`, `ai_usage_logs` đồng bộ.
 * =====================================================================
 */
class LaravelAiTelemetrySubscriber
{
    public function __construct(
        protected LaravelAiTelemetryContext $telemetry,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký toàn bộ listener với Laravel Event Dispatcher.
     * =====================================================================
     * INPUT: Dispatcher $events.
     * OUTPUT: array<class-string, string> map event -> method.
     * =====================================================================
     */
    public function subscribe(Dispatcher $events): array
    {
        return [
            PromptingAgent::class => 'handlePrompting',
            StreamingAgent::class => 'handleStreaming',
            StepCompleted::class => 'handleStepCompleted',
            StepFailed::class => 'handleStepFailed',
            ToolInvoked::class => 'handleToolInvoked',
            ToolFailed::class => 'handleToolFailed',
            AgentPrompted::class => 'handleAgentPrompted',
            AgentStreamed::class => 'handleAgentStreamed',
            AgentFailed::class => 'handleAgentFailed',
        ];
    }

    /**
     * CHỨC NĂNG: Bắt đầu theo dõi và lưu `ai_runs` khi Agent sắp gọi LLM.
     * INPUT: PromptingAgent $event. OUTPUT: void.
     * SIDE EFFECT: tạo/cập nhật row `ai_runs` + cập nhật telemetry context.
     */
    public function handlePrompting(PromptingAgent $event): void
    {
        $this->startInvocation($event->invocationId, $event->prompt, streamed: false);
    }

    /**
     * CHỨC NĂNG: Bắt đầu theo dõi khi Agent chạy ở chế độ streaming.
     * INPUT: StreamingAgent $event. OUTPUT: void.
     */
    public function handleStreaming(StreamingAgent $event): void
    {
        $this->startInvocation($event->invocationId, $event->prompt, streamed: true);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Ghi nhận 1 step LLM trong vòng lặp tool-calling đã hoàn tất.
     * =====================================================================
     * INPUT: StepCompleted $event. OUTPUT: void.
     * SIDE EFFECT: upsert row `ai_run_steps`.
     * =====================================================================
     */
    public function handleStepCompleted(StepCompleted $event): void
    {
        $run = $this->ensureRun(
            $event->invocationId,
            $event->provider->name(),
            $event->provider->driver(),
            $event->model,
            $event->agent,
        );

        $this->telemetry->incrementStepCount($run->id);

        $stepKey = Str::limit("step_{$event->stepNumber}", 60, '');
        $inputHash = AiRunStep::hashInput([
            'invocation_id' => $event->invocationId,
            'step' => $event->stepNumber,
            'model' => $event->model,
        ]);

        AiRunStep::query()->updateOrCreate(
            [
                'ai_run_id' => $run->id,
                'step_key' => $stepKey,
                'input_hash' => $inputHash,
            ],
            [
                'status' => 'ready',
                'latency_ms' => max(0, (int) round($event->time)),
                'output_json' => [
                    'provider' => $event->response->meta->provider ?? $event->provider->name(),
                    'model' => $event->response->meta->model ?? $event->model,
                    'finish_reason' => $event->response->finishReason->value,
                    'tool_calls_count' => count($event->response->toolCalls),
                    'text_chars' => mb_strlen($event->response->text),
                ],
                'diagnostics_json' => [
                    'step_number' => $event->stepNumber,
                    'is_final_step' => $event->isFinalStep,
                    'usage' => $event->response->usage->toArray(),
                ],
            ]
        );
    }

    /**
     * CHỨC NĂNG: Ghi nhận 1 step LLM trong Agent loop bị lỗi.
     * INPUT: StepFailed $event. OUTPUT: void.
     * SIDE EFFECT: upsert row `ai_run_steps` với status='failed'.
     */
    public function handleStepFailed(StepFailed $event): void
    {
        $run = $this->ensureRun(
            $event->invocationId,
            $event->provider->name(),
            $event->provider->driver(),
            $event->model,
            $event->agent,
        );

        $stepKey = Str::limit("step_{$event->stepNumber}", 60, '');
        $inputHash = AiRunStep::hashInput([
            'invocation_id' => $event->invocationId,
            'step' => $event->stepNumber,
            'model' => $event->model,
        ]);

        AiRunStep::query()->updateOrCreate(
            [
                'ai_run_id' => $run->id,
                'step_key' => $stepKey,
                'input_hash' => $inputHash,
            ],
            [
                'status' => 'failed',
                'latency_ms' => max(0, (int) round($event->time)),
                'diagnostics_json' => [
                    'step_number' => $event->stepNumber,
                    'is_final_step' => $event->isFinalStep,
                    'error_class' => get_class($event->exception),
                    'error_message' => Str::limit($event->exception->getMessage(), 500),
                ],
            ]
        );
    }

    /**
     * CHỨC NĂNG: Ghi nhận 1 lần gọi Tool thành công vào `ai_run_steps`.
     * INPUT: ToolInvoked $event. OUTPUT: void.
     */
    public function handleToolInvoked(ToolInvoked $event): void
    {
        $run = AiRun::query()->find($this->normalizeRunId($event->invocationId));
        if ($run === null) {
            return;
        }

        $toolName = $this->resolveToolName($event->tool);
        $stepKey = Str::limit('tool_' . $toolName, 60, '');
        $inputHash = AiRunStep::hashInput([
            'invocation_id' => $event->invocationId,
            'tool_invocation_id' => $event->toolInvocationId,
            'tool' => $toolName,
            'arguments' => $event->arguments,
        ]);

        $resultText = is_string($event->result)
            ? $event->result
            : (string) json_encode($event->result);

        AiRunStep::query()->updateOrCreate(
            [
                'ai_run_id' => $run->id,
                'step_key' => $stepKey,
                'input_hash' => $inputHash,
            ],
            [
                'status' => 'ready',
                'latency_ms' => max(0, (int) round($event->time)),
                'output_json' => [
                    'tool' => $toolName,
                    'tool_invocation_id' => $event->toolInvocationId,
                    'result_chars' => mb_strlen($resultText),
                ],
                'diagnostics_json' => [
                    'argument_keys' => array_keys($event->arguments),
                ],
            ]
        );
    }

    /**
     * CHỨC NĂNG: Ghi nhận 1 lần gọi Tool thất bại vào `ai_run_steps`.
     * INPUT: ToolFailed $event. OUTPUT: void.
     */
    public function handleToolFailed(ToolFailed $event): void
    {
        $run = AiRun::query()->find($this->normalizeRunId($event->invocationId));
        if ($run === null) {
            return;
        }

        $toolName = $this->resolveToolName($event->tool);
        $stepKey = Str::limit('tool_' . $toolName, 60, '');
        $inputHash = AiRunStep::hashInput([
            'invocation_id' => $event->invocationId,
            'tool_invocation_id' => $event->toolInvocationId,
            'tool' => $toolName,
            'arguments' => $event->arguments,
        ]);

        AiRunStep::query()->updateOrCreate(
            [
                'ai_run_id' => $run->id,
                'step_key' => $stepKey,
                'input_hash' => $inputHash,
            ],
            [
                'status' => 'failed',
                'latency_ms' => max(0, (int) round($event->time)),
                'diagnostics_json' => [
                    'tool' => $toolName,
                    'tool_invocation_id' => $event->toolInvocationId,
                    'argument_keys' => array_keys($event->arguments),
                    'error_class' => get_class($event->exception),
                    'error_message' => Str::limit($event->exception->getMessage(), 500),
                ],
            ]
        );
    }

    /**
     * CHỨC NĂNG: Chốt `ai_runs` thành công và ghi `ai_usage_logs` + giá USD.
     * INPUT: AgentPrompted $event. OUTPUT: void.
     */
    public function handleAgentPrompted(AgentPrompted $event): void
    {
        $this->completeInvocation($event);
    }

    /**
     * CHỨC NĂNG: Chốt stream hoàn tất tương tự `handleAgentPrompted`.
     * INPUT: AgentStreamed $event. OUTPUT: void.
     */
    public function handleAgentStreamed(AgentStreamed $event): void
    {
        $this->completeInvocation($event);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đánh dấu `ai_runs` thất bại khi `AgentFailed` được phát.
     * =====================================================================
     * INPUT: AgentFailed $event. OUTPUT: void.
     * SIDE EFFECT: cập nhật status='failed', error_code, error_message, latency_ms.
     * =====================================================================
     */
    public function handleAgentFailed(AgentFailed $event): void
    {
        $run = $this->ensureRun(
            $event->invocationId,
            $event->prompt->provider->name(),
            $event->prompt->provider->driver(),
            $event->prompt->model,
            $event->prompt->agent,
        );

        $tracked = $this->telemetry->getInvocation($run->id);
        $ctx = $this->telemetry->resolveContext($event->prompt->provider->name());
        $resolved = ($tracked['resolved'] ?? null) instanceof AiResolvedModelDto
            ? $tracked['resolved']
            : (($ctx['resolved'] ?? null) instanceof AiResolvedModelDto ? $ctx['resolved'] : null);

        $diagnostics = array_merge(
            is_array($run->diagnostics_json) ? $run->diagnostics_json : [],
            [
                'latency_ms' => $this->elapsedMs($tracked['started_at'] ?? null),
                'key_index' => $resolved?->keyIndex ?? ($ctx['key_index'] ?? 0),
                'steps_count' => (int) ($tracked['steps_count'] ?? 0),
                'error_class' => get_class($event->exception),
            ]
        );

        $run->forceFill([
            'diagnostics_json' => $diagnostics,
        ]);

        $run->markFailed(
            Str::limit($this->classifyErrorCode($event->exception), 60, ''),
            Str::limit($event->exception->getMessage() ?: get_class($event->exception), 2000),
        );

        $this->telemetry->setLastRunId($run->id);
        $this->telemetry->forgetInvocation($run->id);
    }

    /**
     * CHỨC NĂNG: Khởi tạo/tải bản ghi `AiRun` ở trạng thái `running`.
     * INPUT: invocationId, AgentPrompt, bool $streamed. OUTPUT: void.
     */
    protected function startInvocation(string $invocationId, AgentPrompt $prompt, bool $streamed): void
    {
        $runId = $this->normalizeRunId($invocationId);
        $runtimeProvider = $prompt->provider->name();
        $ctx = $this->telemetry->resolveContext($runtimeProvider);

        $resolved = ($ctx['resolved'] ?? null) instanceof AiResolvedModelDto ? $ctx['resolved'] : null;

        $this->telemetry->trackInvocation($runId, [
            'started_at' => $this->telemetry->getInvocation($runId)['started_at'] ?? microtime(true),
            'resolved' => $resolved,
            'streamed' => $streamed,
        ]);

        $snapshot = $this->buildSafeSnapshot(
            $resolved,
            $runtimeProvider,
            $prompt->provider->driver(),
            $prompt->model,
        );

        $promptText = is_string($prompt->prompt)
            ? $prompt->prompt
            : (is_object($prompt->prompt) && method_exists($prompt->prompt, '__toString')
                ? (string) $prompt->prompt
                : '');

        $inputJson = array_merge([
            'agent' => $this->agentClassName($prompt->agent),
            'provider' => $resolved?->provider->key ?? $runtimeProvider,
            'model' => $resolved?->model->remote_model_id ?? $prompt->model,
            'prompt_chars' => mb_strlen($promptText),
            'attachments_count' => count($prompt->attachments),
            'streamed' => $streamed,
        ], is_array($ctx['input_summary'] ?? null) ? $ctx['input_summary'] : []);

        $run = AiRun::query()->firstOrNew(['id' => $runId]);
        if (! $run->exists) {
            $run->forceFill([
                'id' => $runId,
                'parent_id' => $ctx['parent_id'] ?? null,
                'session_id' => (string) ($ctx['session_id'] ?? Str::uuid()),
                'module' => Str::limit((string) ($ctx['module'] ?? 'ai_agent'), 50, ''),
                'operation' => Str::limit((string) ($ctx['operation'] ?? 'agent_prompt'), 80, ''),
                'generation_no' => 1,
                'status' => 'running',
                'progress' => 10,
                'connection_snapshot_json' => $snapshot,
                'input_json' => $inputJson,
                'diagnostics_json' => [
                    'key_index' => $resolved?->keyIndex ?? ($ctx['key_index'] ?? 0),
                    'streamed' => $streamed,
                ],
                'initiated_by' => $ctx['initiated_by'] ?? null,
            ])->save();
        } else {
            $run->forceFill([
                'connection_snapshot_json' => $snapshot,
            ])->markRunning();
        }

        $this->telemetry->setLastRunId($run->id);
    }

    /**
     * CHỨC NĂNG: Chốt `AiRun` hoàn tất và tạo `AiUsageLog` (idempotent).
     * INPUT: AgentPrompted $event. OUTPUT: void.
     */
    protected function completeInvocation(AgentPrompted $event): void
    {
        $run = $this->ensureRun(
            $event->invocationId,
            $event->prompt->provider->name(),
            $event->prompt->provider->driver(),
            $event->prompt->model,
            $event->prompt->agent,
        );

        $tracked = $this->telemetry->getInvocation($run->id);
        $ctx = $this->telemetry->resolveContext($event->prompt->provider->name());

        $resolved = ($tracked['resolved'] ?? null) instanceof AiResolvedModelDto
            ? $tracked['resolved']
            : (($ctx['resolved'] ?? null) instanceof AiResolvedModelDto ? $ctx['resolved'] : null);

        $inputUnits = max(0, (int) $event->response->usage->inputTokens);
        $outputUnits = max(0, (int) $event->response->usage->outputTokens);

        $providerKey = $resolved?->provider->key
            ?? ($event->response->meta->provider ?: $event->prompt->provider->driver());
        $modelId = $resolved?->model->remote_model_id
            ?? ($event->response->meta->model ?: $event->prompt->model);

        $estimatedCostUsd = $resolved?->model->estimateCostUsd($inputUnits, $outputUnits);

        $diagnostics = array_merge(
            is_array($run->diagnostics_json) ? $run->diagnostics_json : [],
            [
                'latency_ms' => $this->elapsedMs($tracked['started_at'] ?? null),
                'key_index' => $resolved?->keyIndex ?? ($ctx['key_index'] ?? 0),
                'steps_count' => max((int) ($tracked['steps_count'] ?? 0), $event->response->steps->count()),
                'usage' => $event->response->usage->toArray(),
                'provider' => $providerKey,
                'model' => $modelId,
            ]
        );

        $run->forceFill([
            'diagnostics_json' => $diagnostics,
        ]);

        $run->markReady([
            'text_chars' => mb_strlen($event->response->text),
            'text_preview' => Str::limit($event->response->text, 500),
            'steps_count' => $event->response->steps->count(),
            'tool_calls_count' => $event->response->toolCalls->count(),
        ]);

        $alreadyLogged = AiUsageLog::query()->where('ai_run_id', $run->id)->exists();
        if (! $alreadyLogged) {
            AiUsageLog::create([
                'ai_run_id' => $run->id,
                'channel_group_id' => $ctx['channel_group_id'] ?? null,
                'social_account_id' => $ctx['social_account_id'] ?? null,
                'provider' => Str::limit((string) $providerKey, 60, ''),
                'model' => Str::limit((string) $modelId, 120, ''),
                'capability' => Str::limit((string) ($ctx['capability'] ?? AiUsageLog::CAP_TEXT), 20, ''),
                'input_units' => $inputUnits,
                'output_units' => $outputUnits,
                'estimated_cost_usd' => $estimatedCostUsd,
            ]);
        }

        $this->telemetry->setLastRunId($run->id);
        $this->telemetry->forgetInvocation($run->id);
    }

    /**
     * CHỨC NĂNG: Đảm bảo luôn tồn tại `AiRun` trước khi ghi `AiRunStep`/chốt run.
     * INPUT: invocationId, runtimeProvider, driver, model, agent. OUTPUT: AiRun.
     */
    protected function ensureRun(
        string $invocationId,
        string $runtimeProvider,
        string $driver,
        string $modelId,
        Agent $agent,
    ): AiRun {
        $runId = $this->normalizeRunId($invocationId);
        $existing = AiRun::query()->find($runId);
        if ($existing !== null) {
            return $existing;
        }

        $ctx = $this->telemetry->resolveContext($runtimeProvider);
        $resolved = ($ctx['resolved'] ?? null) instanceof AiResolvedModelDto ? $ctx['resolved'] : null;

        $run = new AiRun();
        $run->forceFill([
            'id' => $runId,
            'parent_id' => $ctx['parent_id'] ?? null,
            'session_id' => (string) ($ctx['session_id'] ?? Str::uuid()),
            'module' => Str::limit((string) ($ctx['module'] ?? 'ai_agent'), 50, ''),
            'operation' => Str::limit((string) ($ctx['operation'] ?? 'agent_prompt'), 80, ''),
            'generation_no' => 1,
            'status' => 'running',
            'progress' => 10,
            'connection_snapshot_json' => $this->buildSafeSnapshot($resolved, $runtimeProvider, $driver, $modelId),
            'input_json' => [
                'agent' => $this->agentClassName($agent),
                'provider' => $resolved?->provider->key ?? $runtimeProvider,
                'model' => $resolved?->model->remote_model_id ?? $modelId,
            ],
            'diagnostics_json' => [
                'key_index' => $resolved?->keyIndex ?? ($ctx['key_index'] ?? 0),
            ],
            'initiated_by' => $ctx['initiated_by'] ?? null,
        ])->save();

        return $run;
    }

    /**
     * CHỨC NĂNG: Trả tên class Agent sạch (tránh null byte của anonymous class).
     * INPUT: Agent $agent. OUTPUT: string.
     */
    protected function agentClassName(Agent $agent): string
    {
        $class = get_class($agent);

        return str_contains($class, "\0") ? 'anonymous@agent' : $class;
    }

    /**
     * CHỨC NĂNG: Tạo snapshot kết nối AN TOÀN (tuyệt đối không có secret/api_key).
     * INPUT: ?AiResolvedModelDto, runtimeProvider, driver, modelId. OUTPUT: array.
     */
    protected function buildSafeSnapshot(
        ?AiResolvedModelDto $resolved,
        string $runtimeProvider,
        string $driver,
        string $modelId,
    ): array {
        if ($resolved !== null) {
            return $resolved->connectionSnapshot();
        }

        return [
            'provider_key' => $runtimeProvider,
            'driver' => $driver,
            'remote_model_id' => $modelId,
        ];
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa invocationId cho khóa chính UUID `ai_runs.id`.
     * INPUT: string $invocationId. OUTPUT: string độ dài tối đa 36 ký tự.
     */
    protected function normalizeRunId(string $invocationId): string
    {
        if ($invocationId === '') {
            return (string) Str::uuid();
        }

        return strlen($invocationId) > 36
            ? substr($invocationId, 0, 36)
            : $invocationId;
    }

    /**
     * CHỨC NĂNG: Lấy tên tool an toàn từ `Laravel\Ai\Contracts\Tool`.
     * INPUT: Tool $tool. OUTPUT: string.
     */
    protected function resolveToolName(Tool $tool): string
    {
        if (method_exists($tool, 'name')) {
            $name = trim((string) $tool->name());
            if ($name !== '') {
                return $name;
            }
        }

        return class_basename($tool);
    }

    /**
     * CHỨC NĂNG: Tính độ trễ millisecond kể từ timestamp `microtime(true)`.
     * INPUT: mixed $startedAt. OUTPUT: int.
     */
    protected function elapsedMs(mixed $startedAt): int
    {
        if (! is_float($startedAt) && ! is_int($startedAt)) {
            return 0;
        }

        return max(0, (int) round((microtime(true) - (float) $startedAt) * 1000));
    }

    /**
     * CHỨC NĂNG: Phân loại exception sang mã lỗi chuẩn của `ai_runs.error_code`.
     * INPUT: Throwable $e. OUTPUT: string.
     */
    protected function classifyErrorCode(Throwable $e): string
    {
        if ($e instanceof AiGatewayException) {
            return $e->errorCode();
        }

        return match (true) {
            $e instanceof RateLimitedException => 'rate_limit',
            $e instanceof InvalidApiKeyException => 'auth',
            $e instanceof ConnectionException => 'network',
            $e instanceof RequestException => match ($e->response?->status()) {
                401, 403 => 'auth',
                429 => 'rate_limit',
                default => 'provider_error',
            },
            default => 'provider_error',
        };
    }
}
