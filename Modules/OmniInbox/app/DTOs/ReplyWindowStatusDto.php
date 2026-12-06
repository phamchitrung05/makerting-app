<?php

namespace Modules\OmniInbox\DTOs;

use Carbon\CarbonImmutable;

/**
 * CHỨC NĂNG: DTO mô tả tình trạng cửa sổ thời gian phản hồi hợp lệ của nền tảng.
 */
final readonly class ReplyWindowStatusDto
{
    public function __construct(
        public bool $canSendFreeReply,
        public bool $requiresTagOrTemplate = false,
        public ?CarbonImmutable $expiresAt = null,
        public ?string $reason = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'can_send_free_reply'      => $this->canSendFreeReply,
            'requires_tag_or_template' => $this->requiresTagOrTemplate,
            'expires_at'               => $this->expiresAt?->toIso8601String(),
            'reason'                   => $this->reason,
        ];
    }
}
