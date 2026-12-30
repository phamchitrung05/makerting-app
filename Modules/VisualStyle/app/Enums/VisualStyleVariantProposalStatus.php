<?php

namespace Modules\VisualStyle\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: BackedEnum trạng thái phiếu Đề xuất tách Biến thể
 * Visual Style mới (`visual_style_variant_proposals.status`).
 * =====================================================================
 */
enum VisualStyleVariantProposalStatus: string
{
    case Pending  = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';

    /** CHỨC NĂNG: Trả nhãn tiếng Việt để hiển thị. */
    public function label(): string
    {
        return match ($this) {
            self::Pending  => 'Chờ duyệt',
            self::Approved => 'Đã duyệt (Tạo Style Nháp)',
            self::Rejected => 'Đã từ chối',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
