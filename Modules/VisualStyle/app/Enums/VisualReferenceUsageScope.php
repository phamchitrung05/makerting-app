<?php

namespace Modules\VisualStyle\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum phạm vi sử dụng hợp lệ của ảnh tham chiếu
 * (`visual_references.usage_scope`) — bảo vệ quyền riêng tư ảnh khách.
 * =====================================================================
 */
enum VisualReferenceUsageScope: string
{
    case LibraryShared = 'library_shared';
    case CaseOnly      = 'case_only';
    case ReferenceOnly = 'reference_only';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /** CHỨC NĂNG: Trả nhãn tiếng Việt để hiển thị. */
    public function label(): string
    {
        return match ($this) {
            self::LibraryShared => 'Dùng chung toàn thư viện',
            self::CaseOnly      => 'Chỉ dùng cho yêu cầu khách hiện tại',
            self::ReferenceOnly => 'Chỉ tham khảo phân tích (không gửi tạo ảnh)',
        };
    }
}
