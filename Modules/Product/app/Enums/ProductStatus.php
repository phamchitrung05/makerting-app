<?php

namespace Modules\Product\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum trạng thái sản phẩm trong module Product.
 * =====================================================================
 *
 * Định nghĩa các trạng thái vòng đời hiển thị & tư vấn sản phẩm:
 * - `active`   : Đang bán / mở tư vấn.
 * - `draft`    : Bản nháp (đang biên tập, chưa mở bán).
 * - `inactive` : Ngưng bán / tạm ẩn.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label(): trả nhãn tiếng Việt hiển thị trên UI/API.
 * - color(): trả màu Vuetify tương ứng (`success`, `warning`, `secondary`).
 * - options(): trả danh sách `{ value, label, color }` cho Select/Filter.
 * =====================================================================
 */
enum ProductStatus: string
{
    case Active = 'active';
    case Draft = 'draft';
    case Inactive = 'inactive';

    /**
     * CHỨC NĂNG: Trả về nhãn tiếng Việt cho trạng thái sản phẩm.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return match ($this) {
            self::Active   => 'Đang bán',
            self::Draft    => 'Bản nháp',
            self::Inactive => 'Ngưng bán',
        };
    }

    /**
     * CHỨC NĂNG: Trả về mã màu chip Vuetify cho từng trạng thái.
     * INPUT: không. OUTPUT: string.
     */
    public function color(): string
    {
        return match ($this) {
            self::Active   => 'success',
            self::Draft    => 'warning',
            self::Inactive => 'secondary',
        };
    }

    /**
     * CHỨC NĂNG: Xuất toàn bộ danh sách tùy chọn trạng thái cho Frontend API.
     * INPUT: không. OUTPUT: array<int, array{value: string, label: string, color: string}>.
     */
    public static function options(): array
    {
        return array_map(
            static fn (self $status): array => [
                'value' => $status->value,
                'label' => $status->label(),
                'color' => $status->color(),
            ],
            self::cases(),
        );
    }
}
