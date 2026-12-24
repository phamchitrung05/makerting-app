<?php

namespace Modules\Core\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO kết quả thực thi bất biến của một Node trong `AiWorkflow`.
 * =====================================================================
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Trạng thái bước (`succeeded` | `paused` | `failed` | `skipped`),
 *           nhánh tiếp theo (`nextHandle`), phần cập nhật `statePatch`,
 *           thông tin tạm dừng/hẹn giờ và lỗi (nếu có).
 * - OUTPUT: Readonly DTO cho `WorkflowGraphRunner` quyết định đi tiếp hay neo chờ.
 * =====================================================================
 */
readonly class WorkflowStepResultDto
{
    public const STATUS_SUCCEEDED = 'succeeded';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SKIPPED = 'skipped';

    public const PAUSE_WAITING_INPUT = 'waiting_input';

    public const PAUSE_WAITING_APPROVAL = 'waiting_approval';

    /**
     * @param  array<string, mixed>  $statePatch
     * @param  list<string>|null  $missingSlots
     * @param  array<string, mixed>  $output
     * @param  list<array<string, mixed>>  $attachments
     */
    public function __construct(
        public string $status,
        public ?string $nextHandle = null,
        public array $statePatch = [],
        public ?array $missingSlots = null,
        public array $output = [],
        public ?string $replyText = null,
        public array $attachments = [],
        public ?string $pauseStatus = null,
        public ?int $timeoutSeconds = null,
        public ?string $timeoutHandle = null,
        public int|string|null $aiExecutionId = null,
        public ?string $errorMessage = null,
        public ?string $parkAtNodeId = null,
        public ?int $reminderCount = null,
        public ?string $deliveryMode = null,
    ) {}

    /**
     * Tạo kết quả bước thành công và đi tiếp sang cổng `$nextHandle`.
     *
     * @param  array<string, mixed>  $statePatch
     * @param  array<string, mixed>  $output
     * @param  list<array<string, mixed>>  $attachments
     */
    public static function succeeded(
        ?string $nextHandle = 'out',
        array $statePatch = [],
        array $output = [],
        ?string $replyText = null,
        array $attachments = [],
        int|string|null $aiExecutionId = null,
    ): self {
        return new self(
            status: self::STATUS_SUCCEEDED,
            nextHandle: $nextHandle,
            statePatch: $statePatch,
            output: $output,
            replyText: $replyText,
            attachments: $attachments,
            aiExecutionId: $aiExecutionId,
        );
    }

    /**
     * Tạo kết quả tạm dừng neo tại Node hiện tại (`waiting_input` hoặc `waiting_approval`).
     *
     * @param  array<string, mixed>  $statePatch
     * @param  list<string>|null  $missingSlots
     * @param  array<string, mixed>  $output
     * @param  list<array<string, mixed>>  $attachments
     */
    public static function paused(
        string $pauseStatus = self::PAUSE_WAITING_INPUT,
        array $statePatch = [],
        ?array $missingSlots = null,
        array $output = [],
        ?string $replyText = null,
        array $attachments = [],
        ?int $timeoutSeconds = null,
        ?string $timeoutHandle = 'timeout',
        int|string|null $aiExecutionId = null,
        ?string $parkAtNodeId = null,
        ?int $reminderCount = null,
        ?string $deliveryMode = null,
    ): self {
        return new self(
            status: self::STATUS_PAUSED,
            nextHandle: null,
            statePatch: $statePatch,
            missingSlots: $missingSlots,
            output: $output,
            replyText: $replyText,
            attachments: $attachments,
            pauseStatus: $pauseStatus,
            timeoutSeconds: $timeoutSeconds,
            timeoutHandle: $timeoutHandle,
            aiExecutionId: $aiExecutionId,
            parkAtNodeId: $parkAtNodeId,
            reminderCount: $reminderCount,
            deliveryMode: $deliveryMode,
        );
    }

    /**
     * Tạo kết quả thất bại kèm thông điệp lỗi rõ ràng.
     *
     * @param  array<string, mixed>  $output
     */
    public static function failed(
        string $errorMessage,
        ?string $nextHandle = 'error',
        array $output = [],
        int|string|null $aiExecutionId = null,
    ): self {
        return new self(
            status: self::STATUS_FAILED,
            nextHandle: $nextHandle,
            output: $output,
            aiExecutionId: $aiExecutionId,
            errorMessage: $errorMessage,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'status'          => $this->status,
            'next_handle'     => $this->nextHandle,
            'state_patch'     => $this->statePatch,
            'missing_slots'   => $this->missingSlots,
            'output'          => $this->output,
            'reply_text'      => $this->replyText,
            'attachments'     => $this->attachments,
            'pause_status'    => $this->pauseStatus,
            'timeout_seconds' => $this->timeoutSeconds,
            'timeout_handle'  => $this->timeoutHandle,
            'ai_execution_id' => $this->aiExecutionId,
            'error_message'   => $this->errorMessage,
            'park_at_node_id' => $this->parkAtNodeId,
            'reminder_count'  => $this->reminderCount,
            'delivery_mode'   => $this->deliveryMode,
        ];
    }
}
