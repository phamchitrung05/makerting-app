<?php

namespace Modules\OmniInbox\Ai\Learning;

use Illuminate\Support\Str;
use Modules\OmniInbox\Adapters\InboxLearningTaskCenterAdapter;
use Modules\OmniInbox\Enums\QaExampleSourceType;
use Modules\OmniInbox\Jobs\DistillConversationLearningJob;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\DTOs\CreateTaskRunDto;
use Modules\TaskCenter\Models\SystemTaskRun;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Quản lý vòng đời `SystemTaskRun` cho tác vụ AI Tự Học
 * (tạo task có dedupe, hủy shadow task bị thay thế, retry task thất bại)
 * tách khỏi `ConversationLearningService`.
 * =====================================================================
 */
class ConversationLearningTaskQueue
{
    public function __construct(
        protected readonly TaskTrackerContract $taskTracker,
    ) {}

    /**
     * CHỨC NĂNG: Tạo (hoặc tái sử dụng qua `dedupe_key`) bản ghi `SystemTaskRun` cho một phiên AI Tự Học.
     */
    public function createTaskRun(
        InboxConversation $conversation,
        string $sourceType,
        ?int $sourceMessageId = null,
        ?int $fromMessageId = null,
        ?int $toMessageId = null,
        ?int $initiatedBy = null,
        ?string $debounceToken = null,
        ?int $delaySeconds = null,
    ): SystemTaskRun {
        $conversation->loadMissing(['channel', 'contact']);

        $sourceLabel = QaExampleSourceType::tryFrom($sourceType)?->label() ?? $sourceType;
        $customerName = trim((string) ($conversation->contact?->display_name ?: "Hội thoại #{$conversation->id}"));
        $title = 'AI Tự Học — ' . Str::limit($customerName, 60, '') . " ({$sourceLabel})";

        $dedupeKey = $this->buildTaskRunDedupeKey(
            conversationId: $conversation->id,
            sourceType: $sourceType,
            sourceMessageId: $sourceMessageId,
            fromMessageId: $fromMessageId,
            toMessageId: $toMessageId,
            debounceToken: $debounceToken,
        );

        $meta = [
            'task_category'     => InboxLearningTaskCenterAdapter::CATEGORY_AI_LEARNING,
            'conversation_id'   => $conversation->id,
            'channel_id'        => $conversation->inbox_channel_id,
            'customer_name'     => $customerName,
            'source_type'       => $sourceType,
            'source_label'      => $sourceLabel,
            'source_message_id' => $sourceMessageId,
            'from_message_id'   => $fromMessageId,
            'to_message_id'     => $toMessageId,
            'debounce_token'    => $debounceToken,
            'last_message'      => $delaySeconds !== null && $delaySeconds > 0
                ? 'Đang chờ phiên tư vấn lắng xuống trước khi AI tự học...'
                : 'Đã đưa vào hàng đợi AI Tự Học...',
        ];

        return $this->taskTracker->create(new CreateTaskRunDto(
            dedupeKey: $dedupeKey,
            module: InboxLearningTaskCenterAdapter::MODULE,
            taskType: InboxLearningTaskCenterAdapter::TASK_TYPE,
            title: $title,
            channelGroupId: $conversation->channel?->channel_group_id !== null
                ? (string) $conversation->channel->channel_group_id
                : null,
            taskableType: 'inbox_conversation',
            taskableId: (string) $conversation->id,
            initiatedBy: $initiatedBy,
            meta: $meta,
        ));
    }

    /**
     * CHỨC NĂNG: Sinh khóa `dedupe_key` ổn định cho `SystemTaskRun` của phiên học.
     */
    public function buildTaskRunDedupeKey(
        int $conversationId,
        string $sourceType,
        ?int $sourceMessageId = null,
        ?int $fromMessageId = null,
        ?int $toMessageId = null,
        ?string $debounceToken = null,
    ): string {
        return sprintf(
            'inbox_ai_learning:%d:%s:%s:%s',
            $conversationId,
            $sourceType,
            $sourceMessageId ?? (($fromMessageId ?? 0) . '-' . ($toMessageId ?? 0)),
            $debounceToken ?: Str::random(8),
        );
    }

    /**
     * CHỨC NĂNG: Chạy lại thủ công 1 `SystemTaskRun` đang ở trạng thái `failed`.
     */
    public function retryTaskRun(SystemTaskRun $taskRun): SystemTaskRun
    {
        $meta = is_array($taskRun->meta_json) ? $taskRun->meta_json : [];
        $conversationId = (int) ($meta['conversation_id'] ?? $taskRun->taskable_id ?? 0);
        $sourceType = (string) ($meta['source_type'] ?? QaExampleSourceType::Manual->value);
        $sourceMessageId = isset($meta['source_message_id']) && $meta['source_message_id'] !== null
            ? (int) $meta['source_message_id']
            : null;
        $fromMessageId = isset($meta['from_message_id']) && $meta['from_message_id'] !== null
            ? (int) $meta['from_message_id']
            : null;
        $toMessageId = isset($meta['to_message_id']) && $meta['to_message_id'] !== null
            ? (int) $meta['to_message_id']
            : null;

        $requeued = $this->taskTracker->requeue(
            $taskRun->id,
            'Đang xếp hàng chạy lại AI Tự Học...',
        );

        DistillConversationLearningJob::dispatch(
            taskRunId: $requeued->id,
            conversationId: $conversationId,
            sourceType: $sourceType,
            sourceMessageId: $sourceMessageId,
            fromMessageId: $fromMessageId,
            toMessageId: $toMessageId,
            expectedDebounceToken: null,
        );

        return $requeued;
    }

    /**
     * CHỨC NĂNG: Hủy các task `owner_shadow` đang `queued` trước đó của cùng hội thoại khi có tin mới nối tiếp.
     */
    public function cancelSupersededShadowTasks(int $conversationId): void
    {
        $queuedShadows = SystemTaskRun::query()
            ->where('module', InboxLearningTaskCenterAdapter::MODULE)
            ->where('task_type', InboxLearningTaskCenterAdapter::TASK_TYPE)
            ->where('taskable_type', 'inbox_conversation')
            ->where('taskable_id', (string) $conversationId)
            ->where('status', SystemTaskRun::STATUS_QUEUED)
            ->get();

        foreach ($queuedShadows as $task) {
            $meta = is_array($task->meta_json) ? $task->meta_json : [];
            if (($meta['source_type'] ?? null) === QaExampleSourceType::OwnerShadow->value) {
                $this->taskTracker->cancel($task->id);
            }
        }
    }
}
