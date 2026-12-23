<?php

namespace Modules\OmniInbox\DTOs;

use Illuminate\Support\Collection;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến đóng gói ngữ cảnh đánh giá Quy tắc hành vi
 * AI Agent (`AgentRuleContextDto`) truyền qua ranh giới `Ai/Rules/*`.
 * =====================================================================
 *
 * Cung cấp đầy đủ thông tin runtime cần thiết để từng `AgentRuleContract`
 * quyết định có áp dụng hay không và biên dịch chỉ dẫn phù hợp (chat 1-1
 * hay Nhóm 3 bên, chế độ phân tích ngầm hay trả lời khách, lượt chào đầu,
 * vai trò người vừa nhắn tin gần nhất).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): khởi tạo DTO bất biến.
 * - latestMessage(): lấy tin nhắn mới nhất trong cửa sổ ngữ cảnh (nếu có).
 * - platform(): mã nền tảng kênh hiện tại (`facebook`, `zalo_oa`, `zalo_personal`...).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Channel, Conversation, windowBundle, cờ `analysisOnly`, `isGroup`,
 *           `isFirstOutboundReply`, `latestSenderRole`.
 * - OUTPUT: Readonly context dùng chung cho mọi Rule trong `AgentRuleAssembler`.
 * =====================================================================
 */
final readonly class AgentRuleContextDto
{
    /**
     * @param  array{seen: Collection<int, InboxMessage>, unseen: Collection<int, InboxMessage>, all: Collection<int, InboxMessage>, meta: array<string, mixed>}  $windowBundle
     */
    public function __construct(
        public InboxChannel $channel,
        public InboxConversation $conversation,
        public array $windowBundle,
        public bool $analysisOnly,
        public bool $isGroup,
        public bool $isFirstOutboundReply,
        public ?string $latestSenderRole = null,
        public bool $forceDraftOnly = false,
        public ?string $bossDirective = null,
        public bool $hasPendingOwnerSummon = false,
    ) {}

    /**
     * CHỨC NĂNG: Lấy tin nhắn cuối cùng trong cửa sổ hội thoại hiện tại (nếu có).
     * INPUT: không. OUTPUT: ?InboxMessage.
     */
    public function latestMessage(): ?InboxMessage
    {
        $last = $this->windowBundle['all']->last();

        return $last instanceof InboxMessage ? $last : null;
    }

    /**
     * CHỨC NĂNG: Trả về mã nền tảng của kênh hiện tại (`facebook`, `zalo_oa`, `zalo_personal`...).
     * INPUT: không. OUTPUT: string.
     */
    public function platform(): string
    {
        return (string) ($this->channel->platform ?? '');
    }
}
