<?php

namespace Modules\OmniInbox\Ai\Learning;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Modules\AiAgentStudio\Services\Learning\EpisodeIngestionService;
use Modules\AiAgentStudio\Services\Learning\QaCandidateAnalyzerService;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Modules\OmniInbox\Enums\QaExampleSourceType;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Jobs\DistillConversationLearningJob;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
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
    protected readonly ConversationLearningWindowResolver $windowResolver;

    protected readonly ConversationLearningTaskQueue $taskQueue;

    public function __construct(
        protected readonly CoreAiGatewayContract $aiGateway,
        protected readonly QaDistillationPromptBuilder $promptBuilder,
        protected readonly ApprovedQaRepository $qaRepository,
        protected readonly TaskTrackerContract $taskTracker,
        ?ConversationLearningWindowResolver $windowResolver = null,
        ?ConversationLearningTaskQueue $taskQueue = null,
    ) {
        $this->windowResolver = $windowResolver ?? new ConversationLearningWindowResolver();
        $this->taskQueue = $taskQueue ?? new ConversationLearningTaskQueue($taskTracker);
    }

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
            $this->taskQueue->cancelSupersededShadowTasks($conversation->id);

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
        return $this->taskQueue->createTaskRun(
            conversation: $conversation,
            sourceType: $sourceType,
            sourceMessageId: $sourceMessageId,
            fromMessageId: $fromMessageId,
            toMessageId: $toMessageId,
            initiatedBy: $initiatedBy,
            debounceToken: $debounceToken,
            delaySeconds: $delaySeconds,
        );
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
        return $this->taskQueue->buildTaskRunDedupeKey(
            conversationId: $conversationId,
            sourceType: $sourceType,
            sourceMessageId: $sourceMessageId,
            fromMessageId: $fromMessageId,
            toMessageId: $toMessageId,
            debounceToken: $debounceToken,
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

        $messages = $this->windowResolver->resolveTargetMessages(
            conversation: $conversation,
            sourceType: $sourceType,
            sourceMessageId: $sourceMessageId,
            fromMessageId: $effectiveFromId,
            toMessageId: $toMessageId,
        );

        return $this->windowResolver->hasLearnableTextContent($messages, $editedMessage);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chạy lại thủ công 1 `SystemTaskRun` đang ở trạng thái `failed`.
     * =====================================================================
     */
    public function retryTaskRun(SystemTaskRun $taskRun): SystemTaskRun
    {
        return $this->taskQueue->retryTaskRun($taskRun);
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

        $messages = $this->windowResolver->resolveTargetMessages(
            conversation: $conversation,
            sourceType: $sourceType,
            sourceMessageId: $sourceMessageId,
            fromMessageId: $fromMessageId,
            toMessageId: $toMessageId,
        );

        $maxMessageId = $messages->max('id') !== null ? (int) $messages->max('id') : null;

        if (! $this->windowResolver->hasLearnableTextContent($messages, $editedMessage)) {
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
        $parsed = $this->windowResolver->extractExamplesFromResponse($response->data, $response->text);
        $parsedEpisodes = $this->windowResolver->extractEpisodesFromResponse($response->data, $response->text);

        $sourceMessageIds = $messages->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all();
        $piiContext = $conversation->contact ? [
            'display_name' => $conversation->contact->display_name,
            'phone'        => $conversation->contact->phone,
            'email'        => $conversation->contact->email,
            'address'      => $conversation->contact->address,
        ] : [];

        $useWaitingRoom = Schema::hasTable('ai_knowledge_candidates')
            && app()->bound(QaCandidateAnalyzerService::class);
        $candidateAnalyzer = $useWaitingRoom ? app(QaCandidateAnalyzerService::class) : null;

        $createdIds = [];
        $mergedCount = 0;
        foreach (array_slice($parsed, 0, $maxExamples) as $item) {
            $question = trim((string) ($item['customer_question'] ?? ''));
            $answer = trim((string) ($item['staff_answer'] ?? ''));
            if ($question === '' || $answer === '') {
                continue;
            }

            if ($candidateAnalyzer !== null) {
                $ingest = $candidateAnalyzer->ingestCandidate([
                    'knowledge_domain'       => 'chuyen_mon_tu_van',
                    'knowledge_type'         => 'qa',
                    'source_type'            => $sourceType,
                    'category'               => $item['category'] ?? null,
                    'question'               => $question,
                    'answer'                 => $answer,
                    'tags'                   => is_array($item['tags'] ?? null) ? $item['tags'] : [],
                    'source_module'          => ApprovedQaRepository::SOURCE_MODULE,
                    'source_conversation_id' => $conversation->id,
                    'source_message_ids'     => $sourceMessageId ? [$sourceMessageId] : $sourceMessageIds,
                    'answer_actor'           => (string) ($item['answer_actor'] ?? 'staff'),
                    'channel_scope_id'       => $conversation->inbox_channel_id,
                ], $piiContext);

                if ($ingest['candidate'] !== null && $ingest['action'] === 'created_candidate') {
                    $createdIds[] = (int) $ingest['candidate']->id;
                } elseif (in_array($ingest['action'], ['merged_duplicate_evidence', 'merged_pending_candidate'], true)) {
                    $mergedCount++;
                }

                continue;
            }

            if ($this->windowResolver->isDuplicateExample($conversation->id, $question)) {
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

        // Pha 2: Song song nạp các mảnh tình huống (`episodes`) tách biệt khỏi Q&A
        $episodesCount = 0;
        if (
            $parsedEpisodes !== []
            && Schema::hasTable('ai_learning_episodes')
            && app()->bound(EpisodeIngestionService::class)
        ) {
            /** @var EpisodeIngestionService $episodeIngester */
            $episodeIngester = app(EpisodeIngestionService::class);
            $wasCorrected = $sourceType === QaExampleSourceType::DraftEdit->value;
            foreach (array_slice($parsedEpisodes, 0, 3) as $ep) {
                $epRes = $episodeIngester->ingestEpisode([
                    'knowledge_domain'       => 'chuyen_mon_tu_van',
                    'channel_scope_id'       => $conversation->inbox_channel_id,
                    'source_module'          => ApprovedQaRepository::SOURCE_MODULE,
                    'conversation_id'        => $conversation->id,
                    'case_key'               => $ep['case_key'] ?? null,
                    'decision_message_id'    => $sourceMessageId ?? $maxMessageId,
                    'source_message_ids'     => $sourceMessageId ? [$sourceMessageId] : $sourceMessageIds,
                    'context_before'         => (string) ($ep['context_before'] ?? ''),
                    'signals'                => is_array($ep['signals'] ?? null) ? $ep['signals'] : [],
                    'observed_action'        => (string) ($ep['observed_action'] ?? ''),
                    'staff_response_excerpt' => (string) ($ep['staff_response_excerpt'] ?? ''),
                    'outcome'                => (string) ($ep['outcome'] ?? ($conversation->outcome ?: 'unknown')),
                    'actor_type'             => 'staff',
                    'was_staff_corrected'    => $wasCorrected,
                ], $piiContext);
                if ($epRes['episode'] !== null) {
                    $episodesCount++;
                }
            }
        }

        $this->advanceLastLearnedMessageId($conversation, $maxMessageId);

        if ($createdIds !== [] || $mergedCount > 0 || $episodesCount > 0) {
            ConversationUpdated::dispatch($conversation, null, 'ai_learning_updated');
        }

        return [
            'status'          => ($createdIds !== [] || $mergedCount > 0 || $episodesCount > 0) ? 'extracted' : 'no_valuable_qa',
            'created_count'   => count($createdIds),
            'merged_count'    => $mergedCount,
            'episodes_count'  => $episodesCount,
            'example_ids'     => $createdIds,
            'max_message_id'  => $maxMessageId,
            'provider_key'    => $response->providerKey,
            'remote_model_id' => $response->remoteModelId,
        ];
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
