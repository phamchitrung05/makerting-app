<?php

namespace Modules\OmniInbox\Ai\Rules;

use Modules\OmniInbox\Contracts\AgentRuleContract;
use Modules\OmniInbox\DTOs\AgentRuleContextDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Quy tắc ứng xử trong Nhóm chat 3 bên (`GroupChatBehaviorRule`)
 * gồm Chủ shop + Trợ lý AI + Khách hàng (Zalo cá nhân / nhóm hỗ trợ).
 * =====================================================================
 *
 * Tách riêng các quy tắc đặc thù của nhóm chat ra khỏi `CustomerProfileMemory`
 * và `AgentMemoryAssembler`:
 * 1. Tuyệt đối tôn trọng mức giá, chiết khấu, thời hạn và cam kết Chủ shop đã chốt.
 * 2. Khi Chủ shop vừa `@tag` gọi trực tiếp AI vào nhóm ở tin mới nhất (và không
 *    chạy `analysis_only`): trả lời thẳng cho khách theo yêu cầu của Chủ shop.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / priority(): định danh `'group_chat_behavior'` (ưu tiên 30).
 * - appliesTo(): chỉ bật khi `$context->isGroup === true`.
 * - render(): biên dịch khối Markdown `### Quy tắc Nhóm 3 bên`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `AgentRuleContextDto`.
 * - OUTPUT: Chuỗi chỉ dẫn hành vi trong nhóm chat hoặc `null` với chat 1-1.
 * =====================================================================
 */
class GroupChatBehaviorRule implements AgentRuleContract
{
    /**
     * CHỨC NĂNG: Trả về mã định danh duy nhất của quy tắc hành vi nhóm 3 bên.
     * INPUT: không. OUTPUT: string.
     */
    public function key(): string
    {
        return 'group_chat_behavior';
    }

    /**
     * CHỨC NĂNG: Trả về độ ưu tiên (30) trong khối quy tắc box chat.
     * INPUT: không. OUTPUT: int.
     */
    public function priority(): int
    {
        return 30;
    }

    /**
     * CHỨC NĂNG: Chỉ kích hoạt khi hội thoại hiện tại là nhóm chat (`thread_type === 'group'`).
     * INPUT: AgentRuleContextDto $context. OUTPUT: bool.
     */
    public function appliesTo(AgentRuleContextDto $context): bool
    {
        return $context->isGroup;
    }

    /**
     * CHỨC NĂNG: Biên dịch quy tắc phối hợp 3 bên giữa Chủ shop, Trợ lý AI và Khách hàng.
     * INPUT: AgentRuleContextDto $context. OUTPUT: ?string.
     */
    public function render(AgentRuleContextDto $context): ?string
    {
        $lines = [
            '- Quy tắc Nhóm 3 bên: Tuyệt đối tuân thủ mức giá, chiết khấu, thời hạn và cam kết mà [Chủ shop - ...] đã chốt trước đó trong nhóm; xưng hô đúng vai Trợ lý của shop và không hỏi lại thông tin Chủ shop đã giải quyết.',
        ];

        if (! $context->analysisOnly && $context->latestSenderRole === 'owner') {
            $lines[] = '- Chủ shop vừa @tag gọi trực tiếp bạn vào nhóm ở tin nhắn mới nhất: hãy trả lời thẳng cho khách hàng trong nhóm theo yêu cầu của Chủ shop và câu hỏi của khách trước đó (không chỉ đáp "dạ vâng" với Chủ shop).';
            $lines[] = '- **Nếu Chủ shop yêu cầu gửi/gửi lại phiếu đơn hàng, đơn đặt hàng hoặc báo giá:** BẮT BUỘC gọi ngay tool `order.render_quote_image` trong lượt này (dùng `order_id`/`order_code` ở mục 1 `Đơn hàng hiện có của hội thoại này`, hoặc để trống để hệ thống tự lấy đơn gần nhất), TUYỆT ĐỐI KHÔNG chỉ hứa suông "bên em kiểm tra lại rồi gửi sau nha" mà không gọi tool.';
            $lines[] = '- **Chỉ nói với MỘT người nhận duy nhất (Khách hàng):** giữ xưng hô nhất quán với khách, TUYỆT ĐỐI KHÔNG nhại lại hay xác nhận ngược chỉ thị/thông số nội bộ mà Chủ shop vừa dặn (vd không viết "Dạ mẫu có thiết kế sẵn rồi nha chị" khi đó là lời Chủ shop báo riêng cho bạn — chỉ ghi nhận ngầm để tra cứu/lên đơn).';
            $lines[] = '- **Thực hiện ĐỦ mọi ý Chủ shop giao trong 1 lượt:** nếu Chủ shop dặn nhiều việc (vd hỏi màu in, lấy thông tin nhận hàng SĐT/địa chỉ, lên đơn nháp...), phải hỏi gọn đủ tất cả phần khách chưa cung cấp trong cùng tin trả lời, không bỏ sót.';
        } elseif (! $context->analysisOnly && $context->hasPendingOwnerSummon) {
            $lines[] = '- **LỆNH TRIỆU HỒI ĐANG CHỜ TỪ CHỦ SHOP:** Chủ shop vừa `@tag` gọi trực tiếp bạn ở tin nhắn ngay trước đó và bạn chưa trả lời (dù khách có gửi Sticker hoặc tin xác nhận ngắn ngay sau đó). Hãy ưu tiên thực hiện ngay yêu cầu của Chủ shop (tra cứu sản phẩm/giá, gọi `order.render_quote_image` nếu được dặn gửi phiếu đơn hàng, hoặc phản hồi thẳng cho khách trong nhóm), **KHÔNG** im lặng chỉ vì tin cuối cùng của khách là Sticker/xác nhận ngắn.';
            $lines[] = '- **Chỉ nói với MỘT người nhận duy nhất (Khách hàng):** không nhại lại hay xác nhận chỉ thị nội bộ của Chủ shop trong câu gửi khách; thực hiện đủ mọi ý Chủ shop giao (vd hỏi màu in + SĐT/địa chỉ nếu còn thiếu).';
        }

        return "### Quy tắc Nhóm 3 bên\n" . implode("\n", $lines);
    }
}
