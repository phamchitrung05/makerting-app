<?php

namespace Modules\VisualStyle\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: BackedEnum trạng thái sinh ảnh của từng biến thể
 * trong bộ phối đa phương án (`visual_exploration_variants.status`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label(): trả nhãn tiếng Việt hiển thị trên UI.
 * - values(): trả danh sách toàn bộ giá trị hợp lệ cho validation.
 * =====================================================================
 */
enum VisualExplorationVariantStatus: string
{
    case Planned = 'planned';
    case Queued = 'queued';
    case Generating = 'generating';
    case Ready = 'ready';
    case Failed = 'failed';

    /**
     * CHỨC NĂNG: Trả nhãn tiếng Việt của trạng thái biến thể.
     * INPUT : không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function label(): string
    {
        return match ($this) {
            self::Planned    => 'Đã lập công thức',
            self::Queued     => 'Đang chờ tạo ảnh',
            self::Generating => 'Đang tạo ảnh',
            self::Ready      => 'Đã có ảnh',
            self::Failed     => 'Tạo ảnh lỗi',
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
