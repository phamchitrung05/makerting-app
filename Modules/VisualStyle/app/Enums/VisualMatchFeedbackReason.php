<?php

namespace Modules\VisualStyle\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: BackedEnum phân loại lý do phản hồi vận hành khi nhân
 * viên đổi hoặc từ chối đề xuất Style (`visual_matches.feedback_reason`).
 * =====================================================================
 *
 * Chuẩn bị sẵn cho vòng phản hồi Giai đoạn 3: tách rõ lỗi phong cách với
 * lỗi chữ/nội dung hoặc khách đổi ý (vd chỉ sửa SĐT không tính sai Style).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label(): trả nhãn tiếng Việt cho UI phản hồi.
 * - countsAsStyleRejection(): xác định lý do này có tính là sai phong cách không.
 * - values(): trả danh sách giá trị hợp lệ cho validation.
 * =====================================================================
 */
enum VisualMatchFeedbackReason: string
{
    case WrongStyle = 'wrong_style';
    case WrongContent = 'wrong_content';
    case TextError = 'text_error';
    case LayoutError = 'layout_error';
    case CustomerChangedMind = 'customer_changed_mind';

    /**
     * CHỨC NĂNG: Trả tên tiếng Việt của lý do phản hồi.
     * INPUT : không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function label(): string
    {
        return match ($this) {
            self::WrongStyle          => 'Sai phong cách thiết kế',
            self::WrongContent        => 'Sai nội dung / chủ thể',
            self::TextError           => 'Lỗi chính tả / dấu tiếng Việt / SĐT',
            self::LayoutError         => 'Lỗi bố cục / tỷ lệ in ấn',
            self::CustomerChangedMind => 'Khách đổi ý hoặc chỉ sửa chi tiết nhỏ',
        };
    }

    /**
     * CHỨC NĂNG: Cho biết phản hồi này có được tính vào tỷ lệ từ chối Style hay không.
     * INPUT : không. OUTPUT: bool. SIDE EFFECT: không.
     */
    public function countsAsStyleRejection(): bool
    {
        return $this === self::WrongStyle;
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
