<?php

namespace Modules\OmniInbox\Contracts;

use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng tùy chọn cho Driver hỗ trợ gửi trạng thái
 * đang nhập / đã xem (`sender_action`) về phía khách hàng.
 * =====================================================================
 *
 * Tách riêng khỏi `InboxChannelDriverContract` để các nền tảng không hỗ trợ
 * API typing công khai (như Zalo OA v3) không phải cài đặt hàm rỗng.
 * Hiện áp dụng cho Facebook Messenger (`typing_on`, `typing_off`, `mark_seen`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - sendTypingIndicator(InboxChannel $channel, InboxConversation $conversation, string $action):
 *   gửi tín hiệu trạng thái đang soạn tin về nền tảng của khách.
 *
 * INPUT/OUTPUT CỦA INTERFACE (tổng thể):
 * - INPUT : `InboxChannel`, `InboxConversation` và `$action`.
 * - OUTPUT: void (best-effort, không ném lỗi làm gián đoạn luồng trả lời).
 * =====================================================================
 */
interface TypingIndicatorDriverContract
{
    /**
     * CHỨC NĂNG: Gửi trạng thái đang gõ (`typing_on`) hoặc `typing_off`/`mark_seen` sang máy khách hàng.
     * INPUT: InboxChannel $channel, InboxConversation $conversation, string $action.
     * OUTPUT: void.
     */
    public function sendTypingIndicator(
        InboxChannel $channel,
        InboxConversation $conversation,
        string $action = 'typing_on',
    ): void;
}
