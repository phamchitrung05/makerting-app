<?php

namespace Modules\AiWorkflow\Services\Nodes;

use Modules\AiWorkflow\Enums\WorkflowNodeType;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Core\DTOs\WorkflowStepResultDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ thực thi `Trigger Node` (Thuần PHP — `0 token`).
 * =====================================================================
 *
 * Điểm bắt đầu của quy trình: ghi nhận loại sự kiện kích hoạt, tin nhắn
 * đầu vào và snapshot thông tin liên hệ ban đầu vào `state_json`.
 * =====================================================================
 */
class TriggerNodeExecutor extends AbstractWorkflowNodeExecutor
{
    public function type(): string
    {
        return WorkflowNodeType::Trigger->value;
    }

    public function executionMode(): string
    {
        return 'php';
    }

    public function defaultData(): array
    {
        return ['trigger_type' => 'inbox_message'];
    }

    public function configSchema(): array
    {
        return [
            ['key' => 'trigger_type', 'type' => 'select', 'label' => 'Nguồn kích hoạt', 'required' => true],
        ];
    }

    public function execute(
        array $node,
        array $state,
        WorkflowDispatchInputDto $input,
        array $context = [],
    ): WorkflowStepResultDto {
        $patch = [
            'trigger_type' => $input->triggerType,
        ];

        if ($input->messageText !== null && $input->messageText !== '') {
            $patch['last_message'] = $input->messageText;
        }

        if (is_array($input->payload['contact'] ?? null)) {
            $patch['contact'] = $input->payload['contact'];
        }

        $channelAgent = array_filter([
            'agent_code'         => isset($input->payload['channel_agent_code']) ? trim((string) $input->payload['channel_agent_code']) : null,
            'persona_name'       => isset($input->payload['ai_persona_name']) ? trim((string) $input->payload['ai_persona_name']) : null,
            'writing_profile_id' => isset($input->payload['writing_profile_id']) && is_numeric($input->payload['writing_profile_id'])
                ? (int) $input->payload['writing_profile_id']
                : null,
            'visual_style_id'    => isset($input->payload['visual_style_id']) && is_numeric($input->payload['visual_style_id'])
                ? (int) $input->payload['visual_style_id']
                : null,
            'channel_name'       => isset($input->payload['channel_name']) ? trim((string) $input->payload['channel_name']) : null,
        ], static fn (mixed $v): bool => $v !== null && $v !== '');
        if ($channelAgent !== []) {
            $patch['channel_agent'] = $channelAgent;
        }

        foreach (['order', 'debt_summary', 'campaign', 'blog_request', 'social_publish'] as $domainKey) {
            if (array_key_exists($domainKey, $input->payload)) {
                $patch[$domainKey] = $input->payload[$domainKey];
            }
        }

        $storablePayload = array_diff_key($input->payload, array_flip(['conversation_context', 'conversation_history_compact']));
        if ($storablePayload !== []) {
            $patch['trigger_payload'] = $storablePayload;
        }

        if (! isset($state['slots']) || ! is_array($state['slots'])) {
            $patch['slots'] = is_array($input->payload['initial_slots'] ?? null)
                ? $input->payload['initial_slots']
                : [];
        }

        return WorkflowStepResultDto::succeeded(
            nextHandle: 'out',
            statePatch: $patch,
            output: ['trigger_type' => $input->triggerType],
        );
    }
}
