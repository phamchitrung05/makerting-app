<?php

namespace Modules\VisualStyle\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: BackedEnum trạng thái vòng đời 1 bộ phương án phối
 * đa phương án (`visual_exploration_packs.status`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label(): trả nhãn tiếng Việt hiển thị trên UI.
 * - values(): trả danh sách toàn bộ giá trị hợp lệ cho validation.
 * =====================================================================
 */
enum VisualExplorationPackStatus: string
{
    case Planned = 'planned';
    case Generating = 'generating';
    case Ready = 'ready';
    case Partial = 'partial';
    case Selected = 'selected';
    case Failed = 'failed';

    /**
     * CHỨC NĂNG: Trả nhãn tiếng Việt của trạng thái bộ phương án.
     * INPUT : không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function label(): string
    {
        return match ($this) {
            self::Planned    => 'Đã lập công thức',
            self::Generating => 'Đang tạo ảnh',
            self::Ready      => 'Đã có ảnh',
            self::Partial    => 'Có mẫu bị lỗi',
            self::Selected   => 'Đã chốt mẫu',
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
