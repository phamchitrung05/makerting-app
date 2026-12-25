<?php

namespace Modules\Core\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO đầu vào bất biến khi kích hoạt hoặc tiếp tục (`resume`)
 * một phiên chạy `AiWorkflow`.
 * =====================================================================
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Thông tin sự kiện trigger, khóa tương quan (`correlationType`/`correlationId`),
 *           tin nhắn mới (nếu có) và payload ngữ cảnh.
 * - OUTPUT: Readonly DTO truyền an toàn qua `WorkflowDispatcherContract`.
 * =====================================================================
 */
readonly class WorkflowDispatchInputDto
{
    public const TRIGGER_INBOX_MESSAGE = 'inbox_message';

    public const TRIGGER_SCHEDULE_CRON = 'schedule_cron';

    public const TRIGGER_DOMAIN_EVENT = 'domain_event';

    public const TRIGGER_MANUAL = 'manual';

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $triggerType,
        public string $correlationType,
        public ?int $correlationId = null,
        public ?int $workflowId = null,
        public ?string $workflowCode = null,
        public ?int $userId = null,
        public ?string $messageText = null,
        public array $payload = [],
        public bool $isSandbox = false,
        public bool $isShadow = false,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            triggerType: (string) ($data['trigger_type'] ?? self::TRIGGER_MANUAL),
            correlationType: (string) ($data['correlation_type'] ?? 'manual'),
            correlationId: isset($data['correlation_id']) ? (int) $data['correlation_id'] : null,
            workflowId: isset($data['workflow_id']) ? (int) $data['workflow_id'] : null,
            workflowCode: isset($data['workflow_code']) && $data['workflow_code'] !== '' ? (string) $data['workflow_code'] : null,
            userId: isset($data['user_id']) ? (int) $data['user_id'] : null,
            messageText: array_key_exists('message_text', $data) && $data['message_text'] !== null ? (string) $data['message_text'] : null,
            payload: is_array($data['payload'] ?? null) ? $data['payload'] : [],
            isSandbox: (bool) ($data['is_sandbox'] ?? false),
            isShadow: (bool) ($data['is_shadow'] ?? false),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'trigger_type'     => $this->triggerType,
            'correlation_type' => $this->correlationType,
            'correlation_id'   => $this->correlationId,
            'workflow_id'      => $this->workflowId,
            'workflow_code'    => $this->workflowCode,
            'user_id'          => $this->userId,
            'message_text'     => $this->messageText,
            'payload'          => $this->payload,
            'is_sandbox'       => $this->isSandbox,
            'is_shadow'        => $this->isShadow,
        ];
    }
}
