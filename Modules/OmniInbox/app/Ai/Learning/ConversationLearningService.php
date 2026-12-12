<?php

namespace Modules\OmniInbox\Ai\Learning;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Modules\OmniInbox\Adapters\InboxLearningTaskCenterAdapter;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\QaExampleSourceType;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Jobs\DistillConversationLearningJob;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Models\InboxQaExample;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\DTOs\CreateTaskRunDto;
use Modules\TaskCenter\Models\SystemTaskRun;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ điều phối nghiệp vụ AI Tự Học (`ConversationLearningService`)
 * tách biệt hoàn toàn khỏi luồng trả lời realtime `ConversationAiOrchestrator`.
 * =====================================================================
 *
 * Đảm nhận 3 vai trò chính:
 * 1. `enqueue()`      : Tạo `SystemTaskRun` (category `ai_learning`) & đẩy
 *                       `DistillConversationLearningJob` lên hàng đợi (hỗ trợ
 *                       delay debounce cho nhóm Chủ shop và tự hủy task shadow cũ bị thay thế).
 * 2. `retryTaskRun()` : Đưa task `failed` về `queued` qua `TaskTrackerContract::requeue()`
 *                       và đẩy lại Job chạy ngay với đúng phạm vi tin nhắn đã lưu.
 * 3. `distill()`      : Lấy đoạn tin chưa học, gọi `CoreAiGatewayContract::executeStructured()`,
 *                       chống trùng lặp, lưu `InboxQaExample` (`is_approved = false`),
 *                       tiến `last_learned_message_id` và bắn `ConversationUpdated`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - enqueue(): xếp hàng tác vụ tự học cho 1 hội thoại (từ sửa nháp, chốt won, shadow, hoặc bấm tay).
 * - retryTaskRun(): chạy lại thủ công 1 `SystemTaskRun` đang `failed`.
 * - distill(): thực thi lõi gọi LLM chắt lọc Q&A và lưu xuống `inbox_qa_examples`.
 * - resolveTargetMessages(): xác định chính xác tập tin nhắn cần học theo từng nguồn.
 * - isDuplicateQuestion(): chống tạo mẫu Q&A trùng ý trong cùng hội thoại.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboxConversation`, `$sourceType`, phạm vi tin nhắn và `SystemTaskRun`.
 * - OUTPUT: `SystemTaskRun` (khi xếp hàng/retry) hoặc mảng thống kê bài học mới tạo (khi distill).
 * =====================================================================
 */
class ConversationLearningService
{
    public function __construct(
        protected readonly CoreAiGatewayContract $aiGateway,
        protected readonly QaDistillationPromptBuilder $promptBuilder,
        protected readonly ApprovedQaRepository $qaRepository,
        protected readonly TaskTrackerContract $taskTracker,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo `SystemTaskRun` (`ai_learning`) và đẩy Job học lên hàng đợi.
     * =====================================================================
     *
     * @return ?SystemTaskRun null nếu không có tin nhắn hợp lệ cần học.
     */
    public function enqueue(
        InboxConversation $conversation,
        string $sourceType,
        ?int $sourceMessageId = null,
        ?int $initiatedBy = null,
        ?int $delaySeconds = null,
        ?string $debounceToken = null,
        bool $forceFullWindow = false,
    ): ?SystemTaskRun {
        $conversation->loadMissing(['channel', 'contact']);

        $latestMessageId = (int) ($conversation->messages()->max('id') ?? 0);
        if ($latestMessageId <= 0) {
            return null;
        }

        $fromMessageId = null;
        $toMessageId = $latestMessageId;

        if ($sourceType === QaExampleSourceType::DraftEdit->value && $sourceMessageId !== null) {
            $toMessageId = $sourceMessageId;
        } elseif (! $forceFullWindow) {
            $lastLearnedId = (int) ($conversation->last_learned_message_id ?? 0);
            if ($lastLearnedId >= $latestMessageId) {
                return null;
            }
            $fromMessageId = $lastLearnedId > 0 ? $lastLearnedId : null;
        }

        // Với chế độ học thụ động có delay (OwnerShadow, chờ 15 phút):
        // chưa tạo `SystemTaskRun` ngay để popup "AI Tự Học" không quay loading suốt 15 phút chờ;
        // Job sẽ tự kiểm tra token + `last_learned_message_id` và chỉ tạo `SystemTaskRun` đúng lúc bắt đầu học.
        if ($sourceType === QaExampleSourceType::OwnerShadow->value) {
            $this->cancelSupersededShadowTasks($conversation->id);

            if ($delaySeconds !== null && $delaySeconds > 0) {
                DistillConversationLearningJob::dispatch(
                    taskRunId: null,
                    conversationId: $conversation->id,
                    sourceType: $sourceType,
                    sourceMessageId: $sourceMessageId,
                    fromMessageId: $fromMessageId,
                    toMessageId: $toMessageId,
                    expectedDebounceToken: $debounceToken,
                    initiatedBy: $initiatedBy,
                )->delay(now()->addSeconds($delaySeconds));

                return null;
            }
        }

        $taskRun = $this->createTaskRun(
            conversation: $conversation,
            sourceType: $sourceType,
            sourceMessageId: $sourceMessageId,
            fromMessageId: $fromMessageId,
            toMessageId: $toMessageId,
            initiatedBy: $initiatedBy,
            debounceToken: $debounceToken,
            delaySeconds: $delaySeconds,
        );

        $pending = DistillConversationLearningJob::dispatch(
            taskRunId: $taskRun->id,
            conversationId: $conversation->id,
            sourceType: $sourceType,
            sourceMessageId: $sourceMessageId,
            fromMessageId: $fromMessageId,
            toMessageId: $toMessageId,
            expectedDebounceToken: $debounceToken,
            initiatedBy: $initiatedBy,
        );

        if ($delaySeconds !== null && $delaySeconds > 0) {
            $pending->delay(now()->addSeconds($delaySeconds));
        }

        return $taskRun;
    }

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
     * CHỨC NĂNG: Kiểm tra nhanh phiên học trì hoãn có còn tin chưa học & có nội dung văn bản hợp lệ không
     * trước khi tạo `SystemTaskRun` hiển thị trên popup AI Tự Học.
     */
    public function hasPendingLearnableContent(
        InboxConversation $conversation,
        string $sourceType,
        ?int $sourceMessageId = null,
        ?int $fromMessageId = null,
        ?int $toMessageId = null,
    ): bool {
        if ($sourceType !== QaExampleSourceType::DraftEdit->value && $toMessageId !== null) {
            $lastLearnedId = (int) ($conversation->last_learned_message_id ?? 0);
            if ($lastLearnedId >= $toMessageId) {
                return false;
            }
        }

        $effectiveFromId = $fromMessageId;
        if ($sourceType !== QaExampleSourceType::DraftEdit->value) {
            $lastLearnedId = (int) ($conversation->last_learned_message_id ?? 0);
            if ($lastLearnedId > 0) {
                $effectiveFromId = max((int) ($effectiveFromId ?? 0), $lastLearnedId);
            }
        }

        $editedMessage = ($sourceType === QaExampleSourceType::DraftEdit->value && $sourceMessageId !== null)
            ? InboxMessage::query()
                ->where('conversation_id', $conversation->id)
                ->find($sourceMessageId)
            : null;

        $messages = $this->resolveTargetMessages(
            conversation: $conversation,
            sourceType: $sourceType,
            sourceMessageId: $sourceMessageId,
            fromMessageId: $effectiveFromId,
            toMessageId: $toMessageId,
        );

        return $this->hasLearnableTextContent($messages, $editedMessage);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chạy lại thủ công 1 `SystemTaskRun` đang ở trạng thái `failed`.
     * =====================================================================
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
     * =====================================================================
     * CHỨC NĂNG: Thực thi gọi LLM chắt lọc Q&A từ hội thoại và lưu `inbox_qa_examples`.
     * =====================================================================
     *
     * @return array{status: string, created_count: int, example_ids: list<int>, max_message_id: ?int, provider_key: ?string, remote_model_id: ?string}
     */
    public function distill(
        int $conversationId,
        string $sourceType,
        ?int $sourceMessageId = null,
        ?int $fromMessageId = null,
        ?int $toMessageId = null,
    ): array {
        /** @var ?InboxConversation $conversation */
        $conversation = InboxConversation::query()
            ->with(['channel', 'contact'])
            ->find($conversationId);

        if ($conversation === null) {
            return [
                'status'          => 'skipped_not_found',
                'created_count'   => 0,
                'example_ids'     => [],
                'max_message_id'  => null,
                'provider_key'    => null,
                'remote_model_id' => null,
            ];
        }

        $editedMessage = ($sourceType === QaExampleSourceType::DraftEdit->value && $sourceMessageId !== null)
            ? InboxMessage::query()
                ->where('conversation_id', $conversation->id)
                ->find($sourceMessageId)
            : null;

        $messages = $this->resolveTargetMessages(
            conversation: $conversation,
            sourceType: $sourceType,
            sourceMessageId: $sourceMessageId,
            fromMessageId: $fromMessageId,
            toMessageId: $toMessageId,
        );

        $maxMessageId = $messages->max('id') !== null ? (int) $messages->max('id') : null;

        if (! $this->hasLearnableTextContent($messages, $editedMessage)) {
            $this->advanceLastLearnedMessageId($conversation, $maxMessageId);

            return [
                'status'          => 'skipped_no_content',
                'created_count'   => 0,
                'example_ids'     => [],
                'max_message_id'  => $maxMessageId,
                'provider_key'    => null,
                'remote_model_id' => null,
            ];
        }

        $maxExamples = max(1, (int) config('omniinbox.learning.max_examples_per_run', 3));
        $promptBundle = $this->promptBuilder->buildForConversation(
            conversation: $conversation,
            messages: $messages,
            sourceType: $sourceType,
            editedMessage: $editedMessage,
            maxExamples: $maxExamples,
        );

        $modelTarget = app(OmniInboxConfigService::class)->resolveAiModelTarget(analysisOnly: true);
        $messagesPayload = [];
        if (trim((string) ($promptBundle['system'] ?? '')) !== '') {
            $messagesPayload[] = ['role' => 'system', 'content' => $promptBundle['system']];
        }
        $messagesPayload[] = ['role' => 'user', 'content' => $promptBundle['prompt']];

        $request = new AiStructuredRequest(
            messages: $messagesPayload,
            schema: $this->promptBuilder->jsonSchema($maxExamples),
            options: [
                'temperature' => 0.2,
                'max_tokens'  => 1400,
                'timeout'     => max(20, (int) config('omniinbox.learning.timeout_seconds', 60)),
            ],
            providerKey: $modelTarget['provider_key'],
            modelId: $modelTarget['model_id'],
            module: 'omniinbox',
            operation: 'inbox_ai_learning',
        );

        $response = $this->aiGateway->executeStructured($request);
        $parsed = $this->extractExamplesFromResponse($response->data, $response->text);

        $createdIds = [];
        foreach (array_slice($parsed, 0, $maxExamples) as $item) {
            $question = trim((string) ($item['customer_question'] ?? ''));
            $answer = trim((string) ($item['staff_answer'] ?? ''));
            if ($question === '' || $answer === '') {
                continue;
            }

            if ($this->isDuplicateExample($conversation->id, $question, $sourceMessageId, $sourceType)) {
                continue;
            }

            $created = $this->qaRepository->createExample([
                'inbox_channel_id'       => $conversation->inbox_channel_id,
                'source_conversation_id' => $conversation->id,
                'source_message_id'      => $sourceMessageId,
                'source_type'            => $sourceType,
                'category'               => $item['category'] ?? null,
                'customer_question'      => $question,
                'ai_original_answer'     => $editedMessage?->ai_suggested_content,
                'staff_answer'           => $answer,
                'tags_json'              => is_array($item['tags'] ?? null) ? $item['tags'] : [],
                'is_approved'            => false,
            ], $conversation->contact, anonymize: true);

            $createdIds[] = (int) $created->id;
        }

        $this->advanceLastLearnedMessageId($conversation, $maxMessageId);

        if ($createdIds !== []) {
            ConversationUpdated::dispatch($conversation, null, 'ai_learning_updated');
        }

        return [
            'status'          => $createdIds !== [] ? 'extracted' : 'no_valuable_qa',
            'created_count'   => count($createdIds),
            'example_ids'     => $createdIds,
            'max_message_id'  => $maxMessageId,
            'provider_key'    => $response->providerKey,
            'remote_model_id' => $response->remoteModelId,
        ];
    }

    /**
     * CHỨC NĂNG: Tải tập tin nhắn mục tiêu theo nguồn học (sửa nháp / đoạn chưa học / toàn phiên).
     *
     * @return Collection<int, InboxMessage>
     */
    protected function resolveTargetMessages(
        InboxConversation $conversation,
        string $sourceType,
        ?int $sourceMessageId,
        ?int $fromMessageId,
        ?int $toMessageId,
    ): Collection {
        $maxMessages = max(10, (int) config('omniinbox.learning.max_messages_per_run', 40));

        if ($sourceType === QaExampleSourceType::DraftEdit->value && $sourceMessageId !== null) {
            return $conversation->messages()
                ->reorder()
                ->where('id', '<=', $sourceMessageId)
                ->orderByDesc('id')
                ->limit(12)
                ->get()
                ->reverse()
                ->values();
        }

        $query = $conversation->messages()->reorder();
        if ($fromMessageId !== null && $fromMessageId > 0) {
            $query->where('id', '>', $fromMessageId);
        } elseif ($sourceType !== QaExampleSourceType::Manual->value && $conversation->last_learned_message_id !== null) {
            $query->where('id', '>', (int) $conversation->last_learned_message_id);
        }

        if ($toMessageId !== null && $toMessageId > 0) {
            $query->where('id', '<=', $toMessageId);
        }

        return $query
            ->orderByDesc('id')
            ->limit($maxMessages)
            ->get()
            ->reverse()
            ->values();
    }

    /**
     * CHỨC NĂNG: Kiểm tra đoạn tin nhắn có đủ nội dung chữ từ khách & shop để gọi LLM không.
     *
     * @param  Collection<int, InboxMessage>  $messages
     */
    protected function hasLearnableTextContent(Collection $messages, ?InboxMessage $editedMessage): bool
    {
        if ($editedMessage !== null && trim((string) ($editedMessage->content ?? '')) !== '') {
            return true;
        }

        $hasCustomerText = false;
        $hasStaffOrOwnerText = false;

        foreach ($messages as $m) {
            $content = trim((string) ($m->content ?? ''));
            if ($content === '' || in_array(mb_strtolower($content, 'UTF-8'), ['/ai on', '/ai off'], true)) {
                continue;
            }

            if ($m->direction === MessageDirection::Inbound->value) {
                $hasCustomerText = true;
            } elseif (
                $m->direction === MessageDirection::Outbound->value
                && in_array($m->sender_type, [MessageSenderType::Staff->value, MessageSenderType::AiAuto->value], true)
            ) {
                $hasStaffOrOwnerText = true;
            }
        }

        return $hasCustomerText && $hasStaffOrOwnerText;
    }

    /**
     * CHỨC NĂNG: Trích xuất danh sách `examples` từ dữ liệu structured hoặc chuỗi JSON fallback.
     *
     * @param  ?array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    protected function extractExamplesFromResponse(?array $data, string $text): array
    {
        $payload = $data;
        if (! is_array($payload)) {
            $trimmed = trim($text);
            if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/s', $trimmed, $m) === 1) {
                $trimmed = trim($m[1]);
            }
            $decoded = json_decode($trimmed, true);
            $payload = is_array($decoded) ? $decoded : [];
        }

        if (array_key_exists('has_valuable_qa', $payload) && ! $payload['has_valuable_qa']) {
            return [];
        }

        $rawExamples = $payload['examples'] ?? [];
        if (! is_array($rawExamples)) {
            return [];
        }

        return array_values(array_filter($rawExamples, static fn ($item): bool => is_array($item)));
    }

    /**
     * CHỨC NĂNG: Chống tạo trùng mẫu Q&A trong cùng hội thoại (theo `source_message_id` hoặc câu hỏi gần giống).
     */
    protected function isDuplicateExample(
        int $conversationId,
        string $question,
        ?int $sourceMessageId,
        string $sourceType,
    ): bool {
        if ($sourceType === QaExampleSourceType::DraftEdit->value && $sourceMessageId !== null) {
            $existsByMsg = InboxQaExample::query()
                ->where('source_conversation_id', $conversationId)
                ->where('source_message_id', $sourceMessageId)
                ->where('source_type', QaExampleSourceType::DraftEdit->value)
                ->exists();

            if ($existsByMsg) {
                return true;
            }
        }

        $normalizedNew = Str::ascii(mb_strtolower(trim($question), 'UTF-8'));
        $existingQuestions = InboxQaExample::query()
            ->where('source_conversation_id', $conversationId)
            ->orderByDesc('id')
            ->limit(25)
            ->pluck('customer_question');

        foreach ($existingQuestions as $existing) {
            $normalizedExisting = Str::ascii(mb_strtolower(trim((string) $existing), 'UTF-8'));
            if ($normalizedExisting === $normalizedNew) {
                return true;
            }

            $pct = 0.0;
            similar_text($normalizedExisting, $normalizedNew, $pct);
            if ($pct >= 88.0) {
                return true;
            }
        }

        return false;
    }

    /**
     * CHỨC NĂNG: Tiến mốc `last_learned_message_id` đơn điệu (không bao giờ lùi).
     */
    protected function advanceLastLearnedMessageId(InboxConversation $conversation, ?int $maxMessageId): void
    {
        if ($maxMessageId === null || $maxMessageId <= 0) {
            return;
        }

        $current = (int) ($conversation->last_learned_message_id ?? 0);
        if ($maxMessageId > $current) {
            $conversation->forceFill(['last_learned_message_id' => $maxMessageId])->save();
        }
    }

    /**
     * CHỨC NĂNG: Hủy các task `owner_shadow` đang `queued` trước đó của cùng hội thoại khi có tin mới nối tiếp.
     */
    protected function cancelSupersededShadowTasks(int $conversationId): void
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

    /**
     * CHỨC NĂNG: Khóa cache lưu debounce token học thụ động theo từng hội thoại.
     */
    public static function shadowDebounceCacheKey(int $conversationId): string
    {
        return "omni_inbox:learning_shadow_token:{$conversationId}";
    }

    /**
     * CHỨC NĂNG: Ghi nhận debounce token mới vào Cache cho luồng học thụ động.
     */
    public function storeShadowDebounceToken(int $conversationId, string $token, int $delaySeconds): void
    {
        Cache::put(
            self::shadowDebounceCacheKey($conversationId),
            $token,
            now()->addSeconds(max(60, $delaySeconds + 300)),
        );
    }
}
