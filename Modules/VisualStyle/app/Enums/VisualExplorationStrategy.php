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
 * - minVariants() / maxVariants(): đọc giới hạn số phương án từ cấu hình.
 * - resolveVariantCount(): quy đổi chiến lược và số lượng yêu cầu sang
 *   số phương án thực tế (không vượt `max_variants` với mọi chiến lược).
 * - values(): trả danh sách toàn bộ giá trị hợp lệ cho validation.
 * =====================================================================
 */
enum VisualExplorationStrategy: string
{
    /** Trần cứng theo số slot A..G, cấu hình không vượt qua được. */
    private const SLOT_LIMIT = 7;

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
     * CHỨC NĂNG: Số phương án tối đa mỗi bộ (`visualstyle.exploration.max_variants`), luôn trong 1..7.
     * INPUT : không. OUTPUT: int. SIDE EFFECT: đọc config.
     */
    public static function maxVariants(): int
    {
        return max(1, min(self::SLOT_LIMIT, (int) config('visualstyle.exploration.max_variants', self::SLOT_LIMIT)));
    }

    /**
     * CHỨC NĂNG: Số phương án tối thiểu mỗi bộ (`visualstyle.exploration.min_variants`), không vượt mức tối đa.
     * INPUT : không. OUTPUT: int. SIDE EFFECT: đọc config.
     */
    public static function minVariants(): int
    {
        return max(1, min(self::maxVariants(), (int) config('visualstyle.exploration.min_variants', 3)));
    }

    /**
     * CHỨC NĂNG: Tính số lượng biến thể cần sinh theo chiến lược hiện tại.
     * INPUT : ?int $requested (chỉ áp dụng khi chiến lược là `Custom`).
     * OUTPUT: int, không vượt `maxVariants()`. SIDE EFFECT: đọc config.
     */
    public function resolveVariantCount(?int $requested = null): int
    {
        $count = match ($this) {
            self::Quick3    => 3,
            self::Balanced4 => 4,
            self::Wide6     => 6,
            self::Custom    => max(self::minVariants(), $requested ?? (int) config('visualstyle.exploration.default_variants', 4)),
        };

        return min(self::maxVariants(), $count);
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
