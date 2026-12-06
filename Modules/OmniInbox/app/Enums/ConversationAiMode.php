<?php

namespace Modules\OmniInbox\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum chế độ điều phối AI cho cuộc hội thoại OmniInbox.
 * =====================================================================
 *
 * Áp dụng ở cả `OmniInboxSettings`, `InboxChannel::default_ai_mode` và
 * `InboxConversation::ai_mode` để chọn giữa tự động gửi (`ai_auto`), soạn nháp
 * chờ duyệt (`ai_draft`) hay nhân viên trực tiếp tiếp quản (`human_takeover`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label(): trả nhãn hiển thị tiếng Việt của chế độ AI.
 * - values(): trả danh sách giá trị hợp lệ.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : giá trị string hoặc enum case `ConversationAiMode`.
 * - OUTPUT: nhãn tiếng Việt và mảng giá trị string hợp lệ.
 * =====================================================================
 */
enum ConversationAiMode: string
{
    case AiAuto = 'ai_auto';
    case AiDraft = 'ai_draft';
    case HumanTakeover = 'human_takeover';

    /**
     * CHỨC NĂNG: Trả về nhãn tiếng Việt cho chế độ AI của hội thoại.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return match ($this) {
            self::AiAuto        => 'AI Tự động 24/7',
            self::AiDraft       => 'AI Soạn nháp (Duyệt gửi)',
            self::HumanTakeover => 'Nhân viên tiếp quản',
        };
    }

    /**
     * CHỨC NĂNG: Danh sách giá trị string hợp lệ cho validation.
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }
}
