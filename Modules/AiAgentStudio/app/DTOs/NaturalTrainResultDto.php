<?php

namespace Modules\AiAgentStudio\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO kết quả xử lý một lệnh `/` hoặc lượt Train AI bằng
 * ngôn ngữ tự nhiên trong `AiAgentStudio\Ai\Train` (`NaturalTrainResultDto`).
 * =====================================================================
 */
final readonly class NaturalTrainResultDto
{
    public const INTENT_SIMULATE = 'simulate_consult';
    public const INTENT_TEACH = 'teach_or_correct';
    public const INTENT_EXPLAIN = 'chat_explain';
    public const INTENT_APPROVE = 'approve_draft';
    public const INTENT_CANCEL = 'cancel_draft';
    public const INTENT_COMMAND = 'command';

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  list<array<string, mixed>>  $attachments
     */
    public function __construct(
        public string $status,
        public string $intent,
        public string $reply,
        public string $command = '',
        public ?string $agentCode = null,
        public ?int $itemId = null,
        public ?int $draftItemId = null,
        public ?int $approvedItemId = null,
        public bool $shouldClearPendingDraft = false,
        public array $items = [],
        public array $attachments = [],
    ) {}
}
