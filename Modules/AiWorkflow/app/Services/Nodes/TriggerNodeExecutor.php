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
