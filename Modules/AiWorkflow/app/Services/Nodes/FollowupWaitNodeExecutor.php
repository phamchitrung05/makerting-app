<?php

namespace Modules\AiWorkflow\Services\Nodes;

use Modules\AiWorkflow\Enums\WorkflowNodeType;
use Modules\AiWorkflow\Services\Engine\WorkflowRunStateManager;
use Modules\AiWorkflow\Services\Engine\WorkflowStateInterpolator;
use Modules\AiWorkflow\Services\Nodes\Groups\AbstractFlowPauseNode;
use Modules\AiWorkflow\Services\Nodes\Support\ChannelPersonaPromptResolver;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Core\DTOs\WorkflowStepResultDto;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Modules\CoreAi\Enums\AiModelTier;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ thực thi `Follow-up Wait Node` (`followup_wait`).
 * =====================================================================
 *
 * Kích hoạt khi nhánh `timeout` của một Node đang chờ (`collect_brief`
 * hoặc `agent_step`) đến hạn:
 * - Kiểm tra `reminder_count < max_reminders` chống spam khách.
 * - Sinh lời nhắc tự nhiên bám đúng `missing_slots` hoặc báo giá đang chờ
 *   (hỗ trợ cả mẫu câu `0 token` lẫn gọi LLM theo `WritingProfile`).
 * - Hỗ trợ 2 chế độ gửi: `auto_send` (gửi trực tiếp) hoặc `draft_for_approval`
 *   (lưu nháp chờ chủ shop duyệt).
 * - Neo trả khách về đúng `origin_node_id` để khách nhắn lại lúc nào vẫn
 *   bắt tiếp mạch cũ mượt mà.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(), type(), defaultData(), configSchema().
 * - validateData(), execute(), resolveMissingSlotLabels(), composeReminderMessage().
 * INPUT/OUTPUT CỦA CLASS (tổng thể): cấu hình/ngữ cảnh Workflow → metadata hoặc kết quả bước.
 */
class FollowupWaitNodeExecutor extends AbstractFlowPauseNode
{
    private readonly ChannelPersonaPromptResolver $personaResolver;

    private readonly WorkflowRunStateManager $stateManager;

    /** INPUT: Các dịch vụ phụ thuộc và tùy chọn. OUTPUT: Đối tượng sẵn sàng thực thi. */
    public function __construct(
        private readonly WorkflowStateInterpolator $interpolator,
        private readonly CoreAiGatewayContract $aiGateway,
        ?ChannelPersonaPromptResolver $personaResolver = null,
        ?WorkflowRunStateManager $stateManager = null,
    ) {
        $this->personaResolver = $personaResolver ?? new ChannelPersonaPromptResolver();
        $this->stateManager = $stateManager ?? new WorkflowRunStateManager();
    }

    /** INPUT: Không có. OUTPUT: Mã node ổn định lưu trong graph_json. */
    public function type(): string
    {
        return WorkflowNodeType::FollowupWait->value;
    }

    /** INPUT: Không có. OUTPUT: Cấu hình mặc định để tạo node mới. */
    public function defaultData(): array
    {
        return [
            'max_reminders'        => (int) config('aiworkflow.default_max_reminders', 1),
            'next_timeout_seconds' => (int) config('aiworkflow.default_timeout_seconds', 7200),
            'delivery_mode'        => 'auto_send',
            'use_llm'              => false,
            'message_template'     => '',
        ];
    }

    /** INPUT: Không có. OUTPUT: Schema cấu hình node cho Canvas. */
    public function configSchema(): array
    {
        return [
            ['key' => 'max_reminders', 'type' => 'number', 'label' => 'Số lần nhắc tối đa', 'required' => true],
            ['key' => 'next_timeout_seconds', 'type' => 'number', 'label' => 'Khoảng cách lần chờ kế tiếp (giây)'],
            ['key' => 'delivery_mode', 'type' => 'select', 'label' => 'Chế độ gửi lời nhắc', 'options' => ['auto_send', 'draft_for_approval']],
            ['key' => 'use_llm', 'type' => 'boolean', 'label' => 'Dùng AI viết lời nhắc theo giọng văn'],
            ['key' => 'message_template', 'type' => 'textarea', 'label' => 'Mẫu tin nhắc (hỗ trợ {{ missing_slots_text }})'],
        ];
    }

    /** INPUT: Cấu hình và cờ kiểm định chặt. OUTPUT: Lỗi khi delivery_mode không thuộc các chế độ hỗ trợ. */
    public function validateData(array $data, bool $strict): array
    {
        if (array_key_exists('delivery_mode', $data)
            && ! in_array($data['delivery_mode'], ['auto', 'auto_send', 'draft_for_approval'], true)) {
            return [['code' => 'invalid_delivery_mode', 'message' => 'Chế độ gửi chỉ nhận `auto`, `auto_send` hoặc `draft_for_approval`.']];
        }

        return [];
    }

    /** INPUT: Node, state, sự kiện và ngữ cảnh. OUTPUT: Lời nhắc; lỗi LLM dùng mẫu dự phòng và giữ phiên chạy. */
    public function execute(
        array $node,
        array $state,
        WorkflowDispatchInputDto $input,
        array $context = [],
    ): WorkflowStepResultDto {
        $data = is_array($node['data'] ?? null) ? $node['data'] : [];
        $maxReminders = max(1, min(5, (int) ($data['max_reminders'] ?? config('aiworkflow.default_max_reminders', 1))));
        $currentReminders = (int) ($input->payload['reminder_count'] ?? ($context['reminder_count'] ?? 0));
        $originNodeId = isset($input->payload['timeout_origin_node']) && $input->payload['timeout_origin_node'] !== ''
            ? (string) $input->payload['timeout_origin_node']
            : (isset($context['origin_node_id']) ? (string) $context['origin_node_id'] : null);

        $missingSlots = is_array($input->payload['timeout_missing_slots'] ?? null)
            ? $input->payload['timeout_missing_slots']
            : (is_array($context['current_missing_slots'] ?? null) ? $context['current_missing_slots'] : []);

        $wiredHandles = is_array($context['wired_handles'] ?? null) ? $context['wired_handles'] : [];
        $originNode = is_array($context['origin_node'] ?? null) ? $context['origin_node'] : null;
        $reparkStatus = ($originNode !== null
            && ($originNode['type'] ?? '') === WorkflowNodeType::HandoffEscalate->value
            && ($originNode['data']['mode'] ?? '') === 'approval')
            ? WorkflowStepResultDto::PAUSE_WAITING_APPROVAL
            : WorkflowStepResultDto::PAUSE_WAITING_INPUT;

        // Task 3: Tôn trọng tuyệt đối cờ `followup_opted_out` (khách đã xin suy nghĩ / yêu cầu ngừng nhắc).
        if ($this->stateManager->isFollowupOptedOut($state)) {
            return WorkflowStepResultDto::paused(
                pauseStatus: $reparkStatus,
                missingSlots: $missingSlots,
                output: [
                    'action'             => 'skipped_followup_opted_out',
                    'followup_opted_out' => true,
                    'reminder_count'     => $currentReminders,
                    'parked_back_at'     => $originNodeId,
                ],
                timeoutSeconds: null,
                parkAtNodeId: $originNodeId,
                reminderCount: $currentReminders,
            );
        }

        // Đã nhắc đủ số lần tối đa -> chuyển sang cổng `max_reached` (nếu có nối dây), hoặc dừng nhắc êm và giữ khách ở node gốc.
        if ($currentReminders >= $maxReminders) {
            if (in_array('max_reached', $wiredHandles, true)) {
                return WorkflowStepResultDto::succeeded(
                    nextHandle: 'max_reached',
                    output: [
                        'action'         => 'max_reminders_reached',
                        'reminder_count' => $currentReminders,
                        'max_reminders'  => $maxReminders,
                    ],
                );
            }

            return WorkflowStepResultDto::paused(
                pauseStatus: $reparkStatus,
                missingSlots: $missingSlots,
                output: [
                    'action'         => 'stop_reminding_keep_parked',
                    'reminder_count' => $currentReminders,
                    'max_reminders'  => $maxReminders,
                ],
                timeoutSeconds: null,
                parkAtNodeId: $originNodeId,
                reminderCount: $currentReminders,
            );
        }
        $missingLabels = $this->resolveMissingSlotLabels($missingSlots, $originNode);
        $missingText = implode(' và ', $missingLabels);

        $aiRunId = null;
        $llmFallback = false;
        try {
            $replyText = $this->composeReminderMessage($data, $state, $input, $missingText, $aiRunId);
        } catch (Throwable $e) {
            if (! (bool) ($data['use_llm'] ?? false)) {
                return WorkflowStepResultDto::failed('Lỗi tạo tin nhắn nhắc khách Follow-up: ' . $e->getMessage());
            }
            $llmFallback = true;
            $aiRunId = null;
            $replyText = $this->composeReminderMessage(array_replace($data, ['use_llm' => false]), $state, $input, $missingText, $aiRunId);
        }

        $nextCount = $currentReminders + 1;
        $deliveryRaw = (string) ($data['delivery_mode'] ?? 'auto_send');
        $deliveryMode = $deliveryRaw === 'draft_for_approval' ? 'draft' : 'auto';

        // Chỉ đặt đồng hồ cho lần kế tiếp nếu vẫn còn lượt nhắc HOẶC có nối dây `max_reached` để xử lý quá hạn cuối.
        $hasNextCycle = $nextCount < $maxReminders || in_array('max_reached', $wiredHandles, true);
        $nextTimeoutSec = $hasNextCycle
            ? max(1, (int) ($data['next_timeout_seconds'] ?? config('aiworkflow.default_timeout_seconds', 7200)))
            : null;

        $remindedTarget = isset($context['reminded_target']) && $context['reminded_target'] !== ''
            ? (string) $context['reminded_target']
            : null;

        if ($remindedTarget !== null && $remindedTarget !== $originNodeId) {
            return WorkflowStepResultDto::succeeded(
                nextHandle: 'reminded',
                statePatch: ['last_followup_text' => $replyText, 'reminder_count' => $nextCount],
                output: [
                    'action'         => 'reminded_and_routed',
                    'llm_fallback'   => $llmFallback,
                    'reminder_count' => $nextCount,
                    'delivery_mode'  => $deliveryRaw,
                ],
                replyText: $replyText,
                aiExecutionId: $aiRunId,
            );
        }

        return WorkflowStepResultDto::paused(
            pauseStatus: $reparkStatus,
            statePatch: ['last_followup_text' => $replyText],
            missingSlots: $missingSlots,
            output: [
                'action'         => 'reminded_and_reparked',
                'llm_fallback'   => $llmFallback,
                'reminder_count' => $nextCount,
                'max_reminders'  => $maxReminders,
                'missing_slots'  => $missingSlots,
                'delivery_mode'  => $deliveryRaw,
                'parked_back_at' => $originNodeId,
            ],
            replyText: $replyText,
            timeoutSeconds: $nextTimeoutSec,
            timeoutHandle: 'timeout',
            aiExecutionId: $aiRunId,
            parkAtNodeId: $originNodeId,
            reminderCount: $nextCount,
            deliveryMode: $deliveryMode,
        );
    }

    /**
     * @param  list<string>  $missingSlots
     * @param  array<string, mixed>|null  $originNode
     * @return list<string>
     * INPUT: Slot thiếu và node gốc. OUTPUT: Tối đa hai nhãn cần hỏi.
     */
    private function resolveMissingSlotLabels(array $missingSlots, ?array $originNode): array
    {
        if ($missingSlots === []) {
            return [];
        }

        $labelMap = [];
        $rawSpecs = is_array($originNode['data']['slots'] ?? null) ? $originNode['data']['slots'] : [];
        foreach ($rawSpecs as $spec) {
            if (is_array($spec) && isset($spec['key'])) {
                $k = trim((string) $spec['key']);
                $labelMap[$k] = mb_strtolower(trim((string) ($spec['label'] ?? $k)));
            }
        }

        $picked = array_slice($missingSlots, 0, 2);

        return array_map(static fn (string $k): string => $labelMap[$k] ?? $k, $picked);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $state
     * INPUT: Cấu hình, state, sự kiện và slot thiếu. OUTPUT: Lời nhắc/mã AI; SIDE EFFECT: có thể gọi gateway tầng Fast.
     */
    private function composeReminderMessage(
        array $data,
        array $state,
        WorkflowDispatchInputDto $input,
        string $missingText,
        ?string &$aiRunId,
    ): string {
        $vars = $this->interpolator->buildContextVariables($state, $input->messageText, $input->payload);
        $vars['missing_slots_text'] = $missingText;
        $agentCode = $this->personaResolver->resolveChannelAgentCode($state, $input);
        $channelAgent = $this->personaResolver->resolveAgentRecord($agentCode);
        $personaName = $this->personaResolver->resolvePersonaName($state, $input, $channelAgent);
        $vars['persona_name'] = $personaName ?? '';

        if ((bool) ($data['use_llm'] ?? false)) {
            $writingProfileId = $this->personaResolver->resolveWritingProfileId($data, $state, $input, $channelAgent);
            $personaSection = $this->personaResolver->buildPersonaSystemSection($channelAgent, $personaName, $writingProfileId);
            $compactHistory = $this->personaResolver->extractConversationContext($input, compact: true);

            $systemParts = [
                'Bạn là nhân viên tư vấn nhắn tin hỏi thăm nhẹ nhàng (1–2 câu ngắn gọn, lịch sự, không thúc ép) khi khách chưa kịp phản hồi.',
                'Giữ đúng 1 cặp xưng hô chuẩn tiếng Việt (`mình ↔ bạn` hoặc `em ↔ anh/chị`).',
            ];
            if ($personaSection !== null) {
                $systemParts[] = $personaSection;
            }

            $goal = $missingText !== ''
                ? "Khách đang hỏi dở nhưng chưa cho biết: {$missingText}."
                : 'Shop đã gửi phương án tư vấn / báo giá và đang chờ khách xác nhận.';
            $userContent = $compactHistory !== null
                ? "Ngữ cảnh hội thoại gần đây:\n{$compactHistory}\n\n{$goal}\nThông tin đã biết: " . json_encode($vars['slots'], JSON_UNESCAPED_UNICODE)
                : $goal . "\nThông tin đã biết: " . json_encode($vars['slots'], JSON_UNESCAPED_UNICODE);

            $res = $this->aiGateway->executeStructured(new AiStructuredRequest(
                messages: [
                    ['role' => 'system', 'content' => implode("\n\n", $systemParts)],
                    ['role' => 'user', 'content' => $userContent],
                ],
                schema: [
                    'type'                 => 'object',
                    'properties'           => ['reply_text' => ['type' => 'string']],
                    'required'             => ['reply_text'],
                    'additionalProperties' => false,
                ],
                options: ['temperature' => 0.35, 'max_tokens' => 250],
                module: 'aiworkflow',
                operation: 'workflow.followup_wait',
                tier: AiModelTier::Fast,
            ));

            $aiRunId = method_exists($this->aiGateway, 'lastRun') ? $this->aiGateway->lastRun()?->id : null;
            $parsed = is_array($res->data) ? $res->data : (json_decode($res->text, true) ?: []);
            $llmReply = trim((string) ($parsed['reply_text'] ?? ''));
            if ($llmReply !== '') {
                return $llmReply;
            }
        }

        $template = trim((string) ($data['message_template'] ?? ''));
        if ($template !== '') {
            return trim((string) $this->interpolator->interpolate($template, $vars));
        }

        if ($missingText !== '') {
            return "Dạ anh/chị cho em xin thêm thông tin {$missingText} để em tính giá chuẩn nhất cho mình tham khảo nha!";
        }

        return 'Dạ không biết anh/chị đã xem qua phương án báo giá bên trên chưa ạ? Nếu cần điều chỉnh số lượng hay quy cách mình cứ nhắn em hỗ trợ nhé!';
    }
}
