<?php

namespace Modules\OmniInbox\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum nguồn gốc hình thành mẫu Hỏi–Đáp tự học (`inbox_qa_examples.source_type`).
 * =====================================================================
 *
 * Phân biệt 4 nguồn tri thức để quản trị viên duyệt và đánh giá độ tin cậy:
 * - `draft_edit`       : rút ra từ chênh lệch khi nhân viên sửa nháp AI.
 * - `won_conversation` : chắt lọc từ hội thoại đã chốt đơn / xử lý xong.
 * - `owner_shadow`     : học thụ động từ phiên Chủ shop tư vấn trong nhóm Zalo.
 * - `manual`           : nhân viên tự thêm hoặc bấm lưu từ 1 tin nhắn.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label(): trả nhãn tiếng Việt cho từng nguồn học.
 * - values(): trả danh sách giá trị string hợp lệ.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Enum case `QaExampleSourceType`.
 * - OUTPUT: Nhãn hiển thị tiếng Việt và danh sách giá trị hợp lệ.
 * =====================================================================
 */
enum QaExampleSourceType: string
{
    case DraftEdit = 'draft_edit';
    case WonConversation = 'won_conversation';
    case OwnerShadow = 'owner_shadow';
    case Manual = 'manual';

    /**
     * CHỨC NĂNG: Trả về nhãn tiếng Việt cho nguồn mẫu Q&A.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return match ($this) {
            self::DraftEdit       => 'Sửa nháp AI',
            self::WonConversation => 'Hội thoại chốt đơn',
            self::OwnerShadow     => 'Chủ shop tư vấn',
            self::Manual          => 'Lưu thủ công',
        };
    }

    /**
     * CHỨC NĂNG: Trả về danh sách giá trị string hợp lệ cho validation.
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }
}
