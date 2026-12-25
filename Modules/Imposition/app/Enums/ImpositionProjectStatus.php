<?php

namespace Modules\Imposition\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: BackedEnum mô tả vòng đời một phiên bình file in ấn.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label(): trả nhãn trạng thái tiếng Việt hiển thị trên UI/TaskCenter.
 * - values(): trả danh sách giá trị trạng thái hợp lệ.
 * =====================================================================
 */
enum ImpositionProjectStatus: string
{
    case Draft = 'draft';
    case Analyzed = 'analyzed';
    case LayoutReady = 'layout_ready';
    case Exporting = 'exporting';
    case Exported = 'exported';
    case Failed = 'failed';

    /**
     * CHỨC NĂNG: Trả tên hiển thị tiếng Việt của trạng thái phiên bình.
     * INPUT : không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function label(): string
    {
        return match ($this) {
            self::Draft       => 'Nháp',
            self::Analyzed    => 'Đã phân tích mẫu',
            self::LayoutReady => 'Sẵn sàng xuất file',
            self::Exporting   => 'Đang xuất file',
            self::Exported    => 'Đã xuất PDF/PLT',
            self::Failed      => 'Lỗi xử lý',
        };
    }

    /**
     * CHỨC NĂNG: Trả danh sách giá trị trạng thái hợp lệ cho validation.
     * INPUT : không. OUTPUT: list<string>. SIDE EFFECT: không.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
