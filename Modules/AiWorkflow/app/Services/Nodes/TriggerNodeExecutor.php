<?php

namespace Modules\AiWorkflow\Services\Nodes;

use Modules\AiWorkflow\Enums\WorkflowNodeType;
use Modules\AiWorkflow\Services\Nodes\Groups\AbstractTriggerNode;
use Modules\AiWorkflow\Services\Schedule\WorkflowScheduleConfig;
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
 * CÁC HÀM/METHOD TRONG FILE:
 * - type(), defaultData(), configSchema(), validateData().
 * - execute().
 * INPUT/OUTPUT CỦA CLASS (tổng thể): cấu hình/ngữ cảnh Workflow → metadata hoặc kết quả bước.
 */
class TriggerNodeExecutor extends AbstractTriggerNode
{
    /** INPUT: Không có. OUTPUT: Mã node ổn định lưu trong graph_json. */
    public function type(): string
    {
        return WorkflowNodeType::Trigger->value;
    }

    /** INPUT: Không có. OUTPUT: Cấu hình node mới, mặc định bật AI đọc ý định khi lọc cổng vào. */
    public function defaultData(): array
    {
        return [
            'trigger_type'           => 'inbox_message',
            'entry_mode'             => 'always',
            'buying_keywords'        => [],
            'allow_attachment_entry' => true,
            'ai_entry_fallback'      => true,
            'entry_instruction'      => '',
        ];
    }

    /** INPUT: Không có. OUTPUT: Schema cấu hình node cho Canvas. */
    public function configSchema(): array
    {
        return [
            ['key' => 'trigger_type', 'type' => 'select', 'label' => 'Nguồn kích hoạt', 'required' => true],
            ['key' => 'entry_mode', 'type' => 'select', 'label' => 'Cổng lọc đầu vào', 'options' => ['always', 'buying_signal']],
            ['key' => 'buying_keywords', 'type' => 'tags', 'label' => 'Từ khóa tín hiệu mở quy trình'],
            ['key' => 'allow_attachment_entry', 'type' => 'boolean', 'label' => 'Khách gửi ảnh mẫu tự vào quy trình'],
            ['key' => 'ai_entry_fallback', 'type' => 'boolean', 'label' => 'Dùng AI phân loại nhẹ cho câu dài mơ hồ'],
            ['key' => 'entry_instruction', 'type' => 'textarea', 'label' => 'Hướng dẫn lọc tín hiệu bổ sung'],
            ['key' => 'schedule', 'type' => 'schedule', 'label' => 'Lịch chạy (giờ Việt Nam)'],
            ['key' => 'room_id', 'type' => 'owner_room_picker', 'label' => 'Phòng Điều hành nhận tin'],
        ];
    }

    /** INPUT: Cấu hình và cờ kiểm định chặt. OUTPUT: Danh sách lỗi cấu hình. */
    public function validateData(array $data, bool $strict): array
    {
        $entryMode = strtolower(trim((string) ($data['entry_mode'] ?? 'always')));
        if ($entryMode !== '' && ! in_array($entryMode, ['always', 'buying_signal'], true)) {
            return [['code' => 'invalid_entry_mode', 'message' => "Chế độ cổng vào `{$entryMode}` không hợp lệ (chỉ nhận `always` hoặc `buying_signal`)."]];
        }

        // Bản nháp được lưu dở; chỉ bắt buộc đủ lịch khi xuất bản.
        if ($strict && ($data['trigger_type'] ?? null) === WorkflowDispatchInputDto::TRIGGER_SCHEDULE_CRON) {
            return array_map(
                static fn (string $message): array => ['code' => 'invalid_schedule', 'message' => $message],
                WorkflowScheduleConfig::errors($data),
            );
        }

        return [];
    }

    /** INPUT: Node, state, sự kiện và ngữ cảnh. OUTPUT: DTO kết quả; SIDE EFFECT: thực thi bước Workflow. */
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

        $storablePayload = array_diff_key($input->payload, array_flip([
            'conversation_context',
            'conversation_history_compact',
            'expected_debounce_token',
            'double_check_after_llm',
            'initiated_manual_draft',
            'bypass_entry_guard',
            'has_customer_attachments',
            'has_confirmed_order',
        ]));
        if ($storablePayload !== []) {
            $patch['trigger_payload'] = $storablePayload;
        }

        if (is_array($input->payload['initial_slots'] ?? null) && $input->payload['initial_slots'] !== []) {
            $patch['slots'] = $input->payload['initial_slots'];
        }

        return WorkflowStepResultDto::succeeded(
            nextHandle: 'out',
            statePatch: $patch,
            output: ['trigger_type' => $input->triggerType],
        );
    }
}
