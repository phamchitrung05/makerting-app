<?php

namespace Modules\AiWorkflow\Services\Nodes;

use Illuminate\Support\Str;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\DTOs\AgentRunResultDto;
use Modules\AiAgentStudio\Models\AiAgentExecution;
use Modules\AiAgentStudio\Models\AiAgentSkill;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\AiWorkflow\Enums\WorkflowNodeType;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Services\Engine\WorkflowRunStateManager;
use Modules\AiWorkflow\Services\Engine\WorkflowStateInterpolator;
use Modules\AiWorkflow\Services\Nodes\Groups\AbstractAiNode;
use Modules\AiWorkflow\Services\Nodes\Support\AgentStepResumeClassifier;
use Modules\AiWorkflow\Services\Nodes\Support\ChannelPersonaPromptResolver;
use Modules\AiWorkflow\Services\Nodes\Support\ReadOnlyToolPolicy;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Core\DTOs\WorkflowStepResultDto;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ thực thi `Agent Step Node` (`agent_step`).
 * =====================================================================
 *
 * Hỗ trợ mô hình **"Workflow Trung lập — 1 Nhân vật, Có Đường ray"**:
 * - `agent_source = 'channel'` (mặc định mới): tự chạy bằng chính Agent gắn
 *   trên kênh Zalo/FB (Hoa, Hùng...), tự bơm trọn bộ 6 lớp ngữ cảnh ô chat
 *   (CRM, Luật nhóm, WritingStyle, VisualStyle, Checklist, Rolling Summary).
 * - `agent_source = 'fixed'`: gọi đích danh chuyên gia (vd `Agent Thiết kế`,
 *   `writing_style.writer`, `visual_style.art_director`), kèm chế độ phối hợp:
 *   + `reply_customer`: gửi thẳng phản hồi tới khách.
 *   + `background_return`: chuyên gia hậu trường (KHÔNG nhắn thẳng khách,
 *     chỉ trả kết quả + ảnh vào `state.<output_key>` để Agent kênh gửi lại).
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(), type(), pausesExecution(), defaultData().
 * - configSchema(), allowedSourceHandles(), validateData(), execute().
 * - handleResumedReply(), invokeScopedAgent(), resolveAgentSource(), resolveEffectiveAgentCode().
 * - isBackgroundSpecialist(), resolveReplyPayload().
 * INPUT/OUTPUT CỦA CLASS (tổng thể): cấu hình/ngữ cảnh Workflow → metadata hoặc kết quả bước.
 */
class AgentStepNodeExecutor extends AbstractAiNode
{
    private readonly ChannelPersonaPromptResolver $personaResolver;

    private readonly WorkflowRunStateManager $stateManager;

    private readonly AgentStepResumeClassifier $resumeClassifier;

    /** INPUT: Các dịch vụ phụ thuộc và tùy chọn. OUTPUT: Đối tượng sẵn sàng thực thi. */
    public function __construct(
        private readonly AgentStudioRunner $agentRunner,
        private readonly AiRouterNodeExecutor $routerExecutor,
        private readonly WorkflowStateInterpolator $interpolator,
        ?ChannelPersonaPromptResolver $personaResolver = null,
        ?WorkflowRunStateManager $stateManager = null,
        ?AgentStepResumeClassifier $resumeClassifier = null,
    ) {
        $this->personaResolver = $personaResolver ?? new ChannelPersonaPromptResolver();
        $this->stateManager = $stateManager ?? new WorkflowRunStateManager();
        $this->resumeClassifier = $resumeClassifier ?? (app()->bound(AgentStepResumeClassifier::class) ? app(AgentStepResumeClassifier::class) : new AgentStepResumeClassifier($this->routerExecutor));
    }

    /** INPUT: Không có. OUTPUT: Mã node ổn định lưu trong graph_json. */
    public function type(): string { return WorkflowNodeType::AgentStep->value; }

    /** INPUT: Cấu hình node. OUTPUT: Chỉ neo chờ khi được yêu cầu và không chạy hậu trường. */
    public function pausesExecution(array $data = []): bool
    {
        return ! $this->isBackgroundSpecialist($data) && (bool) ($data['wait_for_reply'] ?? false);
    }

    /** INPUT: Không có. OUTPUT: Cấu hình mặc định để tạo node mới. */
    public function defaultData(): array
    {
        return [
            'agent_source'                => 'channel',
            'agent_code'                  => '',
            'fallback_agent_code'         => 'omni_inbox.sales_consultant',
            'collaboration_mode'          => 'reply_customer',
            'prompt_template'             => '{{ message }}',
            'wait_for_reply'              => false,
            'consume_pending_attachments' => true,
            'confirmation_context'        => '',
            'watched_slots'               => [],
            'invalidate_state_keys'       => [],
        ];
    }

    /** INPUT: Không có. OUTPUT: Schema cấu hình node cho Canvas. */
    public function configSchema(): array
    {
        return [
            ['key' => 'agent_source', 'type' => 'select', 'label' => 'Nguồn AI Agent', 'options' => ['channel', 'fixed']],
            ['key' => 'agent_code', 'type' => 'agent_picker', 'label' => 'AI Agent chuyên gia'],
            ['key' => 'fallback_agent_code', 'type' => 'agent_picker', 'label' => 'AI Agent dự phòng (Sandbox/Cron)'],
            ['key' => 'collaboration_mode', 'type' => 'select', 'label' => 'Chế độ phối hợp', 'options' => ['reply_customer', 'background_return']],
            ['key' => 'consume_pending_attachments', 'type' => 'boolean', 'label' => 'Tự đính kèm ảnh/file từ chuyên gia hậu trường'],
            ['key' => 'skill_codes', 'type' => 'skills_picker', 'label' => 'Bộ Skill riêng của chặng'],
            ['key' => 'tool_keys', 'type' => 'tools_picker', 'label' => 'Bộ Tool riêng của chặng'],
            ['key' => 'prompt_template', 'type' => 'textarea', 'label' => 'Nhiệm vụ / Prompt mẫu', 'required' => true],
            ['key' => 'wait_for_reply', 'type' => 'boolean', 'label' => 'Dừng chờ khách phản hồi'],
            ['key' => 'confirmation_context', 'type' => 'text', 'label' => 'Ngữ cảnh chờ khách xác nhận ("Ok")'],
            ['key' => 'watched_slots', 'type' => 'tags', 'label' => 'Thông số theo dõi đổi ý (slot_changed)'],
            ['key' => 'invalidate_state_keys', 'type' => 'tags', 'label' => 'Biến kết quả cần hủy khi khách đổi ý'],
        ];
    }

    /** INPUT: Cấu hình node. OUTPUT: Các cổng nguồn được phép nối. */
    public function allowedSourceHandles(array $data = []): array
    {
        $handles = ['next', 'slot_changed', 'waiting', 'timeout', 'escalate'];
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

    /** INPUT: Cấu hình và cờ kiểm định chặt. OUTPUT: Danh sách lỗi cấu hình. */
    public function validateData(array $data, bool $strict): array
    {
        $errors = [];
        if (array_key_exists('collaboration_mode', $data)
            && ! in_array(strtolower(trim((string) $data['collaboration_mode'])), ['reply_customer', 'background_return'], true)) {
            $errors[] = ['code' => 'invalid_collaboration_mode', 'message' => 'Chế độ phối hợp phải là reply_customer hoặc background_return.'];
        }
        if (! $strict) {
            return $errors;
        }

        $source = $this->resolveAgentSource($data);
        $agentCode = trim((string) ($data['agent_code'] ?? ''));
        $fallbackCode = trim((string) ($data['fallback_agent_code'] ?? ''));

        if ($source === 'channel') {
            if ($fallbackCode !== '' && ! $this->personaResolver->isKnownAgentCode($fallbackCode)) {
                $errors[] = ['code' => 'unknown_agent_code', 'message' => "AI Agent dự phòng `{$fallbackCode}` không tồn tại."];
            }
        } else {
            if ($agentCode === '') {
                $errors[] = ['code' => 'missing_agent_code', 'message' => 'Node Agent chưa chọn AI Agent (`agent_code`).'];
            } elseif (! $this->personaResolver->isKnownAgentCode($agentCode)) {
                $errors[] = ['code' => 'unknown_agent_code', 'message' => "AI Agent `{$agentCode}` không tồn tại."];
            }
        }

        $skillCodes = is_array($data['skill_codes'] ?? null) ? $data['skill_codes'] : [];
        if ($skillCodes !== []) {
            $cleanSkills = array_values(array_unique(array_filter(array_map('strval', $skillCodes))));
            $existing = class_exists(AiAgentSkill::class)
                ? AiAgentSkill::query()->whereIn('code', $cleanSkills)->pluck('code')->all()
                : [];
            $skillRegistry = (interface_exists(AgentSkillRegistryContract::class) && app()->bound(AgentSkillRegistryContract::class))
                ? app(AgentSkillRegistryContract::class)
                : null;
            foreach (array_diff($cleanSkills, $existing) as $missingCode) {
                if ($skillRegistry !== null && $skillRegistry->has($missingCode)) {
                    continue;
                }
                $errors[] = ['code' => 'unknown_skill_code', 'message' => "Skill `{$missingCode}` không tồn tại."];
            }
        }

        return $errors;
    }

    /** INPUT: Node, state, sự kiện và ngữ cảnh. OUTPUT: DTO; SIDE EFFECT: gọi Agent, chỉ gửi/tiêu thụ ảnh khi should_reply cho phép. */
    public function execute(
        array $node,
        array $state,
        WorkflowDispatchInputDto $input,
        array $context = [],
    ): WorkflowStepResultDto {
        $data = is_array($node['data'] ?? null) ? $node['data'] : [];
        $agentCode = $this->resolveEffectiveAgentCode($data, $state, $input);
        if ($agentCode === '') {
            return WorkflowStepResultDto::failed('Node Agent Step chưa xác định được AI Agent (chưa gắn kênh và thiếu `fallback_agent_code`).');
        }
        // Chốt bảo mật: luồng khách hàng Inbox tuyệt đối không gọi ngược lên Center Agent quản trị.
        if ($input->correlationType === 'inbox_conversation' && $agentCode === 'studio.central_assistant') {
            return WorkflowStepResultDto::failed('Luồng tư vấn khách hàng không được phép gọi trực tiếp Center Agent quản trị (`studio.central_assistant`).');
        }
        $isBackgroundSpecialist = $this->isBackgroundSpecialist($data);
        $waitForReply = ! $isBackgroundSpecialist && (bool) ($data['wait_for_reply'] ?? false);
        $isResuming = (bool) ($context['is_resuming_current_node'] ?? false);
        $wiredHandles = is_array($context['wired_handles'] ?? null) ? $context['wired_handles'] : [];
        $timeoutSeconds = array_key_exists('timeout_seconds', $data) ? ((int) $data['timeout_seconds'] > 0 ? (int) $data['timeout_seconds'] : null) : (int) config('aiworkflow.default_timeout_seconds', 7200);
        if ($waitForReply && $isResuming) {
            return $this->handleResumedReply($agentCode, $data, $state, $input, $context, $wiredHandles, $timeoutSeconds);
        }
        try {
            $result = $this->invokeScopedAgent($agentCode, $data, $state, $input, $context, $isBackgroundSpecialist);
        } catch (Throwable $e) {
            if ($this->shouldPropagateTransientAiError($e, $input)) {
                throw $e;
            }
            return WorkflowStepResultDto::failed('Lỗi thực thi Agent Step: ' . $e->getMessage());
        }
        $outputKey = trim((string) ($data['output_key'] ?? '')) ?: 'last_agent';
        $sendReply = ! $isBackgroundSpecialist && (array_key_exists('send_reply', $data) ? (bool) $data['send_reply'] : true);
        $ownAttachments = $this->personaResolver->extractAttachmentsFromTraces($result->toolTraces);
        $replyPayload = $this->resolveReplyPayload($result);
        $readableText = $replyPayload['text'] ?? $result->text;
        $statePatch = [
            $outputKey => [
                'agent_code'         => $result->agentCode,
                'execution_id'       => $result->executionId,
                'collaboration_mode' => $isBackgroundSpecialist ? 'background_return' : 'reply_customer',
                'text'               => $readableText,
                'structured'         => $result->structuredData,
                'attachments'        => $ownAttachments,
            ],
        ];
        $outboundAttachments = [];
        $forwardedCount = 0;
        if ($isBackgroundSpecialist && $ownAttachments !== []) {
            $statePatch[WorkflowRunStateManager::PATCH_APPEND_ATTACHMENTS] = $ownAttachments;
        } elseif (! $isBackgroundSpecialist && $sendReply && $replyPayload['should_reply']) {
            $consumePending = array_key_exists('consume_pending_attachments', $data) ? (bool) $data['consume_pending_attachments'] : true;
            $pendingAttachments = $consumePending ? $this->stateManager->pendingAttachments($state) : [];
            $explicitForwarded = $this->stateManager->collectAttachmentsFromStateKeys($state, $data['forward_attachments_from'] ?? []);
            $handoffAttachments = $this->stateManager->mergeUniqueAttachments($pendingAttachments, $explicitForwarded);
            $forwardedCount = count($handoffAttachments);
            $outboundAttachments = $this->stateManager->mergeUniqueAttachments($handoffAttachments, $ownAttachments);
            if ($consumePending && $pendingAttachments !== []) {
                $statePatch[WorkflowRunStateManager::PATCH_CONSUME_ATTACHMENTS] = true;
            }
        }
        $stepOutput = [
            'agent_code'                  => $result->agentCode,
            'agent_source'                => $this->resolveAgentSource($data),
            'collaboration_mode'          => $isBackgroundSpecialist ? 'background_return' : 'reply_customer',
            'execution_id'                => $result->executionId,
            'text'                        => $readableText,
            'structured'                  => $result->structuredData,
            'usage'                       => $result->usage,
            'tools_called'                => count($result->toolTraces),
            'forwarded_attachments_count' => $forwardedCount,
        ];
        $finalText = ($sendReply && $replyPayload['should_reply']) ? $replyPayload['text'] : null;
        $finalAttachments = ($sendReply && $replyPayload['should_reply']) ? $outboundAttachments : [];
        return $waitForReply
            ? WorkflowStepResultDto::paused(
                pauseStatus: WorkflowStepResultDto::PAUSE_WAITING_INPUT, statePatch: $statePatch, output: $stepOutput,
                replyText: $finalText, attachments: $finalAttachments, timeoutSeconds: $timeoutSeconds,
                timeoutHandle: 'timeout', aiExecutionId: $result->executionId,
            )
            : WorkflowStepResultDto::succeeded(
                nextHandle: 'next', statePatch: $statePatch, output: $stepOutput,
                replyText: $finalText, attachments: $finalAttachments, aiExecutionId: $result->executionId,
            );
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     * @param  list<string>  $wiredHandles
     * INPUT: Agent, state và phản hồi. OUTPUT: Kết quả tiếp tục/chờ kèm patch slot; SIDE EFFECT: phân loại, chỉ gửi ảnh khi cho phép.
     */
    private function handleResumedReply(
        string $agentCode,
        array $data,
        array $state,
        WorkflowDispatchInputDto $input,
        array $context,
        array $wiredHandles,
        ?int $timeoutSeconds,
    ): WorkflowStepResultDto {
        $rawRoutes = is_array($data['response_routes'] ?? null) ? $data['response_routes'] : [];
        $stayKeys = [];
        foreach ($rawRoutes as $r) {
            if (is_array($r) && (bool) ($r['stay_on_node'] ?? false) && isset($r['key'])) {
                $stayKeys[] = trim((string) $r['key']);
            }
        }
        try {
            $classified = $this->resumeClassifier->classify(
                message: trim((string) ($input->messageText ?? '')),
                data: $data,
                state: $state,
                wiredHandles: $wiredHandles,
            );
        } catch (Throwable $e) {
            if ($this->shouldPropagateTransientAiError($e, $input)) {
                throw $e;
            }
            return WorkflowStepResultDto::failed('Lỗi phân loại phản hồi tại Agent Step: ' . $e->getMessage());
        }
        if ($classified['is_slot_changed'] && in_array('slot_changed', $wiredHandles, true)) {
            return WorkflowStepResultDto::succeeded($classified['branch'], $classified['state_patch'], $classified, aiExecutionId: $classified['ai_run_id']);
        }

        $chosen = $classified['branch'];

        if (in_array($chosen, $stayKeys, true)) {
            try {
                $followState = $this->stateManager->mergePatch($state, $classified['state_patch']);
                $followResult = $this->invokeScopedAgent($agentCode, $data, $followState, $input, $context, false, isFollowupTurn: true);
            } catch (Throwable $e) {
                if ($this->shouldPropagateTransientAiError($e, $input)) {
                    throw $e;
                }

                return WorkflowStepResultDto::failed('Lỗi trả lời câu hỏi phụ tại Agent Step: ' . $e->getMessage());
            }

            $followReply = $this->resolveReplyPayload($followResult);

            return WorkflowStepResultDto::paused(
                pauseStatus: WorkflowStepResultDto::PAUSE_WAITING_INPUT,
                statePatch: $classified['state_patch'],
                output: ['resumed_route' => $chosen, 'stay_on_node' => true, 'execution_id' => $followResult->executionId, 'text' => $followReply['text'] ?? $followResult->text],
                replyText: $followReply['should_reply'] ? $followReply['text'] : null,
                attachments: $followReply['should_reply'] ? $this->personaResolver->extractAttachmentsFromTraces($followResult->toolTraces) : [],
                timeoutSeconds: $timeoutSeconds,
                timeoutHandle: 'timeout',
                aiExecutionId: $followResult->executionId,
            );
        }

        if ($chosen === 'escalate' && ! in_array('escalate', $wiredHandles, true)) {
            return WorkflowStepResultDto::succeeded(null, array_merge($classified['state_patch'], [
                '_terminal_status' => WorkflowRunStatus::Escalated->value,
                'escalate_reason'  => 'Khách yêu cầu nhân viên hỗ trợ sau bước tư vấn/báo giá.',
            ]), $classified, aiExecutionId: $classified['ai_run_id']);
        }

        return WorkflowStepResultDto::succeeded($chosen, $classified['state_patch'], $classified, aiExecutionId: $classified['ai_run_id']);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     * INPUT: Agent, cấu hình, state và chế độ phối hợp. OUTPUT: Kết quả Agent; SIDE EFFECT: gọi AI, chỉ cho Tool đọc ở Shadow/Sandbox.
     */
    private function invokeScopedAgent(
        string $agentCode,
        array $data,
        array $state,
        WorkflowDispatchInputDto $input,
        array $context,
        bool $isBackgroundSpecialist,
        bool $isFollowupTurn = false,
    ): AgentRunResultDto {
        $baseAgent = $this->agentRunner->resolveAgent($agentCode);
        $scopedAgent = clone $baseAgent;

        // Chỉ thu gọn Skill/Tool khi cấu hình node khai báo rõ danh sách không rỗng; bỏ trống = giữ đủ bộ Skill/Tool của Agent kênh!
        if (array_key_exists('skill_codes', $data) && is_array($data['skill_codes']) && $data['skill_codes'] !== []) {
            $scopedAgent->enabled_skills_json = array_values(array_unique(array_filter(array_map('strval', $data['skill_codes']))));
        }

        if (array_key_exists('tool_keys', $data) && is_array($data['tool_keys']) && $data['tool_keys'] !== []) {
            $requestedTools = array_values(array_unique(array_filter(array_map('strval', $data['tool_keys']))));
            $scopedAgent->enabled_tools_json = array_values(array_intersect($requestedTools, $baseAgent->enabledTools()));
        }

        if ($input->isShadow || $input->isSandbox) {
            $scopedAgent->enabled_tools_json = ReadOnlyToolPolicy::forShadow($scopedAgent->enabledTools());
        } elseif ($input->triggerType === WorkflowDispatchInputDto::TRIGGER_SCHEDULE_CRON || (bool) ($input->payload['read_only_tools'] ?? false)) {
            // Lượt theo lịch không có người giám sát (kể cả khi chạy thử): chỉ cho đọc dữ liệu.
            $scopedAgent->enabled_tools_json = ReadOnlyToolPolicy::forSchedule($scopedAgent->enabledTools());
        }

        $resolvedWritingId = $this->personaResolver->resolveWritingProfileId($data, $state, $input, $baseAgent);
        if ($resolvedWritingId !== null) {
            $scopedAgent->writing_profile_id = $resolvedWritingId;
        }

        $personaName = $this->personaResolver->resolvePersonaName($state, $input, $baseAgent);
        $vars = $this->interpolator->buildContextVariables($state, $input->messageText, $input->payload);
        $vars['persona_name'] = $personaName ?? '';

        $template = $isFollowupTurn && isset($data['followup_prompt_template']) && trim((string) $data['followup_prompt_template']) !== ''
            ? (string) $data['followup_prompt_template']
            : (string) ($data['prompt_template'] ?? '{{ message }}');

        $taskPrompt = trim((string) $this->interpolator->interpolate($template, $vars));
        if ($taskPrompt === '') {
            $taskPrompt = (string) ($input->messageText ?: 'Thực hiện nhiệm vụ của chặng hiện tại.');
        }

        $prompt = $this->personaResolver->buildAgentStepPrompt($taskPrompt, $personaName, $input, $isBackgroundSpecialist);

        $effectiveUserId = $input->userId ?? (isset($context['workflow_owner_id']) ? (int) $context['workflow_owner_id'] : null);
        $contextVars = array_filter([
            'sandbox_mode'    => $input->isSandbox,
            'shadow_mode'     => $input->isShadow,
            'workflow_id'     => $context['workflow_id'] ?? null,
            'workflow_run_id' => $context['run_id'] ?? null,
            'workflow_slots'  => $vars['slots'],
            'ai_persona_name' => $personaName,
        ], static fn (mixed $v): bool => $v !== null);

        if ($input->correlationType === 'inbox_conversation' && $input->correlationId !== null) {
            $contextVars['inbox_conversation_id'] = $input->correlationId;
            $contextVars['conversation_id'] = $input->correlationId;
        }
        if (is_array($input->payload['context_variables'] ?? null)) {
            $contextVars = array_merge($contextVars, $input->payload['context_variables']);
        }
        // Giữ cờ cô lập từ DTO kể cả khi payload có biến trùng tên.
        $contextVars['sandbox_mode'] = $input->isSandbox;
        $contextVars['shadow_mode'] = $input->isShadow;

        $execContext = new AgentExecutionContext(
            userId: $effectiveUserId,
            channelGroupId: isset($input->payload['channel_group_id']) ? (int) $input->payload['channel_group_id'] : null,
            conversationId: null,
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

    /** @param array<string, mixed> $data INPUT: Cấu hình node. OUTPUT: Nguồn Agent cố định hoặc theo kênh. */
    private function resolveAgentSource(array $data): string
    {
        $raw = strtolower(trim((string) ($data['agent_source'] ?? '')));

        return in_array($raw, ['channel', 'fixed'], true)
            ? $raw
            : (trim((string) ($data['agent_code'] ?? '')) !== '' ? 'fixed' : 'channel');
    }

    /** @param array<string, mixed> $data @param array<string, mixed> $state INPUT: Cấu hình, state và sự kiện. OUTPUT: Mã Agent hiệu lực. */
    private function resolveEffectiveAgentCode(array $data, array $state, WorkflowDispatchInputDto $input): string
    {
        if ($this->resolveAgentSource($data) === 'channel') {
            $fallback = trim((string) ($data['fallback_agent_code'] ?? ($data['agent_code'] ?? '')));

            return (string) ($this->personaResolver->resolveChannelAgentCode($state, $input, $fallback !== '' ? $fallback : null) ?? '');
        }

        return trim((string) ($data['agent_code'] ?? ''));
    }

    /** @param array<string, mixed> $data INPUT: Cấu hình phối hợp. OUTPUT: Có chạy chuyên gia hậu trường hay không. */
    private function isBackgroundSpecialist(array $data): bool
    {
        return strtolower(trim((string) ($data['collaboration_mode'] ?? 'reply_customer'))) === 'background_return';
    }

    /**
     * Trích nội dung nhắn khách tự nhiên từ kết quả Agent:
     * khi Agent dùng structured output schema (vd `omni_inbox.sales_consultant*` có
     * `should_reply` + `reply_text`), tuyệt đối không đẩy chuỗi JSON thô ra Sandbox/khách.
     *
     * @return array{should_reply: bool, text: ?string}
     * INPUT: Kết quả Agent. OUTPUT: Nội dung thuần văn bản và cờ có gửi khách.
     */
    private function resolveReplyPayload(AgentRunResultDto $result): array
    {
        $structured = is_array($result->structuredData) && $result->structuredData !== []
            ? $result->structuredData
            : null;

        if ($structured === null) {
            $raw = trim($result->text);
            if ($raw !== '' && str_starts_with($raw, '{')) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded) && (array_key_exists('reply_text', $decoded) || array_key_exists('should_reply', $decoded))) {
                    $structured = $decoded;
                }
            }
        }

        if ($structured !== null) {
            if (array_key_exists('should_reply', $structured) && $structured['should_reply'] === false) {
                return ['should_reply' => false, 'text' => null];
            }

            foreach (['reply_text', 'message', 'answer'] as $textKey) {
                if (isset($structured[$textKey]) && is_string($structured[$textKey])) {
                    $clean = trim($structured[$textKey]);
                    if ($clean !== '') {
                        return ['should_reply' => true, 'text' => $clean];
                    }
                }
            }
        }

        $fallback = trim($result->text);

        return ['should_reply' => $fallback !== '', 'text' => $fallback !== '' ? $fallback : null];
    }
}
