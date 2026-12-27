<?php

namespace Modules\OmniInbox\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\OmniInbox\Ai\Learning\ConversationLearningService;
use Modules\OmniInbox\Enums\QaExampleSourceType;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\DTOs\TaskProgressUpdateDto;
use Modules\TaskCenter\Models\SystemTaskRun;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Job hàng đợi chạy ngầm `DistillConversationLearningJob`
 * cho tính năng AI Tự Học (có Auto-Retry giãn cách, không chặn job sau).
 * =====================================================================
 *
 * Cơ chế hoạt động:
 * - Chạy độc lập từng hội thoại trên queue `omniinbox.learning.queue`.
 * - Khi gặp lỗi mạng / timeout / rate-limit tạm thời và chưa hết `$tries`:
 *   cập nhật thông báo thử lại trên `SystemTaskRun`, đưa trạng thái về
 *   `queued` và gọi `$this->release($delay)` để worker lập tức chuyển sang
 *   chạy job tiếp theo (Job 2, 3, 4 không bị đứng chờ Job 1).
 * - Khi hết số lần thử lại hoặc gặp lỗi cứng: đánh dấu `SystemTaskRun` là
 *   `failed` để giữ cố định trên tab **AI Tự Học** chờ người dùng bấm Retry tay.
 * - Khi hoàn tất: đánh dấu `completed` → tự biến mất khỏi popup **AI Tự Học**.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - handle(): thực thi chắt lọc Q&A và cập nhật trạng thái `SystemTaskRun`.
 * - failed(): móc dự phòng khi worker dừng job đột ngột (timeout PHP).
 * - isTransientError(): phân biệt lỗi mạng/API tạm thời cần auto-retry.
 * - resolveBackoffDelay(): tính thời gian giãn cách theo lần thử lại.
 * =====================================================================
 */
class DistillConversationLearningJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;

    public int $timeout = 90;

    private const RETRYABLE_ERROR_CODES = [
        'provider_error',
        'network',
        'timeout',
        'rate_limit',
        'provider_timeout',
        'rate_limited',
        'http_error',
        'service_unavailable',
    ];

    protected ?string $resolvedTaskRunId = null;

    public function __construct(
        public readonly ?string $taskRunId,
        public readonly int $conversationId,
        public readonly string $sourceType,
        public readonly ?int $sourceMessageId = null,
        public readonly ?int $fromMessageId = null,
        public readonly ?int $toMessageId = null,
        public readonly ?string $expectedDebounceToken = null,
        public readonly ?int $initiatedBy = null,
    ) {
        $this->tries = max(1, (int) config('omniinbox.learning.retry_tries', 4));
        $this->timeout = max(30, (int) config('omniinbox.learning.timeout_seconds', 60) + 30);
        $this->afterCommit();
        $this->onQueue((string) config('omniinbox.learning.queue', 'ai_learning'));
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thực thi chắt lọc Q&A cho hội thoại kèm quản lý retry & TaskCenter.
     * =====================================================================
     */
    public function handle(
        ConversationLearningService $learningService,
        TaskTrackerContract $tracker,
    ): void {
        // Kiểm tra debounce cho luồng học thụ động trước khi tạo hoặc chạy SystemTaskRun.
        if ($this->expectedDebounceToken !== null) {
            $activeToken = Cache::get(ConversationLearningService::shadowDebounceCacheKey($this->conversationId));
            if ($activeToken !== null && $activeToken !== $this->expectedDebounceToken) {
                if ($this->taskRunId !== null) {
                    try {
                        $tracker->cancel($this->taskRunId);
                    } catch (Throwable) {
                        // Bỏ qua nếu bản ghi task không tồn tại.
                    }
                }

                return;
            }
        }

        $activeTaskRunId = $this->taskRunId;
        $effectiveFromId = $this->fromMessageId;

        if ($activeTaskRunId === null) {
            /** @var ?InboxConversation $conversation */
            $conversation = InboxConversation::query()
                ->with(['channel', 'contact'])
                ->find($this->conversationId);

            if ($conversation === null) {
                return;
            }

            // Nếu đã có lượt học thủ công / chốt Won xử lý tới `toMessageId` rồi hoặc không có nội dung học -> bỏ qua im lặng.
            if (! $learningService->hasPendingLearnableContent(
                conversation: $conversation,
                sourceType: $this->sourceType,
                sourceMessageId: $this->sourceMessageId,
                fromMessageId: $this->fromMessageId,
                toMessageId: $this->toMessageId,
            )) {
                return;
            }

            if ($this->sourceType !== QaExampleSourceType::DraftEdit->value) {
                $lastLearnedId = (int) ($conversation->last_learned_message_id ?? 0);
                if ($lastLearnedId > 0) {
                    $effectiveFromId = max((int) ($effectiveFromId ?? 0), $lastLearnedId);
                }
            }

            $taskRun = $learningService->createTaskRun(
                conversation: $conversation,
                sourceType: $this->sourceType,
                sourceMessageId: $this->sourceMessageId,
                fromMessageId: $effectiveFromId,
                toMessageId: $this->toMessageId,
                initiatedBy: $this->initiatedBy,
                debounceToken: $this->expectedDebounceToken ?: 'deferred',
                delaySeconds: null,
            );
            $activeTaskRunId = $taskRun->id;
        } else {
            try {
                $taskRun = $tracker->get($activeTaskRunId);
            } catch (Throwable) {
                return;
            }

            if ($taskRun->status === SystemTaskRun::STATUS_CANCELLED) {
                return;
            }
        }

        $this->resolvedTaskRunId = $activeTaskRunId;

        $tracker->start($activeTaskRunId);
        $tracker->progress($activeTaskRunId, new TaskProgressUpdateDto(
            progress: 25,
            message: 'Đang đọc đoạn hội thoại, ẩn danh PII và gọi LLM chắt lọc Q&A...',
            meta: [
                'current_attempt' => $this->currentAttempt(),
                'max_tries'       => $this->tries,
            ],
        ));

        try {
            $result = $learningService->distill(
                conversationId: $this->conversationId,
                sourceType: $this->sourceType,
                sourceMessageId: $this->sourceMessageId,
                fromMessageId: $effectiveFromId,
                toMessageId: $this->toMessageId,
            );

            $createdCount = (int) ($result['created_count'] ?? 0);
            $mergedCount = (int) ($result['merged_count'] ?? 0);
            $episodesCount = (int) ($result['episodes_count'] ?? 0);

            $summaryParts = [];
            if ($createdCount > 0) {
                $summaryParts[] = "{$createdCount} mẫu Q&A mới chờ duyệt";
            }
            if ($mergedCount > 0) {
                $summaryParts[] = "{$mergedCount} mẫu Q&A gộp bằng chứng";
            }
            if ($episodesCount > 0) {
                $summaryParts[] = "{$episodesCount} mảnh tình huống mới";
            }

            $summaryMsg = $summaryParts !== []
                ? 'Đã rút trích ' . implode(', ', $summaryParts) . '.'
                : 'Không có cặp Q&A hay tình huống mới cần lưu.';

            $tracker->complete($activeTaskRunId, [
                'last_message'    => $summaryMsg,
                'created_count'   => $createdCount,
                'merged_count'    => $mergedCount,
                'episodes_count'  => $episodesCount,
                'example_ids'     => $result['example_ids'] ?? [],
                'max_message_id'  => $result['max_message_id'] ?? null,
                'provider_key'    => $result['provider_key'] ?? null,
                'remote_model_id' => $result['remote_model_id'] ?? null,
                'distill_status'  => $result['status'] ?? 'completed',
            ]);
        } catch (Throwable $e) {
            $this->handleFailure($e, $tracker, $activeTaskRunId);
        }
    }

    /**
     * CHỨC NĂNG: Xử lý lỗi — tự động `release($delay)` nếu lỗi tạm thời & còn lượt thử;
     * ngược lại đánh dấu `failed` trên `SystemTaskRun` để người dùng bấm Retry tay.
     */
    protected function handleFailure(Throwable $e, TaskTrackerContract $tracker, string $activeTaskRunId): void
    {
        $errorCode = $e instanceof AiGatewayException ? $e->errorCode() : 'learning_execution_failed';
        $errorMessage = Str::limit($e->getMessage() ?: get_class($e), 500);
        $attempt = $this->currentAttempt();

        if ($this->shouldAutoRetry($e, $attempt)) {
            $delay = $this->resolveBackoffDelay($attempt);
            $nextAttempt = $attempt + 1;

            Log::warning('OmniInbox AI learning transient failure, releasing job for retry', [
                'task_run_id'     => $activeTaskRunId,
                'conversation_id' => $this->conversationId,
                'error_code'      => $errorCode,
                'attempt'         => $attempt,
                'max_tries'       => $this->tries,
                'delay_seconds'   => $delay,
                'message'         => $errorMessage,
            ]);

            $task = $tracker->get($activeTaskRunId);
            $meta = is_array($task->meta_json) ? $task->meta_json : [];
            $meta['last_message'] = "Lỗi mạng/AI tạm thời ({$errorCode}), sẽ tự thử lại lần {$nextAttempt}/{$this->tries} sau {$delay}s...";
            $meta['auto_retry_attempt'] = $attempt;
            $meta['last_transient_error'] = $errorMessage;

            $task->update([
                'status'    => SystemTaskRun::STATUS_QUEUED,
                'progress'  => 15,
                'meta_json' => $meta,
            ]);

            $this->release($delay);

            return;
        }

        Log::warning('OmniInbox AI learning failed and kept on AI Tự Học tab for manual retry', [
            'task_run_id'     => $activeTaskRunId,
            'conversation_id' => $this->conversationId,
            'error_code'      => $errorCode,
            'attempt'         => $attempt,
            'max_tries'       => $this->tries,
            'message'         => $errorMessage,
        ]);

        $tracker->fail($activeTaskRunId, $errorCode, $errorMessage);
    }

    /**
     * CHỨC NĂNG: Hook dự phòng khi Laravel Worker chấm dứt job đột ngột (vd: quá timeout).
     */
    public function failed(?Throwable $exception): void
    {
        $activeTaskRunId = $this->resolvedTaskRunId ?? $this->taskRunId;
        if ($activeTaskRunId === null) {
            return;
        }

        try {
            /** @var TaskTrackerContract $tracker */
            $tracker = app(TaskTrackerContract::class);
            $task = $tracker->get($activeTaskRunId);
            if (! $task->isFinished()) {
                $tracker->fail(
                    $activeTaskRunId,
                    'job_failed',
                    Str::limit($exception?->getMessage() ?: 'Tiến trình AI Tự Học gặp lỗi không xác định.', 500),
                );
            }
        } catch (Throwable) {
            // Bỏ qua nếu không thể cập nhật trạng thái khi worker tắt.
        }
    }

    /**
     * CHỨC NĂNG: Xác định có nên tự động `release($delay)` cho lỗi hiện tại hay không.
     */
    protected function shouldAutoRetry(Throwable $e, int $attempt): bool
    {
        if ($this->job === null || $attempt >= $this->tries) {
            return false;
        }

        if ($e instanceof AiGatewayException) {
            return in_array($e->errorCode(), self::RETRYABLE_ERROR_CODES, true);
        }

        return true;
    }

    /**
     * CHỨC NĂNG: Lấy số lần chạy hiện tại (>= 1).
     */
    protected function currentAttempt(): int
    {
        return $this->job !== null ? max(1, (int) $this->attempts()) : 1;
    }

    /**
     * CHỨC NĂNG: Tính thời gian chờ giãn cách (giây) trước khi thử lại lần tiếp theo.
     */
    protected function resolveBackoffDelay(int $attempt): int
    {
        $schedule = config('omniinbox.learning.retry_backoff_seconds', [10, 30, 60]);
        if (! is_array($schedule) || $schedule === []) {
            return 15;
        }

        $idx = min(max(0, $attempt - 1), count($schedule) - 1);

        return max(1, (int) $schedule[$idx]);
    }
}
