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
 * Chỉ quy định các năng lực cốt lõi để tương tác 2 chiều thống nhất giữa
 * Facebook Messenger, Zalo OA, Website Chat Widget, Telegram...
 * Nền tảng nào có OAuth 2.0 sẽ implement thêm `OAuthCapableDriverContract`.
 * =====================================================================
 */
interface InboxChannelDriverContract
{
    public function platform(): string;

    public function verifyWebhook(InboxChannel $channel, Request $request): bool;

    /**
     * @return list<InboundMessageDto>
     */
    public function parseWebhook(InboxChannel $channel, Request $request): array;

    public function checkReplyWindow(InboxChannel $channel, InboxConversation $conversation): ReplyWindowStatusDto;

    /**
     * @return array{external_message_id: ?string, delivery_status: string, raw: array<string, mixed>}
     */
    public function send(InboxChannel $channel, InboxConversation $conversation, OutboundMessageDto $message): array;

    /**
     * Kiểm tra kết nối và lấy thông tin kênh hiện hành từ nền tảng (nếu hỗ trợ).
     *
     * @return array{ok: bool, message: string, profile?: array<string, mixed>}
     */
    public function testConnection(InboxChannel $channel): array;
}
