<?php

namespace Modules\VisualStyle\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đóng gói kết quả đọc màu và thông tin cần kiểm tra lại.
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nhận ý màu và trạng thái xử lý.
 * - toArray(): xuất dữ liệu cho API.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Ý màu sạch, trạng thái dự phòng, thông báo và các mục bị bỏ.
 * - OUTPUT: Kết quả bất biến, có thể chuyển thành mảng.
 * =====================================================================
 */
final readonly class VisualBriefColorReadingDto
{
    /**
     * CHỨC NĂNG: Giữ kết quả đọc màu. INPUT: Ý màu và chẩn đoán. OUTPUT: DTO.
     * @param list<string> $dropped
     */
    public function __construct(
        public VisualColorIntentDto $intent,
        public bool $fallback = false,
        public ?string $notice = null,
        public array $dropped = [],
    ) {}

    /** CHỨC NĂNG: Xuất đúng khóa của API. INPUT: Không. OUTPUT: Mảng phản hồi. */
    public function toArray(): array
    {
        return [
            'color_intent' => $this->intent->toArray(),
            'fallback' => $this->fallback,
            'notice' => $this->notice,
            'dropped' => $this->dropped,
        ];
    }
}
