<?php

namespace Modules\OmniInbox\Ai\Rules;

use Modules\OmniInbox\Ai\Tools\UpdateContactInfoTool;
use Modules\OmniInbox\Contracts\AgentRuleContract;
use Modules\OmniInbox\DTOs\AgentRuleContextDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Quy tắc tự động nhận diện & lưu thông tin liên hệ khách
 * (`ContactExtractionRule`) qua tool `omni_inbox.update_contact_info`.
 * =====================================================================
 *
 * Nhắc AI Agent gọi ngay tool `omni_inbox.update_contact_info` khi khách
 * cung cấp hoặc cập nhật SĐT, danh thiếp Zalo có kèm SĐT, địa chỉ, email
 * hay tên thật. Với nhóm chat nhiều người, bổ sung thêm hàng rào bảo vệ
 * để không ghi nhầm SĐT từ danh thiếp/chữ ký của Chủ shop hoặc Nhân viên.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / priority(): định danh `'contact_extraction'` (ưu tiên 40).
 * - appliesTo(): bật khi class `UpdateContactInfoTool` tồn tại.
 * - render(): xuất chỉ dẫn trích xuất liên hệ kèm bảo vệ nhóm (nếu là group).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `AgentRuleContextDto`.
 * - OUTPUT: Đoạn Markdown quy tắc trích xuất thông tin khách hàng hoặc `null`.
 * =====================================================================
 */
class ContactExtractionRule implements AgentRuleContract
{
    /**
     * CHỨC NĂNG: Trả về mã định danh duy nhất của quy tắc trích xuất thông tin khách hàng.
     * INPUT: không. OUTPUT: string.
     */
    public function key(): string
    {
        return 'contact_extraction';
    }

    /**
     * CHỨC NĂNG: Trả về độ ưu tiên (40) trong khối quy tắc box chat.
     * INPUT: không. OUTPUT: int.
     */
    public function priority(): int
    {
        return 40;
    }

    /**
     * CHỨC NĂNG: Chỉ bật khi tool `UpdateContactInfoTool` sẵn sàng trong hệ thống.
     * INPUT: AgentRuleContextDto $context. OUTPUT: bool.
     */
    public function appliesTo(AgentRuleContextDto $context): bool
    {
        return class_exists(UpdateContactInfoTool::class);
    }

    /**
     * CHỨC NĂNG: Biên dịch chỉ dẫn gọi `omni_inbox.update_contact_info` và bảo vệ danh thiếp trong nhóm.
     * INPUT: AgentRuleContextDto $context. OUTPUT: ?string.
     */
    public function render(AgentRuleContextDto $context): ?string
    {
        $lines = [
            '- Nếu khách có nhắn hoặc cập nhật SĐT, gửi danh thiếp có kèm SĐT, địa chỉ, email hay tên thật, hãy gọi ngay `omni_inbox.update_contact_info` để lưu vào mục Thông tin khách hàng.',
        ];

        if ($context->isGroup) {
            $lines[] = '- Trong nhóm chat nhiều người, CHỈ cập nhật SĐT/liên hệ từ tin nhắn hoặc danh thiếp (`Danh thiếp liên hệ Zalo` có kèm `(SĐT: ...)`) do chính Khách hàng gửi; tuyệt đối KHÔNG lấy SĐT từ danh thiếp hay chữ ký của Chủ shop (`Chủ shop (Zalo)`) hoặc Nhân viên.';
        }

        return "### Quy tắc trích xuất thông tin khách hàng\n" . implode("\n", $lines);
    }
}
