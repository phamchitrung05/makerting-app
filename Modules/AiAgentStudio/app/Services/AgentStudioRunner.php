<?php

namespace Modules\AiAgentStudio\Services;

use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Ai\Responses\StructuredAgentResponse;
use Laravel\Ai\Skills\Skill as SdkSkill;
use Modules\AiAgentStudio\Agents\DynamicStructuredStudioAgent;
use Modules\AiAgentStudio\Agents\DynamicStudioAgent;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\DTOs\AgentRunResultDto;
use Modules\AiAgentStudio\Jobs\RunStudioAgentJob;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentExecution;
use Modules\AiAgentStudio\Models\AiAgentSkill;
use Modules\AiAgentStudio\Adapters\StudioAgentTaskCenterAdapter;
use Modules\AiAgentStudio\Contracts\StudioKnowledgeRepositoryContract;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\Services\Skills\SkillRuntimeLoader;
use Modules\AiAgentStudio\Tools\AuthorizedSdkToolWrapper;
use Modules\AiAgentStudio\Tools\ToolTraceCollector;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\CoreAi\Services\LaravelAiProviderBridge;
use Modules\Identity\Models\User;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\DTOs\CreateTaskRunDto;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\TaskCenter\Registries\TaskRunAdapterRegistry;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ điều phối chạy AI Agent đồng bộ và bất đồng bộ.
 * =====================================================================
 *
 * Điểm vào duy nhất cho mọi module Tầng 4 (`WritingStyle`, `Blog`...)
 * và Admin Studio API khi cần thực thi một `AiAgent`:
 * - Nạp cấu hình `AiAgent` từ DB (`code` hoặc `id`), chặn Agent đang tắt.
 * - Rút các Tool được phép từ `AgentToolRegistryContract`, bọc qua
 *   `AuthorizedSdkToolWrapper` kèm `ToolTraceCollector`.
 * - Khởi tạo `DynamicStudioAgent` (hoặc `DynamicStructuredStudioAgent`),
 *   nối hội thoại (`RemembersConversations`), gọi LLM qua
 *   `LaravelAiProviderBridge` của `CoreAi`.
 * - Lưu vết đầy đủ vào `ai_agent_executions` nối `ai_run_id`, `task_run_id`,
 *   `conversation_id`, `tool_trace_json`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - resolveAgent()    : tìm AiAgent đang bật theo code hoặc ID.
 * - runSync()         : chạy đồng bộ và trả `AgentRunResultDto`.
 * - dispatchJob()     : tạo TaskRun + Execution và đẩy `RunStudioAgentJob`.
 * - executePrepared() : thực thi lõi cho cả sync và worker job.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : AgentRunInputDto.
 * - OUTPUT: AgentRunResultDto (sync) hoặc SystemTaskRun (async).
 * =====================================================================
 */
class AgentStudioRunner
{
    public function __construct(
        protected LaravelAiProviderBridge $bridge,
        protected AgentToolRegistryContract $toolRegistry,
        protected TaskTrackerContract $taskTracker,
        protected ?AgentSkillRegistryContract $skillRegistry = null,
        protected ?StudioKnowledgeRepositoryContract $knowledgeRepository = null,
        protected ?QueryableEntityRegistryContract $queryEntityRegistry = null,
        protected ?SkillRuntimeLoader $skillRuntimeLoader = null,
    ) {}

    /**
     * CHỨC NĂNG: Tìm bản ghi `AiAgent` hợp lệ & đang kích hoạt theo code hoặc ID.
     * INPUT: int|string $agentCodeOrId. OUTPUT: AiAgent.
     * EXCEPTION: AiGatewayException nếu không tìm thấy hoặc Agent đang bị tắt.
     */
    public function resolveAgent(int|string $agentCodeOrId): AiAgent
    {
        $query = AiAgent::query()->with(['provider', 'model']);

        $agent = is_int($agentCodeOrId) || ctype_digit((string) $agentCodeOrId)
            ? $query->find((int) $agentCodeOrId)
            : $query->where('code', (string) $agentCodeOrId)->first();

        if ($agent === null) {
            throw AiGatewayException::withCode(
                'agent_not_found',
                "Không tìm thấy AI Agent '{$agentCodeOrId}'.",
                ['agent' => $agentCodeOrId]
            );
        }

        if (! $agent->is_active) {
            throw AiGatewayException::withCode(
                'agent_inactive',
                "AI Agent '{$agent->code}' hiện đang tạm tắt.",
                ['agent_id' => $agent->id, 'agent_code' => $agent->code]
            );
        }

        return $agent;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thực thi Agent đồng bộ và trả về `AgentRunResultDto`.
     * =====================================================================
     * INPUT: AgentRunInputDto $input.
     * OUTPUT: AgentRunResultDto.
     * SIDE EFFECT: tạo & cập nhật `ai_agent_executions`, gọi `LaravelAiProviderBridge`.
     * =====================================================================
     */
    public function runSync(AgentRunInputDto $input): AgentRunResultDto
    {
        $agent = $this->resolveAgent($input->agentCodeOrId);

        $execution = AiAgentExecution::create([
            'id' => (string) Str::uuid(),
            'ai_agent_id' => $agent->id,
            'conversation_id' => $input->context->conversationId,
            'initiated_by' => $input->context->userId,
            'channel_group_id' => $input->context->channelGroupId,
            'status' => AiAgentExecution::STATUS_QUEUED,
            'input_summary' => Str::limit($input->prompt, 1000),
        ]);

        return $this->executePrepared($execution, $input, $agent);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đẩy Agent lên hàng đợi `ai-agent` và theo dõi qua TaskCenter.
     * =====================================================================
     * INPUT: AgentRunInputDto $input, ?string $dedupeKey.
     * OUTPUT: SystemTaskRun bản ghi TaskCenter để FE poll tiến độ.
     * SIDE EFFECT: tạo `system_task_runs`, `ai_agent_executions`, dispatch `RunStudioAgentJob`.
     * =====================================================================
     */
    public function dispatchJob(AgentRunInputDto $input, ?string $dedupeKey = null): SystemTaskRun
    {
        $agent = $this->resolveAgent($input->agentCodeOrId);
        $executionId = (string) Str::uuid();

        $title = app(TaskRunAdapterRegistry::class)->formatTitle(
            StudioAgentTaskCenterAdapter::MODULE,
            StudioAgentTaskCenterAdapter::TASK_TYPE,
            ['agent_name' => $agent->name],
        ) ?? "Chạy Agent: {$agent->name}";

        $taskRun = $this->taskTracker->create(new CreateTaskRunDto(
            dedupeKey: $dedupeKey ?: 'ai_agent_run:' . $agent->code . ':' . $executionId,
            module: StudioAgentTaskCenterAdapter::MODULE,
            taskType: StudioAgentTaskCenterAdapter::TASK_TYPE,
            title: $title,
            channelGroupId: $input->context->channelGroupId !== null ? (string) $input->context->channelGroupId : null,
            taskableType: 'ai_agent',
            taskableId: (string) $agent->id,
            initiatedBy: $input->context->userId,
            meta: [
                'agent_id' => $agent->id,
                'agent_code' => $agent->code,
                'agent_name' => $agent->name,
                'execution_id' => $executionId,
            ],
        ));

        AiAgentExecution::create([
            'id' => $executionId,
            'ai_agent_id' => $agent->id,
            'conversation_id' => $input->context->conversationId,
            'task_run_id' => $taskRun->id,
            'initiated_by' => $input->context->userId,
            'channel_group_id' => $input->context->channelGroupId,
            'status' => AiAgentExecution::STATUS_QUEUED,
            'input_summary' => Str::limit($input->prompt, 1000),
        ]);

        RunStudioAgentJob::dispatch($executionId, $taskRun->id, $input->toArray());

        return $taskRun;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lõi thực thi cho 1 bản ghi `AiAgentExecution` đã khởi tạo.
     * =====================================================================
     * INPUT: AiAgentExecution $execution, AgentRunInputDto $input, ?AiAgent $agent.
     * OUTPUT: AgentRunResultDto.
     * SIDE EFFECT: gọi LLM qua `LaravelAiProviderBridge` và cập nhật `ai_agent_executions`.
     * =====================================================================
     */
    public function executePrepared(
        AiAgentExecution $execution,
        AgentRunInputDto $input,
        ?AiAgent $agent = null,
    ): AgentRunResultDto {
        $agent ??= $this->resolveAgent($execution->ai_agent_id);
        $execution->markRunning();

        $effectiveContext = $this->enrichContextForAgent($input->context, $agent);

        $traces = new ToolTraceCollector();
        $wrappedTools = $this->wrapEnabledTools($agent, $effectiveContext, $traces);
        $sdkSkills = $this->resolveEnabledSkills($agent, $effectiveContext);

        $effectiveSchema = is_array($input->overrideOutputSchema) && $input->overrideOutputSchema !== []
            ? $input->overrideOutputSchema
            : (is_array($agent->output_schema_json) && $agent->output_schema_json !== [] ? $agent->output_schema_json : null);
        $hasStructuredOutput = $effectiveSchema !== null;

        $sdkAgent = $hasStructuredOutput
            ? new DynamicStructuredStudioAgent($agent, $wrappedTools, $effectiveContext, $sdkSkills, $effectiveSchema, $this->knowledgeRepository, $this->queryEntityRegistry)
            : new DynamicStudioAgent($agent, $wrappedTools, $effectiveContext, $sdkSkills, $this->knowledgeRepository, $this->queryEntityRegistry);

        $this->configureConversation($sdkAgent, $input);

        $providerKey = $input->overrideProviderKey ?? $agent->provider?->key;
        $modelId = $input->overrideModelId ?? $agent->model?->remote_model_id;
        $operation = $input->operation ?: ('agent:' . $agent->code);

        $this->persistCompiledPromptSnapshot(
            execution: $execution,
            agent: $agent,
            sdkAgent: $sdkAgent,
            input: $input,
            sdkSkills: $sdkSkills,
            providerKey: $providerKey,
            modelId: $modelId,
            operation: $operation,
            hasStructuredOutput: $hasStructuredOutput,
        );

        try {
            $response = $this->bridge->promptAgent($sdkAgent, $input->prompt, [
                'module' => $agent->module_scope ?: 'ai_agent_studio',
                'operation' => $operation,
                'providerKey' => $providerKey,
                'modelId' => $modelId,
                'structured' => $hasStructuredOutput,
                'attachments' => $input->attachments,
                'timeout' => $input->timeout,
                'channel_group_id' => $input->context->channelGroupId,
                'initiated_by' => $input->context->userId,
                'input_summary' => [
                    'agent_id' => $agent->id,
                    'agent_code' => $agent->code,
                    'execution_id' => $execution->id,
                    'tools_count' => count($wrappedTools),
                ],
            ]);

            $structuredData = $response instanceof StructuredAgentResponse
                ? $response->toArray()
                : null;

            $aiRunId = $this->bridge->lastRun()?->id;
            $conversationId = $response->conversationId ?? $input->context->conversationId;

            $execution->markCompleted(
                outputText: $response->text,
                outputData: $structuredData,
                toolTrace: $traces->all(),
                aiRunId: $aiRunId,
                conversationId: $conversationId,
            );

            $usage = [
                'input_tokens' => (int) $response->usage->inputTokens,
                'output_tokens' => (int) $response->usage->outputTokens,
                'total_tokens' => (int) $response->usage->totalTokens(),
            ];

            return new AgentRunResultDto(
                executionId: $execution->id,
                agentId: $agent->id,
                agentCode: $agent->code,
                conversationId: $conversationId,
                text: $response->text,
                structuredData: $structuredData,
                toolTraces: $traces->all(),
                aiRunId: $aiRunId,
                usage: $usage,
            );
        } catch (Throwable $e) {
            $code = $e instanceof AiGatewayException ? $e->errorCode() : 'agent_execution_failed';
            $message = Str::limit($e->getMessage() ?: get_class($e), 2000);

            $execution->markFailed(
                errorCode: $code,
                errorMessage: $message,
                toolTrace: $traces->all(),
                aiRunId: $this->bridge->lastRun()?->id,
            );

            throw $e;
        }
    }

    /**
     * CHỨC NĂNG: Bơm `agent_code` và `allowed_knowledge_domains` vào bản sao ngữ cảnh chạy Agent.
     * INPUT: AgentExecutionContextContract $context, AiAgent $agent.
     * OUTPUT: AgentExecutionContext.
     */
    protected function enrichContextForAgent(AgentExecutionContextContract $context, AiAgent $agent): AgentExecutionContext
    {
        $variables = $context->variables();
        $variables['agent_code'] = $agent->code;

        $agentDomains = $agent->allowedKnowledgeDomains();
        $allowAnyDomain = (bool) ($variables['allow_any_knowledge_domain'] ?? false);
        $requestedDomains = is_array($variables['allowed_knowledge_domains'] ?? null)
            ? array_values(array_unique(array_filter(array_map(
                static fn ($d): string => trim((string) $d),
                $variables['allowed_knowledge_domains'],
            ))))
            : [];

        if ($requestedDomains === []) {
            $variables['allowed_knowledge_domains'] = $agentDomains;
        } elseif (! $allowAnyDomain) {
            $intersected = array_values(array_intersect($requestedDomains, $agentDomains));
            $variables['allowed_knowledge_domains'] = $intersected !== [] ? $intersected : $agentDomains;
        } else {
            $variables['allowed_knowledge_domains'] = $requestedDomains;
        }

        $agentEntities = $agent->allowedQueryEntities();
        $allowAnyEntity = (bool) ($variables['allow_any_query_entity'] ?? false);
        $requestedEntities = is_array($variables['allowed_query_entities'] ?? null)
            ? array_values(array_unique(array_filter(array_map(
                static fn ($e): string => strtolower(trim((string) $e)),
                $variables['allowed_query_entities'],
            ))))
            : [];

        if ($requestedEntities === []) {
            $variables['allowed_query_entities'] = $agentEntities;
        } elseif (! $allowAnyEntity) {
            $variables['allowed_query_entities'] = array_values(array_intersect($requestedEntities, $agentEntities));
        } else {
            $variables['allowed_query_entities'] = $requestedEntities;
        }

        return new AgentExecutionContext(
            userId: $context->userId(),
            channelGroupId: $context->channelGroupId(),
            conversationId: $context->conversationId(),
            variables: $variables,
        );
    }

    /**
     * CHỨC NĂNG: Lọc Tool theo `enabled_tools_json` và bọc qua `AuthorizedSdkToolWrapper`.
     * INPUT: AiAgent, AgentExecutionContextContract, ToolTraceCollector.
     * OUTPUT: list<AuthorizedSdkToolWrapper>.
     */
    protected function wrapEnabledTools(
        AiAgent $agent,
        AgentExecutionContextContract $context,
        ToolTraceCollector $traces,
    ): array {
        $studioTools = $this->toolRegistry->resolveMany($agent->enabledTools());
        $wrapped = [];

        foreach ($studioTools as $studioTool) {
            $wrapped[] = new AuthorizedSdkToolWrapper($studioTool, $context, $traces);
        }

        return $wrapped;
    }

    /**
     * CHỨC NĂNG: Nạp danh sách `Laravel\Ai\Skills\Skill` từ `enabled_skills_json`.
     * Ưu tiên bản ghi DB `ai_agent_skills` (tôn trọng trạng thái tắt `is_active=false`),
     * fallback sang `AgentSkillRegistryContract` nếu chưa đồng bộ vào DB.
     * INPUT: AiAgent $agent.
     * OUTPUT: list<SdkSkill>.
     */
    protected function resolveEnabledSkills(AiAgent $agent, ?AgentExecutionContextContract $context = null): array
    {
        $codes = $agent->enabledSkills();
        if ($codes === []) {
            return [];
        }

        $dbSkills = AiAgentSkill::query()
            ->whereIn('code', $codes)
            ->get()
            ->keyBy('code');

        if ($this->skillRuntimeLoader !== null) {
            return $this->skillRuntimeLoader->loadForRun($agent, $codes, $dbSkills, $context);
        }

        $resolved = [];
        foreach ($codes as $code) {
            /** @var AiAgentSkill|null $record */
            $record = $dbSkills->get($code);
            if ($record !== null) {
                if ($record->is_active) {
                    $resolved[] = $record->toSdkSkill();
                }

                continue;
            }

            $registered = $this->skillRegistry?->get($code);
            if ($registered !== null) {
                $resolved[] = new SdkSkill(
                    name: $registered->code(),
                    description: $registered->description(),
                    instructions: $registered->instructions(),
                    files: $registered->files(),
                );
            }
        }

        return $resolved;
    }

    /**
     * CHỨC NĂNG: Nối hội thoại `RemembersConversations` khi có user/conversation_id.
     * INPUT: DynamicStudioAgent, AgentRunInputDto. OUTPUT: void.
     */
    protected function configureConversation(DynamicStudioAgent $sdkAgent, AgentRunInputDto $input): void
    {
        $conversationId = $input->context->conversationId;
        $userId = $input->context->userId;
        $user = $userId !== null ? User::query()->find($userId) : null;

        if ($user !== null && $conversationId !== null) {
            $sdkAgent->continue($conversationId, as: $user);

            return;
        }

        if ($user !== null) {
            $sdkAgent->forUser($user);

            return;
        }

        if ($conversationId !== null) {
            $sdkAgent->continue($conversationId);
        }
    }

    /**
     * CHỨC NĂNG: Ghi lại bản chụp đầy đủ System Instructions + User Prompt + Skills/Tools
     * trước khi gọi LLM để Admin có thể soi trọn vẹn 7 tầng prompt kể cả khi lượt chạy bị lỗi.
     *
     * @param  list<SdkSkill>  $sdkSkills
     */
    protected function persistCompiledPromptSnapshot(
        AiAgentExecution $execution,
        AiAgent $agent,
        DynamicStudioAgent $sdkAgent,
        AgentRunInputDto $input,
        array $sdkSkills,
        ?string $providerKey,
        ?string $modelId,
        string $operation,
        bool $hasStructuredOutput,
    ): void {
        static $hasColumn = null;
        if ($hasColumn !== true) {
            $hasColumn = Schema::hasColumn('ai_agent_executions', 'compiled_prompt_json');
        }
        if (! $hasColumn) {
            return;
        }

        try {
            $systemInstructions = (string) $sdkAgent->instructions();
            $skillSummaries = array_values(array_map(
                static fn (SdkSkill $skill): array => [
                    'code'         => $skill->name,
                    'chars_length' => mb_strlen((string) $skill->instructions, 'UTF-8'),
                ],
                $sdkSkills,
            ));

            $execution->forceFill([
                'compiled_prompt_json' => [
                    'provider_key'        => $providerKey,
                    'model_id'            => $modelId,
                    'operation'           => $operation,
                    'structured'          => $hasStructuredOutput,
                    'temperature'         => $sdkAgent->temperature(),
                    'max_steps'           => $sdkAgent->maxSteps(),
                    'max_tokens'          => $sdkAgent->maxTokens(),
                    'active_skills'       => $skillSummaries,
                    'enabled_tools'       => $agent->enabledTools(),
                    'system_instructions' => Str::limit($systemInstructions, 120000, "\n...[TRUNCATED]"),
                    'user_prompt'         => Str::limit($input->prompt, 120000, "\n...[TRUNCATED]"),
                ],
            ])->save();
        } catch (Throwable) {
            // Không để việc ghi snapshot debug cản trở luồng chạy chính của Agent.
        }
    }
}
