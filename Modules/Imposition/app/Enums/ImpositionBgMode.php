<?php

namespace Modules\Imposition\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: BackedEnum định nghĩa chế độ tách nền ảnh tem đầu vào.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label(): trả nhãn tiếng Việt mô tả chế độ tách nền.
 * - values(): trả danh sách giá trị chuỗi hợp lệ.
 * =====================================================================
 */
enum ImpositionBgMode: string
{
    case None = 'none';
    case FloodFill = 'flood_fill';
    case AiRembg = 'ai_rembg';

    /**
     * CHỨC NĂNG: Trả tên tiếng Việt của chế độ tách nền.
     * INPUT : không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function label(): string
    {
        return match ($this) {
            self::None      => 'Giữ nguyên ảnh gốc (đã trong suốt / full nền)',
            self::FloodFill => 'Tách nền phẳng ngoài biên (OpenCV Flood-Fill)',
            self::AiRembg   => 'Tách nền thông minh AI (ảnh chụp / nền phức tạp)',
        };
    }

    /**
     * CHỨC NĂNG: Trả danh sách giá trị chuỗi hợp lệ cho validation.
     * INPUT : không. OUTPUT: list<string>. SIDE EFFECT: không.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
