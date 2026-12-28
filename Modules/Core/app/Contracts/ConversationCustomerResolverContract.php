<?php

namespace Modules\Core\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng liên kết/tạo Khách hàng CRM từ 1 hội thoại
 * chat (đặt tại Tầng 0 `Core` để `Order` không phụ thuộc ngược `OmniInbox`).
 * =====================================================================
 *
 * `Modules/OmniInbox` cài đặt thật qua `InboxConversationCustomerResolver`
 * (tái sử dụng `InboxCustomerLinkService`), còn `Modules/Order` chỉ gọi
 * qua interface này khi tạo đơn nháp từ khung chat.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `conversationId` cùng các trường fallback tên/SĐT/địa chỉ.
 * - OUTPUT: `?int` ID bản ghi `customers` (hoặc `null` nếu không đủ dữ liệu / trùng SĐT mơ hồ / phòng nội bộ).
 * =====================================================================
 */
interface ConversationCustomerResolverContract
{
    /**
     * CHỨC NĂNG: Trả về `customer_id` đã liên kết (hoặc tự tìm theo SĐT / tạo mới và gắn vào contact)
     * cho một hội thoại OmniInbox.
     *
     * INPUT: int $conversationId, ?string $fallbackName, ?string $fallbackPhone, ?string $fallbackAddress.
     * OUTPUT: ?int.
     */
    public function resolveOrCreateCustomerIdForConversation(
        int $conversationId,
        ?string $fallbackName = null,
        ?string $fallbackPhone = null,
        ?string $fallbackAddress = null,
        bool $confirmCreateNew = false,
    ): ?int;
}
