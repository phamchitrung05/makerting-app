<?php

namespace Modules\AiWorkflow\Services\Nodes;

use Illuminate\Support\Str;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\DTOs\AgentRunResultDto;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentExecution;
use Modules\AiAgentStudio\Models\AiAgentSkill;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\AiWorkflow\Enums\WorkflowNodeType;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Services\Engine\WorkflowStateInterpolator;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Core\DTOs\WorkflowStepResultDto;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ thực thi `Agent Step Node` (`agent_step`).
 * =====================================================================
 *
 * Ủy quyền cho `AgentStudioRunner` với phạm vi `Skill` & `Tool` thu gọn
 * riêng cho từng chặng (clone in-memory, không ghi đè cấu hình gốc của
 * `AiAgent` trong DB). Hỗ trợ cả chế độ chạy 1 lượt (`wait_for_reply = false`)
 * lẫn dừng chờ khách phản hồi rồi phân nhánh (`wait_for_reply = true`).
 * =====================================================================
 */
class AgentStepNodeExecutor extends AbstractWorkflowNodeExecutor
{
    public function __construct(
        private readonly AgentStudioRunner $agentRunner,
        private readonly AiRouterNodeExecutor $routerExecutor,
        private readonly WorkflowStateInterpolator $interpolator,
    ) {}

    public function type(): string
    {
        return WorkflowNodeType::AgentStep->value;
    }

    public function executionMode(): string
    {
        return 'llm';
    }

    public function pausesExecution(array $data = []): bool
    {
        return (bool) ($data['wait_for_reply'] ?? false);
    }

    public function defaultData(): array
    {
        return [
            'agent_code'      => '',
            'prompt_template' => '{{ message }}',
            'wait_for_reply'  => false,
        ];
    }

    public function configSchema(): array
    {
        return [
            ['key' => 'agent_code', 'type' => 'agent_picker', 'label' => 'AI Agent phụ trách', 'required' => true],
            ['key' => 'skill_codes', 'type' => 'skills_picker', 'label' => 'Bộ Skill riêng của chặng'],
            ['key' => 'tool_keys', 'type' => 'tools_picker', 'label' => 'Bộ Tool riêng của chặng'],
            ['key' => 'prompt_template', 'type' => 'textarea', 'label' => 'Nhiệm vụ / Prompt mẫu', 'required' => true],
            ['key' => 'wait_for_reply', 'type' => 'boolean', 'label' => 'Dừng chờ khách phản hồi'],
        ];
    }

    public function allowedSourceHandles(array $data = []): array
    {
        $handles = ['next', 'waiting', 'timeout', 'escalate'];
        if (is_array($data['response_routes'] ?? null)) {
            foreach ($data['response_routes'] as $route) {
                $key = is_array($route) ? trim((string) ($route['key'] ?? '')) : '';
                if ($key !== '') {
                    $handles[] = $key;
                }
            }
        }

        return array_values(array_unique($handles));
    }

    public function validateData(array $data, bool $strict): array
    {
        if (! $strict) {
            return [];
        }

        $errors = [];
        $agentCode = trim((string) ($data['agent_code'] ?? ''));
        if ($agentCode === '') {
            $errors[] = ['code' => 'missing_agent_code', 'message' => 'Node Agent chưa chọn AI Agent (`agent_code`).'];
        } elseif (class_exists(AiAgent::class) && ! AiAgent::query()->where('code', $agentCode)->exists()) {
            $errors[] = ['code' => 'unknown_agent_code', 'message' => "AI Agent `{$agentCode}` không tồn tại."];
        }

        $skillCodes = is_array($data['skill_codes'] ?? null) ? $data['skill_codes'] : [];
        if ($skillCodes !== [] && class_exists(AiAgentSkill::class)) {
            $cleanSkills = array_values(array_unique(array_filter(array_map('strval', $skillCodes))));
            $existing = AiAgentSkill::query()->whereIn('code', $cleanSkills)->pluck('code')->all();
            foreach (array_diff($cleanSkills, $existing) as $missingCode) {
                $errors[] = ['code' => 'unknown_skill_code', 'message' => "Skill `{$missingCode}` không tồn tại."];
            }
        }

        return $errors;
    }

    public function execute(
        array $node,
        array $state,
        WorkflowDispatchInputDto $input,
        array $context = [],
    ): WorkflowStepResultDto {
        $data = is_array($node['data'] ?? null) ? $node['data'] : [];
        $agentCode = trim((string) ($data['agent_code'] ?? ''));
        if ($agentCode === '') {
            return WorkflowStepResultDto::failed('Node Agent Step chưa chọn `agent_code`.');
        }

        $waitForReply = (bool) ($data['wait_for_reply'] ?? false);
        $isResuming = (bool) ($context['is_resuming_current_node'] ?? false);
        $wiredHandles = is_array($context['wired_handles'] ?? null) ? $context['wired_handles'] : [];
        $timeoutSeconds = array_key_exists('timeout_seconds', $data)
            ? ((int) $data['timeout_seconds'] > 0 ? (int) $data['timeout_seconds'] : null)
            : (int) config('aiworkflow.default_timeout_seconds', 7200);

        if ($waitForReply && $isResuming) {
            return $this->handleResumedReply($data, $state, $input, $context, $wiredHandles, $timeoutSeconds);
        }

        try {
            $result = $this->invokeScopedAgent($agentCode, $data, $state, $input, $context);
        } catch (Throwable $e) {
            return WorkflowStepResultDto::failed('Lỗi thực thi Agent Step: ' . $e->getMessage());
        }

        $outputKey = trim((string) ($data['output_key'] ?? '')) ?: 'last_agent';
        $sendReply = array_key_exists('send_reply', $data) ? (bool) $data['send_reply'] : true;
        $attachments = $this->extractAttachmentsFromTraces($result->toolTraces);

        $statePatch = [
            $outputKey => [
                'agent_code'   => $result->agentCode,
                'execution_id' => $result->executionId,
                'text'         => $result->text,
                'structured'   => $result->structuredData,
            ],
        ];

        $stepOutput = [
            'agent_code'   => $result->agentCode,
            'execution_id' => $result->executionId,
            'text'         => $result->text,
            'structured'   => $result->structuredData,
            'usage'        => $result->usage,
            'tools_called' => count($result->toolTraces),
        ];

        if ($waitForReply) {
            return WorkflowStepResultDto::paused(
                pauseStatus: WorkflowStepResultDto::PAUSE_WAITING_INPUT,
                statePatch: $statePatch,
                output: $stepOutput,
                replyText: $sendReply ? $result->text : null,
                attachments: $attachments,
                timeoutSeconds: $timeoutSeconds,
                timeoutHandle: 'timeout',
                aiExecutionId: $result->executionId,
            );
        }

        return WorkflowStepResultDto::succeeded(
            nextHandle: 'next',
            statePatch: $statePatch,
            output: $stepOutput,
            replyText: $sendReply ? $result->text : null,
            attachments: $attachments,
            aiExecutionId: $result->executionId,
        );
    }

    /**
     * Xử lý khi khách hàng nhắn lại tại một `agent_step` đang neo chờ (`wait_for_reply = true`).
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     * @param  list<string>  $wiredHandles
     */
    private function handleResumedReply(
        array $data,
        array $state,
        WorkflowDispatchInputDto $input,
        array $context,
        array $wiredHandles,
        ?int $timeoutSeconds,
    ): WorkflowStepResultDto {
        $rawRoutes = is_array($data['response_routes'] ?? null) ? $data['response_routes'] : [];
        if ($rawRoutes === []) {
            return WorkflowStepResultDto::succeeded(
                nextHandle: 'next',
                statePatch: ['last_customer_reply' => (string) ($input->messageText ?? '')],
                output: ['resumed_action' => 'advance_next'],
            );
        }

        $stayKeys = [];
        foreach ($rawRoutes as $r) {
            if (is_array($r) && (bool) ($r['stay_on_node'] ?? false) && isset($r['key'])) {
                $stayKeys[] = trim((string) $r['key']);
            }
        }

        $branches = $this->routerExecutor->normalizeBranches($rawRoutes);
        $defaultHandle = trim((string) ($data['default_response_handle'] ?? 'next')) ?: 'next';

        try {
            $classified = $this->routerExecutor->classifyMessage(
                message: trim((string) ($input->messageText ?? '')),
                branches: $branches,
                defaultHandle: $defaultHandle,
                instruction: isset($data['response_router_instruction']) ? (string) $data['response_router_instruction'] : null,
                enableKeywordFastPath: (bool) ($data['enable_keyword_fast_path'] ?? true),
                providerKey: isset($data['provider_key']) && $data['provider_key'] !== '' ? (string) $data['provider_key'] : null,
                modelId: isset($data['model_id']) && $data['model_id'] !== '' ? (string) $data['model_id'] : null,
                stateSummary: is_array($state['slots'] ?? null) ? $state['slots'] : [],
            );
        } catch (Throwable $e) {
            return WorkflowStepResultDto::failed('Lỗi phân loại phản hồi tại Agent Step: ' . $e->getMessage());
        }

        $chosen = $classified['branch'];

        // Khách hỏi thêm câu phụ (`stay_on_node = true`) -> gọi Agent giải đáp và tiếp tục neo tại chặng này.
        if (in_array($chosen, $stayKeys, true)) {
            try {
                $agentCode = trim((string) ($data['agent_code'] ?? ''));
                $followResult = $this->invokeScopedAgent($agentCode, $data, $state, $input, $context, isFollowupTurn: true);
            } catch (Throwable $e) {
                return WorkflowStepResultDto::failed('Lỗi trả lời câu hỏi phụ tại Agent Step: ' . $e->getMessage());
            }

            return WorkflowStepResultDto::paused(
                pauseStatus: WorkflowStepResultDto::PAUSE_WAITING_INPUT,
                output: [
                    'resumed_route' => $chosen,
                    'stay_on_node'  => true,
                    'execution_id'  => $followResult->executionId,
                    'text'          => $followResult->text,
                ],
                replyText: $followResult->text,
                attachments: $this->extractAttachmentsFromTraces($followResult->toolTraces),
                timeoutSeconds: $timeoutSeconds,
                timeoutHandle: 'timeout',
                aiExecutionId: $followResult->executionId,
            );
        }

        if ($chosen === 'escalate' && ! in_array('escalate', $wiredHandles, true)) {
            return WorkflowStepResultDto::succeeded(
                nextHandle: null,
                statePatch: [
                    '_terminal_status' => WorkflowRunStatus::Escalated->value,
                    'escalate_reason'  => 'Khách yêu cầu nhân viên hỗ trợ sau bước tư vấn/báo giá.',
                ],
                output: $classified,
                aiExecutionId: $classified['ai_run_id'],
            );
        }

        return WorkflowStepResultDto::succeeded(
            nextHandle: $chosen,
            statePatch: ['last_response_route' => $chosen],
            output: $classified,
            aiExecutionId: $classified['ai_run_id'],
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     */
    private function invokeScopedAgent(
        string $agentCode,
        array $data,
        array $state,
        WorkflowDispatchInputDto $input,
        array $context,
        bool $isFollowupTurn = false,
    ): AgentRunResultDto {
        $baseAgent = $this->agentRunner->resolveAgent($agentCode);
        $scopedAgent = clone $baseAgent;

        if (array_key_exists('skill_codes', $data) && is_array($data['skill_codes'])) {
            $scopedAgent->enabled_skills_json = array_values(array_unique(array_filter(array_map('strval', $data['skill_codes']))));
        }

        if (array_key_exists('tool_keys', $data) && is_array($data['tool_keys'])) {
            $requestedTools = array_values(array_unique(array_filter(array_map('strval', $data['tool_keys']))));
            // Giới hạn tối thiểu đặc quyền: chỉ giữ các tool mà bản thân Agent gốc được phép dùng.
            $scopedAgent->enabled_tools_json = array_values(array_intersect($requestedTools, $baseAgent->enabledTools()));
        }

        if (isset($data['writing_profile_id']) && is_numeric($data['writing_profile_id']) && (int) $data['writing_profile_id'] > 0) {
            $scopedAgent->writing_profile_id = (int) $data['writing_profile_id'];
        }

        $vars = $this->interpolator->buildContextVariables($state, $input->messageText, $input->payload);
        $template = $isFollowupTurn && isset($data['followup_prompt_template']) && trim((string) $data['followup_prompt_template']) !== ''
            ? (string) $data['followup_prompt_template']
            : (string) ($data['prompt_template'] ?? '{{ message }}');

        $prompt = trim((string) $this->interpolator->interpolate($template, $vars));
        if ($prompt === '') {
            $prompt = (string) ($input->messageText ?: 'Thực hiện nhiệm vụ của chặng hiện tại.');
        }

        $effectiveUserId = $input->userId ?? (isset($context['workflow_owner_id']) ? (int) $context['workflow_owner_id'] : null);
        $contextVars = [
            'sandbox_mode'    => $input->isSandbox,
            'workflow_id'     => $context['workflow_id'] ?? null,
            'workflow_run_id' => $context['run_id'] ?? null,
            'workflow_slots'  => $vars['slots'],
        ];

        if ($input->correlationType === 'inbox_conversation' && $input->correlationId !== null) {
            $contextVars['inbox_conversation_id'] = $input->correlationId;
            $contextVars['conversation_id'] = $input->correlationId;
        }
        if (is_array($input->payload['context_variables'] ?? null)) {
            $contextVars = array_merge($contextVars, $input->payload['context_variables']);
        }

        $execContext = new AgentExecutionContext(
            userId: $effectiveUserId,
            channelGroupId: isset($input->payload['channel_group_id']) ? (int) $input->payload['channel_group_id'] : null,
            conversationId: null, // Workflow tự quản lý trạng thái theo node, không cột chặt vào agent_conversations
            variables: $contextVars,
        );

        $runInput = new AgentRunInputDto(
            agentCodeOrId: $baseAgent->code,
            prompt: $prompt,
            context: $execContext,
            overrideProviderKey: isset($data['provider_key']) && $data['provider_key'] !== '' ? (string) $data['provider_key'] : null,
            overrideModelId: isset($data['model_id']) && $data['model_id'] !== '' ? (string) $data['model_id'] : null,
            operation: 'workflow.agent_step:' . $baseAgent->code,
            overrideOutputSchema: is_array($data['output_schema'] ?? null) ? $data['output_schema'] : null,
        );

        $execution = AiAgentExecution::query()->create([
            'id'               => (string) Str::uuid(),
            'ai_agent_id'      => $baseAgent->id,
            'conversation_id'  => null,
            'initiated_by'     => $effectiveUserId,
            'channel_group_id' => $execContext->channelGroupId,
            'status'           => AiAgentExecution::STATUS_QUEUED,
            'input_summary'    => Str::limit($prompt, 1000),
        ]);

        return $this->agentRunner->executePrepared($execution, $runInput, $scopedAgent);
    }

    /**
     * Trích xuất file/ảnh đính kèm (ví dụ ảnh phiếu báo giá PNG) từ `toolTraces` của lượt chạy Agent.
     *
     * @param  list<array<string, mixed>>  $toolTraces
     * @return list<array<string, mixed>>
     */
    private function extractAttachmentsFromTraces(array $toolTraces): array
    {
        $attachments = [];
        foreach ($toolTraces as $trace) {
            if (! is_array($trace) || ($trace['status'] ?? '') !== 'succeeded') {
                continue;
            }
            $raw = $trace['result_preview'] ?? ($trace['result'] ?? null);
            $decoded = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);
            if (! is_array($decoded)) {
                continue;
            }
            if (is_array($decoded['attachment'] ?? null)) {
                $attachments[] = $decoded['attachment'];
            } elseif (is_array($decoded['attachments'] ?? null)) {
                foreach ($decoded['attachments'] as $att) {
                    if (is_array($att)) {
                        $attachments[] = $att;
                    }
                }
            }
        }

        return $attachments;
    }
}
