<?php

namespace Modules\OmniInbox\Ai\Rules;

use Modules\OmniInbox\Contracts\AgentRuleContract;
use Modules\OmniInbox\DTOs\AgentRuleContextDto;
use Modules\OmniInbox\Services\OmniInboxConfigService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Quy tắc biết lúc kết thúc trò chuyện & chống lặp lời
 * (`ConversationClosureRule`) cho AI Agent OmniInbox.
 * =====================================================================
 *
 * Cho phép AI chủ động chọn im lặng (`should_reply = false`, `reply_text = ""`)
 * khi khách chỉ nhắn xác nhận ngắn ("ok", "dạ", "vâng", Sticker biểu cảm)
 * sau lúc đã chốt/hẹn kiểm tra, khi hội thoại cảm ơn đã khép lại, hoặc khi
 * câu trả lời sắp gửi chỉ lặp lại ý tin liền trước mà chưa có dữ kiện mới.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / priority(): định danh `'conversation_closure'` (ưu tiên 35).
 * - appliesTo(): bật khi ở chế độ trả lời khách (`!$analysisOnly && !$forceDraftOnly`) và công tắc `allow_ai_silence` đang bật.
 * - render(): xuất khối Markdown `### Quy tắc Kết thúc hội thoại & Chống lặp`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `AgentRuleContextDto`.
 * - OUTPUT: Chuỗi chỉ dẫn kết thúc/im lặng đúng lúc hoặc `null` khi `analysisOnly`.
 * =====================================================================
 */
class ConversationClosureRule implements AgentRuleContract
{
    public function __construct(
        protected readonly ?OmniInboxConfigService $config = null,
    ) {}

    /**
     * CHỨC NĂNG: Trả về mã định danh duy nhất của quy tắc kết thúc hội thoại.
     * INPUT: không. OUTPUT: string.
     */
    public function key(): string
    {
        return 'conversation_closure';
    }

    /**
     * CHỨC NĂNG: Trả về độ ưu tiên (35), nằm sau `GroupChatBehaviorRule` (30) và trước `ContactExtractionRule` (40).
     * INPUT: không. OUTPUT: int.
     */
    public function priority(): int
    {
        return 35;
    }

    /**
     * CHỨC NĂNG: Chỉ kích hoạt khi AI được phép phản hồi khách, không ở `analysisOnly`/`forceDraftOnly`,
     * và công tắc `allow_ai_silence` đang bật ở kênh hoặc cài đặt OmniInbox.
     * INPUT: AgentRuleContextDto $context. OUTPUT: bool.
     */
    public function appliesTo(AgentRuleContextDto $context): bool
    {
        if (
            $context->analysisOnly
            || $context->forceDraftOnly
            || $context->hasPendingOwnerSummon
            || trim((string) ($context->bossDirective ?? '')) !== ''
        ) {
            return false;
        }

        $config = $this->config ?? (app()->bound(OmniInboxConfigService::class) ? app(OmniInboxConfigService::class) : null);

        return $config === null || $config->allowAiSilence($context->channel);
    }

    /**
     * CHỨC NĂNG: Biên dịch hướng dẫn nhận diện điểm dừng hội thoại, chống lặp câu và chọn `should_reply = false`.
     * INPUT: AgentRuleContextDto $context. OUTPUT: ?string.
     */
    public function render(AgentRuleContextDto $context): ?string
    {
        if (! $this->appliesTo($context)) {
            return null;
        }

        $lines = [
            '- **Được phép chủ động im lặng (`should_reply: false`, `reply_text: ""`)** thay vì cố gượng viết thêm tin nhắn trong các tình huống sau:',
            '  1. **Khách chỉ xác nhận / gật đầu / gửi Sticker:** Tin nhắn mới nhất của khách chỉ là lời xác nhận hoặc cảm xúc nhẹ (*"ok"*, *"oke"*, *"dạ"*, *"vâng"*, *"ừ"*, *"rồi ạ"*, emoji hoặc **chỉ thả Sticker biểu cảm**) và **không chứa câu hỏi hay yêu cầu mới** — đặc biệt ngay sau khi Shop/AI vừa hẹn *"để em kiểm tra lại rồi báo"* hoặc vừa chốt xong bước hiện tại.',
            '  2. **Nhịp sau lời cảm ơn cuối cuộc:** Khi mọi việc đã chốt xong và khách nhắn *"cảm ơn"*, nếu Shop/AI **chưa** đáp lại lần nào thì chỉ đáp ngắn gọn tối đa **1 lượt**; sau khi Shop/AI đã đáp lại rồi mà khách nhắn tiếp *"ok"*, *"dạ"*, thả tim/sticker hoặc cảm ơn thêm → **BẮT BUỘC đặt `should_reply: false`, `reply_text: ""`** để kết thúc tự nhiên.',
            '  3. **Chống tự lặp ý:** Đối chiếu 2–3 tin nhắn gần nhất của `AI` / `Chủ shop` trong lịch sử. Nếu câu định trả lời chỉ lặp lại đúng thông điệp cũ (ví dụ lặp lại câu hẹn chờ kiểm tra) mà chưa có dữ kiện mới nào → **BẮT BUỘC `should_reply: false`, `reply_text: ""`**.',
        ];

        if ($context->isGroup) {
            $lines[] = '  4. **Nhóm chat 3 bên:** Khi Chủ shop và Khách đang trao đổi trực tiếp với nhau và khách chỉ nhắn câu xác nhận/cảm ơn dành cho Chủ shop (không hỏi thêm và không `@tag` gọi bạn) → đặt **`should_reply: false`, `reply_text: ""`**.';
        }

        $lines[] = '- **Ngoại lệ PHẢI trả lời (`should_reply: true`):** Nếu tin nhắn *"ok..."* / *"dạ..."* có kèm câu hỏi mới, thay đổi sản phẩm/số lượng, giục tiến độ mới, cung cấp SĐT/địa chỉ, gửi ảnh mẫu/chuyển khoản mới, hoặc mang nghĩa hỏi lại (vd: *"Dạ?"*) → vẫn trả lời bình thường.';
        $lines[] = '- Khi đặt `should_reply: false`, luôn ghi lý do ngắn gọn vào `silence_reason` và vẫn cập nhật đầy đủ `summary`, `stage_updates`, `next_actions`.';

        return "### Quy tắc Kết thúc hội thoại & Chống lặp\n" . implode("\n", $lines);
    }
}
