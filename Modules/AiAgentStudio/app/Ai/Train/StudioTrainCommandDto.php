<?php

namespace Modules\AiAgentStudio\Ai\Train;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến biểu diễn kết quả phân tích 1 lệnh hoặc
 * lượt tương tác tự nhiên trong hệ thống Train AI (`StudioTrainCommandDto`).
 * =====================================================================
 *
 * Dùng chung cho mọi kênh gọi vào `AiAgentStudio\Ai\Train` (Zalo/Messenger
 * OmniInbox, Web AI Studio Sandbox...).
 * =====================================================================
 */
final readonly class StudioTrainCommandDto
{
    public const CMD_QA = 'qa';
    public const CMD_GUIDE = 'guide';
    public const CMD_RULE = 'rule';
    public const CMD_EDIT = 'edit';
    public const CMD_DELETE = 'delete';
    public const CMD_LIST = 'list';
    public const CMD_TEST = 'test';
    public const CMD_RESET = 'reset';
    public const CMD_HELP = 'help';
    public const CMD_MENTION = 'mention';
    public const CMD_APPROVE_DRAFT = 'ok';
    public const CMD_CANCEL_DRAFT = 'cancel';

    public function __construct(
        public string $command,
        public string $rawCommand,
        public ?string $domainHint = null,
        public ?string $agentHint = null,
        public ?int $targetId = null,
        public string $body = '',
        public bool $requiresLlm = false,
    ) {}
}
