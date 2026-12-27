<?php

namespace Modules\AiAgentStudio\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: 6 loại quan hệ giữa ứng viên Q&A mới và Kho Tri thức
 * hiện hành (`CandidateRelationType`).
 * =====================================================================
 */
enum CandidateRelationType: string
{
    case New = 'new';
    case Duplicate = 'duplicate';
    case Paraphrase = 'paraphrase';
    case Complementary = 'complementary';
    case Conflict = 'conflict';
    case Related = 'related';

    public function label(): string
    {
        return match ($this) {
            self::New           => 'Mới hoàn toàn',
            self::Duplicate     => 'Trùng lặp',
            self::Paraphrase    => 'Khác cách hỏi (Biến thể)',
            self::Complementary => 'Bổ sung thông tin',
            self::Conflict      => 'Mâu thuẫn (Cần soát)',
            self::Related       => 'Liên quan (Giữ riêng)',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::New           => 'primary',
            self::Duplicate     => 'secondary',
            self::Paraphrase    => 'info',
            self::Complementary => 'success',
            self::Conflict      => 'error',
            self::Related       => 'warning',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }
}
