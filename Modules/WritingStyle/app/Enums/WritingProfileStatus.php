<?php

namespace Modules\WritingStyle\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum vòng đời của một Writing Profile (DNA văn phong).
 * =====================================================================
 *
 * Quy định luồng trạng thái: draft → analyzing → analyzed → active → archived
 * (hoặc failed nếu job phân tích gặp lỗi). Chỉ trạng thái `analyzed` hoặc
 * `active` kèm `is_active = true` mới dùng được cho Phòng thử và Agent khác.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : giá trị string từ DB/request hoặc enum case.
 * - OUTPUT: danh sách trạng thái khả dụng, helper kiểm tra kết thúc & nhãn UI.
 * =====================================================================
 */
enum WritingProfileStatus: string
{
    case Draft     = 'draft';
    case Analyzing = 'analyzing';
    case Analyzed  = 'analyzed';
    case Active    = 'active';
    case Archived  = 'archived';
    case Failed    = 'failed';

    /**
     * CHỨC NĂNG: Các trạng thái đã có DNA hợp lệ để viết thử/sử dụng.
     * INPUT: không. OUTPUT: self[].
     */
    public static function usable(): array
    {
        return [self::Analyzed, self::Active];
    }

    /**
     * CHỨC NĂNG: Trả về danh sách giá trị string hợp lệ.
     * INPUT: không. OUTPUT: string[].
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /**
     * CHỨC NĂNG: Kiểm tra trạng thái đã chốt vòng đời (không chạy nền nữa).
     * INPUT: không. OUTPUT: bool.
     */
    public function isTerminal(): bool
    {
        return in_array($this, [self::Archived, self::Failed], true);
    }

    /**
     * CHỨC NĂNG: Nhãn hiển thị tiếng Việt trên giao diện.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return match ($this) {
            self::Draft     => 'Nháp',
            self::Analyzing => 'Đang phân tích',
            self::Analyzed  => 'Đã giải mã',
            self::Active    => 'Hoạt động',
            self::Archived  => 'Lưu trữ',
            self::Failed    => 'Thất bại',
        };
    }
}
