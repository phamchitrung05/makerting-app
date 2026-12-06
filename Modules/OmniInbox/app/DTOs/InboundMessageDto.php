<?php

namespace Modules\OmniInbox\DTOs;

use Carbon\CarbonImmutable;

/**
 * CHỨC NĂNG: DTO chuẩn hóa một tin nhắn hoặc sự kiện đến từ mọi nền tảng chat.
 */
final readonly class InboundMessageDto
{
    /**
     * @param  list<array<string, mixed>>  $attachments
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $rawPayload
     */
    public function __construct(
        public string $externalUserId,
        public ?string $externalMessageId = null,
        public string $messageType = 'text',
        public ?string $content = null,
        public array $attachments = [],
        public ?CarbonImmutable $sentAt = null,
        public ?string $senderDisplayName = null,
        public ?string $senderAvatarUrl = null,
        public array $context = [],
        public array $rawPayload = [],
    ) {}
}
