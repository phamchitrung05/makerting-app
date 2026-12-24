<?php

namespace Modules\Core\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Contract phản hồi ngược về kênh tương tác (`OmniInbox`, v.v.)
 * đặt tại Tầng 0 (`Core`) để `AiWorkflow` không phụ thuộc cứng module kênh chat.
 * =====================================================================
 *
 * Mỗi module kênh (ví dụ `OmniInbox`) tự triển khai và đăng ký handler
 * tương ứng với `channelType()` (vd: `'inbox_conversation'`).
 * =====================================================================
 */
interface WorkflowChannelResponderContract
{
    /**
     * Mã loại kênh/tương quan xử lý (khớp `ai_workflow_runs.correlation_type`).
     */
    public function channelType(): string;

    /**
     * Gửi tin nhắn trả lời (kèm file đính kèm nếu có) tới khách hàng.
     *
     * @param  list<array<string, mixed>>  $attachments
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    public function sendReply(int $correlationId, string $text, array $attachments = [], array $meta = []): array;

    /**
     * Lưu bản nháp câu trả lời chờ nhân viên / chủ shop duyệt trước khi gửi.
     *
     * @param  list<array<string, mixed>>  $attachments
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    public function saveDraftForApproval(int $correlationId, string $text, array $attachments = [], array $meta = []): array;

    /**
     * Đánh dấu chuyển giao cho nhân viên hỗ trợ và đẩy cảnh báo nếu cần.
     *
     * @param  array<string, mixed>  $meta
     */
    public function escalate(int $correlationId, string $reason, array $meta = []): void;

    /**
     * Kiểm tra hội thoại có đang tạm dừng cho nhân viên chat tay không
     * (dùng để Scheduler hoãn/hủy đồng hồ nhắc khách `Timeout`).
     */
    public function isPausedForHuman(int $correlationId): bool;
}
