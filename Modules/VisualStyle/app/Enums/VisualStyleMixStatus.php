<?php

namespace Modules\VisualStyle\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: BackedEnum trạng thái vòng đời 1 bản phối DNA 3 lớp
 * (`visual_style_mixes.status`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label(): trả nhãn tiếng Việt hiển thị trên UI Playground & Audit.
 * - values(): trả danh sách toàn bộ giá trị hợp lệ cho validation.
 * =====================================================================
 */
enum VisualStyleMixStatus: string
{
    case Draft = 'draft';
    case Resolved = 'resolved';
    case Locked = 'locked';
    case Superseded = 'superseded';
    case Archived = 'archived';

    /**
     * CHỨC NĂNG: Trả nhãn tiếng Việt của trạng thái bản phối DNA.
     * INPUT : không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function label(): string
    {
        return match ($this) {
            self::Draft      => 'Bản nháp',
            self::Resolved   => 'Đã tổng hợp 3 lớp',
            self::Locked     => 'Đã khóa cố định',
            self::Superseded => 'Đã có bản mới hơn',
            self::Archived   => 'Lưu trữ',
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
