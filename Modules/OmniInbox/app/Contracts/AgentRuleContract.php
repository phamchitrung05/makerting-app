<?php

namespace Modules\OmniInbox\Contracts;

use Modules\OmniInbox\DTOs\AgentRuleContextDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng chung cho mọi Quy tắc hành vi AI Agent trong
 * box chat OmniInbox (`Modules\OmniInbox\Ai\Rules\*`).
 * =====================================================================
 *
 * Cho phép mở rộng không giới hạn các quy tắc ứng xử cho AI Agent (chính sách
 * bán hàng, lời chào đầu, quy tắc nhóm 3 bên, trích xuất liên hệ, Reply Quote,
 * @mention, định dạng tin nhắn...) mà không phải sửa `AgentMemoryAssembler`
 * hay `ConversationAiOrchestrator`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key()       : mã định danh duy nhất của rule (snake_case).
 * - priority()  : thứ tự ưu tiên biên dịch vào prompt (số nhỏ ưu tiên trước).
 * - appliesTo() : xác định rule có hiệu lực với ngữ cảnh hội thoại hiện tại không.
 * - render()    : biên dịch nội dung chỉ dẫn Markdown cho prompt (null nếu rỗng).
 *
 * INPUT/OUTPUT CỦA INTERFACE (tổng thể):
 * - INPUT : `AgentRuleContextDto` mô tả kênh, hội thoại, loại box chat và chế độ chạy.
 * - OUTPUT: Chuỗi chỉ dẫn hành vi gọn gàng hoặc `null` khi không áp dụng.
 * =====================================================================
 */
interface AgentRuleContract
{
    /**
     * CHỨC NĂNG: Trả về mã định danh duy nhất của quy tắc hành vi (vd `sales_policy`, `reply_quote`).
     * INPUT: không. OUTPUT: string.
     */
    public function key(): string;

    /**
     * CHỨC NĂNG: Trả về độ ưu tiên sắp xếp khi ghép prompt (số nhỏ xếp trước).
     * INPUT: không. OUTPUT: int.
     */
    public function priority(): int;

    /**
     * CHỨC NĂNG: Kiểm tra quy tắc có áp dụng cho ngữ cảnh lượt chạy AI hiện tại hay không.
     * INPUT: AgentRuleContextDto $context. OUTPUT: bool.
     */
    public function appliesTo(AgentRuleContextDto $context): bool;

    /**
     * CHỨC NĂNG: Biên dịch đoạn chỉ dẫn Markdown cho quy tắc (trả null nếu không có nội dung).
     * INPUT: AgentRuleContextDto $context. OUTPUT: ?string.
     */
    public function render(AgentRuleContextDto $context): ?string;
}
