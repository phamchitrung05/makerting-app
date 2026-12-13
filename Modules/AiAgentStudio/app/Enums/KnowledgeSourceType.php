<?php

namespace Modules\AiAgentStudio\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum nguồn gốc hình thành tri thức trong Kho Tri thức chung
 * (`ai_agent_knowledge_items.source_type`).
 * =====================================================================
 *
 * Phân biệt nguồn tạo tri thức để Admin kiểm soát độ tin cậy và duyệt bài học:
 * - `owner_training`   : Chủ shop dạy trực tiếp qua lệnh `/` trong Phòng Train Zalo.
 * - `studio_lab`       : Lưu trực tiếp từ Sandbox Test & Train trong AiAgentStudio.
 * - `draft_edit`       : Rút ra từ chênh lệch khi nhân viên sửa nháp AI.
 * - `won_conversation` : Chắt lọc từ hội thoại đã chốt đơn / xử lý xong.
 * - `owner_shadow`     : Học thụ động từ phiên Chủ shop tư vấn trong nhóm Zalo.
 * - `manual`           : Quản trị viên tạo hoặc bấm lưu thủ công từ giao diện.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label()  : trả về nhãn tiếng Việt cho nguồn tạo tri thức.
 * - values() : trả về danh sách mã string hợp lệ cho validation.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Enum case `KnowledgeSourceType`.
 * - OUTPUT: Nhãn tiếng Việt và danh sách giá trị hợp lệ.
 * =====================================================================
 */
enum KnowledgeSourceType: string
{
    case OwnerTraining = 'owner_training';
    case StudioLab = 'studio_lab';
    case DraftEdit = 'draft_edit';
    case WonConversation = 'won_conversation';
    case OwnerShadow = 'owner_shadow';
    case Manual = 'manual';

    /**
     * CHỨC NĂNG: Trả về nhãn tiếng Việt cho nguồn tạo mục tri thức.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return match ($this) {
            self::OwnerTraining   => 'Chủ shop dạy trực tiếp',
            self::StudioLab       => 'Studio Sandbox Lab',
            self::DraftEdit       => 'Sửa nháp AI',
            self::WonConversation => 'Hội thoại chốt đơn',
            self::OwnerShadow     => 'Chủ shop tư vấn',
            self::Manual          => 'Tạo thủ công',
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
