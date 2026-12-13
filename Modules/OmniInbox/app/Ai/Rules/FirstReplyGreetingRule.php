<?php

namespace Modules\OmniInbox\Ai\Rules;

use Modules\OmniInbox\Contracts\AgentRuleContract;
use Modules\OmniInbox\DTOs\AgentRuleContextDto;
use Modules\OmniInbox\Services\OmniInboxConfigService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Quy tắc câu chào mở đầu (`FirstReplyGreetingRule`) cho
 * lượt phản hồi đầu tiên và các lượt tiếp nối của AI Agent OmniInbox.
 * =====================================================================
 *
 * Khi shop đã cấu hình `first_reply_greeting` (hỗ trợ kế thừa theo kênh):
 * - Nếu là lượt phản hồi đầu tiên (`isFirstOutboundReply === true`): hướng
 *   dẫn AI mở đầu linh hoạt theo câu chào mẫu và khớp với WritingStyle hiện hành.
 * - Nếu hội thoại đã có phản hồi trước đó: nhắc AI tiếp mạch tự nhiên, không
 *   lặp lại lời chào giới thiệu bản thân.
 * - Bỏ qua hoàn toàn khi chạy chế độ chỉ phân tích (`analysisOnly === true`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / priority(): định danh `'first_reply_greeting'` (ưu tiên 20).
 * - appliesTo(): bật khi trả lời khách và kênh có cấu hình câu chào mẫu.
 * - render(): xuất chỉ dẫn tương ứng lượt đầu hay lượt tiếp nối.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `OmniInboxConfigService`, `AgentRuleContextDto`.
 * - OUTPUT: Đoạn chỉ dẫn câu chào Markdown hoặc `null`.
 * =====================================================================
 */
class FirstReplyGreetingRule implements AgentRuleContract
{
    public function __construct(
        protected readonly OmniInboxConfigService $config,
    ) {}

    /**
     * CHỨC NĂNG: Trả về mã định danh duy nhất của quy tắc câu chào đầu tiên.
     * INPUT: không. OUTPUT: string.
     */
    public function key(): string
    {
        return 'first_reply_greeting';
    }

    /**
     * CHỨC NĂNG: Trả về độ ưu tiên (20) sau chính sách bán hàng chung.
     * INPUT: không. OUTPUT: int.
     */
    public function priority(): int
    {
        return 20;
    }

    /**
     * CHỨC NĂNG: Chỉ áp dụng khi AI soạn phản hồi gửi khách và đã cấu hình câu chào mẫu.
     * INPUT: AgentRuleContextDto $context. OUTPUT: bool.
     */
    public function appliesTo(AgentRuleContextDto $context): bool
    {
        if ($context->analysisOnly) {
            return false;
        }

        return $this->config->firstReplyGreeting($context->channel) !== null;
    }

    /**
     * CHỨC NĂNG: Biên dịch hướng dẫn mở đầu lượt phản hồi đầu hoặc giữ mạch tự nhiên cho lượt sau.
     * INPUT: AgentRuleContextDto $context. OUTPUT: ?string.
     */
    public function render(AgentRuleContextDto $context): ?string
    {
        $firstGreeting = $this->config->firstReplyGreeting($context->channel);
        if ($firstGreeting === null) {
            return null;
        }

        $personaName = $this->config->aiPersonaName($context->channel);
        $personaHint = ($personaName !== null && mb_stripos($firstGreeting, $personaName, 0, 'UTF-8') === false)
            ? " Đồng thời khéo léo giới thiệu tên xưng hô của bạn là \"{$personaName}\" (giữ đúng cặp đại từ của WritingStyle)."
            : '';

        $body = $context->isFirstOutboundReply
            ? "- Đây là lượt phản hồi ĐẦU TIÊN của shop với khách hàng này (trước đó chưa có tin AI hay nhân viên trả lời): hãy mở đầu bằng cách diễn đạt tự nhiên, linh hoạt tương tự câu chào mẫu sau (tự điều chỉnh xưng hô và giọng điệu cho khớp với WritingStyle hiện tại, không rập khuôn từng chữ): \"{$firstGreeting}\".{$personaHint} Sau đó trả lời thẳng vào nội dung khách hỏi trong cùng 1 tin nhắn."
            : '- Hội thoại này đã có phản hồi trước đó từ shop, hãy trả lời tiếp mạch tự nhiên và không lặp lại lời chào giới thiệu bản thân.';

        return "### Quy tắc câu chào mở đầu\n{$body}";
    }
}
