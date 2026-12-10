<?php

namespace Modules\OmniInbox\DTOs;

use Carbon\CarbonImmutable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến chuẩn hóa tin nhắn hoặc sự kiện đến từ mọi
 * nền tảng chat vào hệ thống OmniInbox.
 * =====================================================================
 *
 * Là dữ liệu đầu ra của `InboxChannelDriverContract::parseWebhook()` và
 * đầu vào của `InboundMessageIngestService::ingest()`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(...): đóng gói thông tin người gửi, nội dung, đính kèm và payload gốc.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : các trường tin nhắn đã chuẩn hóa từ webhook từng nền tảng.
 * - OUTPUT: Readonly `InboundMessageDto`.
 * =====================================================================
 */
final readonly class InboundMessageDto
{
    /**
     * CHỨC NĂNG: Khởi tạo DTO tin nhắn đến chuẩn hóa đa nền tảng.
     * INPUT: string $externalUserId, ?string $externalMessageId, string $messageType,
     *        ?string $content, array $attachments, ?CarbonImmutable $sentAt,
     *        ?string $senderDisplayName, ?string $senderAvatarUrl, array $context, array $rawPayload.
     * OUTPUT: instance InboundMessageDto bất biến.
     *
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
        public bool $isEcho = false,
        public string $threadType = 'user',
        public ?string $threadTitle = null,
        public string $senderRole = 'customer',
        public ?string $senderUid = null,
    ) {}
}
