<?php

namespace Modules\Core\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Contract gửi tin đã được nhân viên duyệt vào một hội thoại
 * và tra cứu hội thoại của khách, đặt tại `Core` để module tầng dưới
 * (vd `Order`) không phụ thuộc ngược sang `OmniInbox`.
 * =====================================================================
 *
 * Khác `WorkflowChannelResponderContract`: không đụng ô nháp AI chung. Tin do người
 * bấm gửi thì không bị chế độ "Nhân viên tiếp quản"/"Soạn nháp" chặn; tin hệ thống tự
 * gửi thì tôn trọng các chế độ đó và báo lại lý do để nơi gọi tự dời hoặc giữ tin.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - sendStaffApproved(): ghi tin chiều đi và đưa vào hàng đợi gửi.
 * - sendAutomatic(): gửi tin do hệ thống tự gửi, chỉ khi đoạn chat cho phép.
 * - deliveryStatuses(): đọc trạng thái gửi thật của các tin đã tạo.
 * - notifyChanged(): báo màn hình chat tải lại dữ liệu liên quan.
 * - conversationsForCustomer(): danh sách hội thoại của một khách CRM.
 * - describeConversation(): thông tin ngắn của một hội thoại.
 * =====================================================================
 */
interface ConversationMessengerContract
{
    /**
     * CHỨC NĂNG: Gửi một tin đã được nhân viên duyệt vào hội thoại.
     * INPUT: ID hội thoại, nội dung, tệp đính kèm, ID nhân viên bấm gửi.
     * OUTPUT: `ok=false` kèm `reason` (mã) và `message` (tiếng Việt) khi không gửi được.
     * SIDE EFFECT: Ghi `inbox_messages`, dispatch job gửi sau khi transaction commit.
     *
     * @param  list<array<string, mixed>>  $attachments
     * @return array{ok: bool, message_id: ?int, reason: ?string, message: ?string}
     */
    public function sendStaffApproved(int $conversationId, string $text, array $attachments = [], ?int $staffUserId = null): array;

    /**
     * CHỨC NĂNG: Gửi một tin do hệ thống tự gửi (không có người bấm), chỉ khi đoạn chat đang "AI Tự động 24/7".
     * INPUT: ID hội thoại, nội dung, tệp đính kèm.
     * OUTPUT: `ok=false` thì KHÔNG có tin nào được tạo, xem `reason`:
     * - `staff_active`: nhân viên vừa chat tay, thử lại sau `retry_at` (ISO 8601, luôn có giá trị).
     * - `human_takeover` / `ai_draft`: đoạn chat đang để shop tự gửi, không thử lại.
     * - mã khác giống `sendStaffApproved()` (kênh tắt, hết khung trả lời...): không thử lại.
     * SIDE EFFECT: Ghi `inbox_messages` với người gửi là AI, dispatch job gửi sau khi transaction commit.
     *
     * @param  list<array<string, mixed>>  $attachments
     * @return array{ok: bool, message_id: ?int, reason: ?string, message: ?string, retry_at: ?string}
     */
    public function sendAutomatic(int $conversationId, string $text, array $attachments = []): array;

    /**
     * CHỨC NĂNG: Đọc trạng thái gửi của nhiều tin theo ID (tin không tồn tại thì không có key).
     *
     * @param  list<int>  $messageIds
     * @return array<int, array{status: string, error: ?string}>
     */
    public function deliveryStatuses(array $messageIds): array;

    /**
     * CHỨC NĂNG: Phát sự kiện realtime để màn hình chat đang mở hội thoại này tải lại dữ liệu.
     */
    public function notifyChanged(int $conversationId, string $reason): void;

    /**
     * CHỨC NĂNG: Lấy các hội thoại thật (không gồm phòng nội bộ) của một khách CRM, mới nhất trước.
     *
     * @return list<array{id: int, label: string, platform: string, channel_name: ?string, last_message_at: ?string}>
     */
    public function conversationsForCustomer(int $customerId, int $limit = 10): array;

    /**
     * CHỨC NĂNG: Lấy thông tin ngắn của một hội thoại, `null` nếu không tồn tại.
     *
     * @return array{id: int, label: string, platform: string, channel_name: ?string, last_message_at: ?string}|null
     */
    public function describeConversation(int $conversationId): ?array;
}
