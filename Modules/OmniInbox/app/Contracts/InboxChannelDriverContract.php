<?php

namespace Modules\OmniInbox\Contracts;

use Illuminate\Http\Request;
use Modules\OmniInbox\DTOs\InboundMessageDto;
use Modules\OmniInbox\DTOs\OutboundMessageDto;
use Modules\OmniInbox\DTOs\ReplyWindowStatusDto;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng chuẩn cho mọi Driver nền tảng chat của OmniInbox.
 * =====================================================================
 *
 * Quy định các năng lực cốt lõi để tương tác 2 chiều thống nhất giữa
 * Facebook Messenger, Zalo OA, Website Chat Widget, Telegram...
 * Nền tảng nào có OAuth 2.0 sẽ implement thêm `OAuthCapableDriverContract`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - platform(): trả về mã nền tảng tương ứng với enum `InboxPlatform`.
 * - verifyWebhook(InboxChannel $channel, Request $request): xác thực GET/POST webhook.
 * - parseWebhook(InboxChannel $channel, Request $request): chuẩn hóa payload thành DTO.
 * - checkReplyWindow(InboxChannel $channel, InboxConversation $conversation): kiểm tra cửa sổ trả lời.
 * - send(InboxChannel $channel, InboxConversation $conversation, OutboundMessageDto $message): gửi tin đi.
 * - testConnection(InboxChannel $channel): kiểm tra token và đọc hồ sơ kênh từ nền tảng.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboxChannel`, `InboxConversation`, `Request`, `OutboundMessageDto`.
 * - OUTPUT: bool, danh sách `InboundMessageDto`, `ReplyWindowStatusDto`, mảng kết quả gửi/kiểm tra.
 * =====================================================================
 */
interface InboxChannelDriverContract
{
    /**
     * CHỨC NĂNG: Trả về mã định danh nền tảng của driver.
     * INPUT: không. OUTPUT: string.
     */
    public function platform(): string;

    /**
     * CHỨC NĂNG: Xác minh tính hợp lệ của yêu cầu webhook (challenge GET hoặc chữ ký POST).
     * INPUT: InboxChannel $channel, Request $request. OUTPUT: bool.
     */
    public function verifyWebhook(InboxChannel $channel, Request $request): bool;

    /**
     * CHỨC NĂNG: Bóc tách payload webhook thành danh sách DTO tin nhắn đến chuẩn hóa.
     * INPUT: InboxChannel $channel, Request $request. OUTPUT: list<InboundMessageDto>.
     *
     * @return list<InboundMessageDto>
     */
    public function parseWebhook(InboxChannel $channel, Request $request): array;

    /**
     * CHỨC NĂNG: Kiểm tra hội thoại có đang nằm trong cửa sổ cho phép trả lời tự do hay không.
     * INPUT: InboxChannel $channel, InboxConversation $conversation. OUTPUT: ReplyWindowStatusDto.
     */
    public function checkReplyWindow(InboxChannel $channel, InboxConversation $conversation): ReplyWindowStatusDto;

    /**
     * CHỨC NĂNG: Gửi tin nhắn văn bản/tệp/nút bấm ra nền tảng ngoài.
     * INPUT: InboxChannel $channel, InboxConversation $conversation, OutboundMessageDto $message.
     * OUTPUT: array{external_message_id: ?string, delivery_status: string, raw: array<string, mixed>}.
     *
     * @return array{external_message_id: ?string, delivery_status: string, raw: array<string, mixed>}
     */
    public function send(InboxChannel $channel, InboxConversation $conversation, OutboundMessageDto $message): array;

    /**
     * CHỨC NĂNG: Kiểm tra kết nối và lấy thông tin kênh hiện hành từ nền tảng (nếu hỗ trợ).
     * INPUT: InboxChannel $channel. OUTPUT: array{ok: bool, message: string, profile?: array<string, mixed>}.
     *
     * @return array{ok: bool, message: string, profile?: array<string, mixed>}
     */
    public function testConnection(InboxChannel $channel): array;
}
