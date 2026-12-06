<?php

namespace Modules\OmniInbox\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến chuẩn hóa dữ liệu tin nhắn gửi đi qua
 * Driver đa nền tảng.
 * =====================================================================
 *
 * Hỗ trợ văn bản, ảnh/tệp đính kèm, nút bấm tương tác chuẩn hóa và các
 * tùy chọn riêng theo nền tảng (`platformOptions`), tách biệt logic gửi tin
 * khỏi Eloquent Model.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(...): đóng gói người nhận, loại tin nhắn, nội dung, tệp, nút bấm.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : mã người nhận ngoài (`recipientExternalId`), text, attachments, buttons, options.
 * - OUTPUT: Readonly `OutboundMessageDto` truyền vào `InboxChannelDriverContract::send()`.
 * =====================================================================
 */
final readonly class OutboundMessageDto
{
    /**
     * CHỨC NĂNG: Khởi tạo DTO tin nhắn gửi ra nền tảng ngoài.
     * INPUT: string $recipientExternalId, string $messageType, ?string $text,
     *        array $attachments, array $buttons, array $platformOptions.
     * OUTPUT: instance OutboundMessageDto bất biến.
     *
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
