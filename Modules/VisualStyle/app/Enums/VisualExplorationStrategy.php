<?php

namespace Modules\VisualStyle\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: BackedEnum chiến lược chọn số lượng phương án trong
 * 1 bộ phối đa phương án (`visual_exploration_packs.strategy`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label(): trả nhãn tiếng Việt hiển thị trên UI.
 * - resolveVariantCount(): quy đổi chiến lược và số lượng yêu cầu sang
 *   số phương án thực tế (kẹp trong khoảng 3..7 với chiến lược Custom).
 * - values(): trả danh sách toàn bộ giá trị hợp lệ cho validation.
 * =====================================================================
 */
enum VisualExplorationStrategy: string
{
    public const MIN_VARIANTS = 3;

    public const MAX_VARIANTS = 7;

    case Quick3 = 'quick_3';
    case Balanced4 = 'balanced_4';
    case Wide6 = 'wide_6';
    case Custom = 'custom';

    /**
     * CHỨC NĂNG: Trả nhãn tiếng Việt của chiến lược phối phương án.
     * INPUT : không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function label(): string
    {
        return match ($this) {
            self::Quick3    => '3 mẫu nhanh',
            self::Balanced4 => '4 mẫu chuẩn',
            self::Wide6     => '6 mẫu mở rộng',
            self::Custom    => 'Tùy chọn số mẫu',
        };
    }

    /**
     * CHỨC NĂNG: Tính số lượng biến thể cần sinh theo chiến lược hiện tại.
     * INPUT : ?int $requested (chỉ áp dụng khi chiến lược là `Custom`).
     * OUTPUT: int (3..7). SIDE EFFECT: không.
     */
    public function resolveVariantCount(?int $requested = null): int
    {
        return match ($this) {
            self::Quick3    => 3,
            self::Balanced4 => 4,
            self::Wide6     => 6,
            self::Custom    => $requested === null
                ? 4
                : max(self::MIN_VARIANTS, min(self::MAX_VARIANTS, $requested)),
        };
    }

    /**
     * CHỨC NĂNG: Trả danh sách giá trị chuỗi hợp lệ dùng trong validation.
     * INPUT : không. OUTPUT: list<string>. SIDE EFFECT: không.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
