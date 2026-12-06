<?php

namespace Modules\OmniInbox\Enums;

/**
 * CHỨC NĂNG: Chế độ điều phối AI cho cuộc hội thoại.
 */
enum ConversationAiMode: string
{
    case AiAuto = 'ai_auto';
    case AiDraft = 'ai_draft';
    case HumanTakeover = 'human_takeover';

    public function label(): string
    {
        return match ($this) {
            self::AiAuto        => 'AI Tự động 24/7',
            self::AiDraft       => 'AI Soạn nháp (Duyệt gửi)',
            self::HumanTakeover => 'Nhân viên tiếp quản',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }
}
