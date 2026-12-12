<?php

namespace Modules\OmniInbox\Ai\Memory;

use Modules\AiAgentStudio\DTOs\AgentRunResultDto;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Services\ConversationWorkChecklistService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ nhớ trạng thái công việc & phân tích AI (`ConversationInsightMemory`)
 * cho AI Agent OmniInbox.
 * =====================================================================
 *
 * Quản lý hai chiều trạng thái tư vấn của từng hội thoại:
 * - Đọc trạng thái Bộ sườn Công việc 3 chặng (`work_checklist_json`) đưa vào prompt.
 * - Chuẩn hóa mảng thuộc tính `ai_insights_json` (`summary`, `next_actions`,
 *   cửa sổ dấu kẹp) và `work_checklist_json` (trộn `stage_updates` tôn trọng
 *   `manual_override`) để lưu bền vững xuống `inbox_conversations`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - formatChecklistSection(): dựng mục `## 5. BỘ SƯỜN CÔNG VIỆC 3 CHẶNG CỦA HỘI THOẠI`.
 * - buildPersistenceAttributes(): dựng mảng cột `ai_insights_json` & `work_checklist_json`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboxConversation`, kết quả phân tích `$parsed`, `$windowMeta`, `AgentRunResultDto`.
 * - OUTPUT: Chuỗi mục checklist cho prompt hoặc mảng cột sẵn sàng lưu DB.
 * =====================================================================
 */
class ConversationInsightMemory
{
    public function __construct(
        protected readonly ConversationWorkChecklistService $workChecklist,
    ) {}

    /**
     * CHỨC NĂNG: Dựng mục `## 5. BỘ SƯỜN CÔNG VIỆC 3 CHẶNG CỦA HỘI THOẠI` đưa vào prompt AI.
     * INPUT: InboxConversation $conversation. OUTPUT: string.
     */
    public function formatChecklistSection(InboxConversation $conversation): string
    {
        return "## 5. BỘ SƯỜN CÔNG VIỆC 3 CHẶNG CỦA HỘI THOẠI\n"
            . $this->workChecklist->formatForPrompt($conversation);
    }

    /**
     * CHỨC NĂNG: Dựng mảng cột `ai_insights_json` & `work_checklist_json` để lưu đồng thời xuống DB.
     *
     * @param  array{reply_text: string, summary: string, stage_updates: array<string, bool>, next_actions: list<array<string, string>>, structured: bool}  $parsed
     * @param  array<string, mixed>  $windowMeta
     * @return array<string, mixed>
     */
    public function buildPersistenceAttributes(
        InboxConversation $conversation,
        array $parsed,
        array $windowMeta,
        AgentRunResultDto $result,
    ): array {
        $updates = [];

        if ($parsed['summary'] !== '' || $parsed['next_actions'] !== []) {
            $updates['ai_insights_json'] = [
                'summary'                => $parsed['summary'],
                'next_actions'           => $parsed['next_actions'],
                'checkpoint_message_id'  => $windowMeta['checkpoint_message_id'] ?? null,
                'window_from_message_id' => $windowMeta['window_from_message_id'] ?? null,
                'window_to_message_id'   => $windowMeta['window_to_message_id'] ?? null,
                'window_from_at'         => $windowMeta['window_from_at'] ?? null,
                'window_to_at'           => $windowMeta['window_to_at'] ?? null,
                'delta_messages_count'   => (int) ($windowMeta['delta_messages_count'] ?? 0),
                'customer_delta_count'   => (int) ($windowMeta['customer_delta_count'] ?? 0),
                'ai_delta_count'         => (int) ($windowMeta['ai_delta_count'] ?? 0),
                'updated_at'             => now()->toIso8601String(),
                'execution_id'           => $result->executionId,
                'ai_run_id'              => $result->aiRunId,
            ];
        }

        if ($parsed['stage_updates'] !== []) {
            $updates['work_checklist_json'] = $this->workChecklist->mergeAiStageUpdates(
                $conversation,
                $parsed['stage_updates'],
            );
        }

        return $updates;
    }
}
