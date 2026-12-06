<?php

namespace Modules\OmniInbox\DTOs;

use Carbon\CarbonImmutable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến mô tả tình trạng cửa sổ thời gian phản hồi
 * hợp lệ của nền tảng (như 24h Facebook Messenger / 48h Zalo OA).
 * =====================================================================
 *
 * Được trả về từ `InboxChannelDriverContract::checkReplyWindow()` để UI Live Chat,
 * API gửi tin và `ConversationAiOrchestrator` quyết định có được gửi tự do
 * hay buộc phải dùng tag/template hoặc chuyển sang lưu nháp.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(...): khởi tạo trạng thái cửa sổ trả lời.
 * - toArray(): xuất mảng tuần tự hóa JSON cho API Resource.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `$canSendFreeReply`, `$requiresTagOrTemplate`, `$expiresAt`, `$reason`.
 * - OUTPUT: Readonly `ReplyWindowStatusDto` và mảng `toArray()`.
 * =====================================================================
 */
final readonly class ReplyWindowStatusDto
{
    /**
     * CHỨC NĂNG: Khởi tạo DTO trạng thái cửa sổ phản hồi.
     * INPUT: bool $canSendFreeReply, bool $requiresTagOrTemplate, ?CarbonImmutable $expiresAt, ?string $reason.
     * OUTPUT: instance ReplyWindowStatusDto bất biến.
     */
    public function __construct(
        public bool $canSendFreeReply,
        public bool $requiresTagOrTemplate = false,
        public ?CarbonImmutable $expiresAt = null,
        public ?string $reason = null,
    ) {}

    /**
     * CHỨC NĂNG: Chuyển đổi trạng thái cửa sổ phản hồi thành mảng JSON chuẩn cho API.
     * INPUT: không. OUTPUT: array{can_send_free_reply: bool, requires_tag_or_template: bool, expires_at: ?string, reason: ?string}.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'can_send_free_reply'      => $this->canSendFreeReply,
            'requires_tag_or_template' => $this->requiresTagOrTemplate,
            'expires_at'               => $this->expiresAt?->toIso8601String(),
            'reason'                   => $this->reason,
        ];
    }
}
