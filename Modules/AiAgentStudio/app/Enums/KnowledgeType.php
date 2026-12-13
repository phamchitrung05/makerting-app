<?php

namespace Modules\AiAgentStudio\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum phân loại 3 dạng tri thức trong Kho Tri thức chung
 * (`ai_agent_knowledge_items.knowledge_type`).
 * =====================================================================
 *
 * - `qa`        : Cặp Khách hỏi – Đáp chuẩn (dùng tra cứu theo tình huống).
 * - `guideline` : Quy chuẩn kỹ thuật / mẹo chuyên môn 1 chiều (dùng tra cứu khi cần).
 * - `rule`      : Nguyên tắc hành vi bắt buộc tiêm tự động vào System Prompt của Agent.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label()  : trả về tên tiếng Việt của loại tri thức.
 * - values() : trả về danh sách mã string hợp lệ cho validation.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Enum case `KnowledgeType`.
 * - OUTPUT: Chuỗi mã loại tri thức và nhãn hiển thị tiếng Việt.
 * =====================================================================
 */
enum KnowledgeType: string
{
    case Qa = 'qa';
    case Guideline = 'guideline';
    case Rule = 'rule';

    /**
     * CHỨC NĂNG: Trả về nhãn tiếng Việt hiển thị trên UI cho loại tri thức.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return match ($this) {
            self::Qa        => 'Hỏi – Đáp (Q&A)',
            self::Guideline => 'Quy chuẩn & Hướng dẫn',
            self::Rule      => 'Nguyên tắc bắt buộc (Rule)',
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
