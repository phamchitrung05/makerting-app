<?php

namespace Modules\OmniInbox\Services\Training;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến biểu diễn kết quả phân tích 1 lệnh
 * trong Phòng Train AI (`TrainingCommandDto`).
 * =====================================================================
 *
 * Dùng để truyền dữ liệu chuẩn hóa giữa `TrainingCommandParser` và
 * `TrainingRoomService` cho 9 lệnh `/` + chế độ `@tag` Trainer.
 * =====================================================================
 */
final readonly class TrainingCommandDto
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
