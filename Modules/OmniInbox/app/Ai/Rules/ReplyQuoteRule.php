<?php

namespace Modules\OmniInbox\Ai\Rules;

use Modules\OmniInbox\Contracts\AgentRuleContract;
use Modules\OmniInbox\DTOs\AgentRuleContextDto;
use Modules\OmniInbox\Services\OmniInboxConfigService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Quy tắc hướng dẫn AI sử dụng Reply Quote (trích dẫn
 * tin nhắn khi trả lời) trong box chat (`ReplyQuoteRule`).
 * =====================================================================
 *
 * Đọc cấu hình từ `OmniInboxConfigService` (Cài đặt -> Omni Inbox ->
 * Câu mở đầu & Tình huống đặc biệt):
 * - `replyQuoteEnabled()`: bật/tắt quy tắc Reply Quote.
 * - `replyQuoteMode()`: phạm vi áp dụng (`multi_topic` | `group_only` | `all`).
 * - `replyQuoteInstructions()`: chỉ dẫn tùy chỉnh do Admin soạn thêm.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / priority(): định danh `'reply_quote'` (ưu tiên 25).
 * - appliesTo(): chỉ bật khi trả lời khách, công tắc đang bật và khớp phạm vi 1-1/Nhóm.
 * - render(): biên dịch khối Markdown `### Quy tắc Reply Quote (Trả lời trích dẫn)`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `OmniInboxConfigService`, `AgentRuleContextDto`.
 * - OUTPUT: Đoạn Markdown chỉ dẫn Reply Quote hoặc `null` khi không áp dụng.
 * =====================================================================
 */
class ReplyQuoteRule implements AgentRuleContract
{
    public function __construct(
        protected readonly OmniInboxConfigService $config,
    ) {}

    /**
     * CHỨC NĂNG: Trả về mã định danh duy nhất của quy tắc Reply Quote.
     * INPUT: không. OUTPUT: string.
     */
    public function key(): string
    {
        return 'reply_quote';
    }

    /**
     * CHỨC NĂNG: Trả về độ ưu tiên (25), nằm giữa `FirstReplyGreetingRule` (20) và `GroupChatBehaviorRule` (30).
     * INPUT: không. OUTPUT: int.
     */
    public function priority(): int
    {
        return 25;
    }

    /**
     * CHỨC NĂNG: Kiểm tra xem hội thoại hiện tại có kích hoạt chỉ dẫn Reply Quote hay không.
     * INPUT: AgentRuleContextDto $context. OUTPUT: bool.
     */
    public function appliesTo(AgentRuleContextDto $context): bool
    {
        if ($context->analysisOnly || ! $this->config->replyQuoteEnabled()) {
            return false;
        }

        if ($this->config->replyQuoteMode() === 'group_only' && ! $context->isGroup) {
            return false;
        }

        return true;
    }

    /**
     * CHỨC NĂNG: Biên dịch quy tắc Reply Quote theo chế độ áp dụng và chỉ dẫn chi tiết của Admin.
     * INPUT: AgentRuleContextDto $context. OUTPUT: ?string.
     */
    public function render(AgentRuleContextDto $context): ?string
    {
        if (! $this->appliesTo($context)) {
            return null;
        }

        $modeLine = match ($this->config->replyQuoteMode()) {
            'group_only' => '- Phạm vi áp dụng: Chỉ sử dụng Reply Quote (trích dẫn lại đúng tin nhắn gốc) trong Nhóm chat nhiều người để mọi thành viên biết rõ bạn đang trả lời câu hỏi nào.',
            'all'        => '- Phạm vi áp dụng: Áp dụng Reply Quote cho cả hội thoại 1-1 và Nhóm chat khi cần làm rõ nội dung đang phản hồi.',
            default      => '- Phạm vi áp dụng: Ưu tiên dùng Reply Quote khi khách nhắn dồn nhiều câu hỏi liên tiếp, hỏi tách nhiều ý khác nhau hoặc khi trong nhóm có nhiều tin nhắn đan xen; với chat 1-1 ngắn liền mạch thì không cần trích dẫn dư thừa.',
        };

        $lines = [
            $modeLine,
            '- Cách thực thi: Lịch sử tin nhắn bên dưới đã gắn nhãn mã tin `[#ID]` ở đầu mỗi dòng (ví dụ `[#262 | 16:22]`). Khi cần Reply Quote tin nhắn nào, hãy gọi tool `omni_inbox.reply_quote` với `message_id` đúng bằng số ID đó (ví dụ `262`) trước khi xuất `reply_text`. Nếu chia câu trả lời thành 2–3 bong bóng để đáp nhiều ý khác nhau, truyền thêm `bubble_index` (`1`, `2`, `3`) tương ứng từng đoạn. Tuyệt đối KHÔNG tự bịa ID và KHÔNG tự chép lại nguyên văn tin gốc vào `reply_text` khi đã gọi tool.',
        ];

        if ($custom = $this->config->replyQuoteInstructions()) {
            $lines[] = "- Chỉ dẫn bổ sung từ quản trị viên: {$custom}";
        }

        return "### Quy tắc Reply Quote (Trả lời trích dẫn)\n" . implode("\n", $lines);
    }
}
