<?php

namespace Modules\OmniInbox\DTOs;

/**
 * CHỨC NĂNG: DTO chuẩn hóa dữ liệu gửi đi qua Driver đa nền tảng.
 * Hỗ trợ text, ảnh/tệp đính kèm, nút bấm tương tác chuẩn hóa và platformOptions mở rộng.
 */
final readonly class OutboundMessageDto
{
    /**
     * @param  list<array<string, mixed>>  $attachments
     * @param  list<array<string, mixed>>  $buttons
     * @param  array<string, mixed>  $platformOptions
     */
    public function __construct(
        public string $recipientExternalId,
        public string $messageType = 'text',
        public ?string $text = null,
        public array $attachments = [],
        public array $buttons = [],
        public array $platformOptions = [],
    ) {}
}
