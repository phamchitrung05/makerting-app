<?php

namespace Modules\Core\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng chỉ đọc (`Core`) cho phép module khác
 * (vd `OmniInbox`) lấy danh sách đơn hàng gần nhất gắn với đúng 1
 * `conversation_id` để nạp vào ngữ cảnh AI mà không mở quyền tra cứu
 * chéo đơn hàng của khách khác.
 * =====================================================================
 */
interface ConversationOrderSummaryContract
{
    /**
     * CHỨC NĂNG: Lấy tối đa `$limit` đơn hàng gần nhất (chưa hủy) của hội thoại.
     *
     * @return list<array{
     *   id: int,
     *   order_code: string,
     *   status: string,
     *   status_label: string,
     *   payment_status: string,
     *   total_amount: float,
     *   expected_delivery_at: ?string,
     *   items_summary: string,
     *   updated_at: ?string
     * }>
     */
    public function recentOrdersForConversation(int $conversationId, int $limit = 3): array;
}
