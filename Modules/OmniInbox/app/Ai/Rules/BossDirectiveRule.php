<?php

namespace Modules\OmniInbox\Ai\Rules;

use Modules\OmniInbox\Contracts\AgentRuleContract;
use Modules\OmniInbox\DTOs\AgentRuleContextDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Quy tắc tiếp nhận Chỉ thị nội bộ từ Chủ shop qua
 * Center Agent (`BossDirectiveRule`) cho Agent Tư vấn OmniInbox.
 * =====================================================================
 *
 * Khi Chủ shop ra lệnh qua Center Agent (vd: "chị nhận được tiền rồi,
 * e trả lời xác nhận đi"), rule này đặt ở độ ưu tiên cao nhất (`priority = 5`)
 * để buộc Agent Tư vấn:
 * 1. Bắt buộc phản hồi (`should_reply: true`) thực hiện đúng ý chỉ thị.
 * 2. Tự đọc kỹ toàn bộ lịch sử chat, ảnh Vision (phân biệt hàng đã đi rồi
 *    mới thanh toán vs khách cọc trước) và áp dụng đúng tên nhân vật,
 *    WritingProfile và các Skill của chính mình.
 * 3. Tuyệt đối KHÔNG tiết lộ câu chỉ thị nội bộ cho khách hàng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / priority(): định danh `'boss_directive'` (ưu tiên 5).
 * - appliesTo(): bật khi `!$analysisOnly` và có `bossDirective` khác rỗng.
 * - render(): xuất khối Markdown `### Chỉ thị nội bộ từ Chủ shop (BẮT BUỘC thực hiện)`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `AgentRuleContextDto`.
 * - OUTPUT: Chuỗi chỉ dẫn ưu tiên cao hoặc `null` khi chạy luồng tự động thông thường.
 * =====================================================================
 */
class BossDirectiveRule implements AgentRuleContract
{
    /** CHỨC NĂNG: Trả mã định danh duy nhất của quy tắc chỉ thị Chủ shop. */
    public function key(): string
    {
        return 'boss_directive';
    }

    /** CHỨC NĂNG: Độ ưu tiên cao nhất (5) để đứng đầu mục `## 2. QUY TẮC`. */
    public function priority(): int
    {
        return 5;
    }

    /** CHỨC NĂNG: Kích hoạt khi không ở `analysisOnly` và có chỉ thị nội bộ từ Chủ shop. */
    public function appliesTo(AgentRuleContextDto $context): bool
    {
        return ! $context->analysisOnly && trim((string) ($context->bossDirective ?? '')) !== '';
    }

    /** CHỨC NĂNG: Biên dịch khối chỉ thị nội bộ từ Chủ shop thành hướng dẫn tự nhiên cho Agent Tư vấn. */
    public function render(AgentRuleContextDto $context): ?string
    {
        if (! $this->appliesTo($context)) {
            return null;
        }

        $directive = trim((string) $context->bossDirective);

        return implode("\n", [
            '### Chỉ thị nội bộ từ Chủ shop (BẮT BUỘC thực hiện)',
            "- Chủ shop vừa nhắn riêng chỉ thị nội bộ cho bạn: \"{$directive}\"",
            '- **Bắt buộc đặt `should_reply: true`** và soạn câu trả lời thực hiện đúng mục tiêu chỉ thị trên.',
            '- **Tự vận dụng văn phong & ngữ cảnh của chính bạn:** dùng đúng tên nhân vật, `WritingProfile`, các Skill tư vấn và đọc kỹ lịch sử hội thoại + mô tả ảnh Vision để câu trả lời khớp thực tế (ví dụ: nếu hàng đã giao trước rồi khách mới chuyển khoản thì cảm ơn đã thanh toán, KHÔNG nói "bên em sẽ tiến hành gửi hàng").',
            '- **Bảo mật nội bộ tuyệt đối:** KHÔNG bao giờ chép nguyên văn lời chỉ thị nội bộ hay nhắc đến "chủ shop dặn", "Center Agent" hoặc quy trình nội bộ với khách hàng.',
        ]);
    }
}
