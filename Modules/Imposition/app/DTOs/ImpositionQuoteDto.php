<?php

namespace Modules\Imposition\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến (`readonly class`) đóng gói trọn bộ kết quả
 * bình bài & báo giá tem tính theo tờ trả ra từ `ImpositionQuoteService`.
 * =====================================================================
 *
 * Dùng chung cho REST API (`POST /api/v1/admin/imposition/quote`) và
 * AI Tool (`imposition.calculate_and_quote`) của Agent Hoa.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): khởi tạo snapshot kết quả báo giá bình bài đầy đủ.
 * - toArray(): xuất khuôn JSON chuẩn gửi Controller và AI Studio Tool.
 * =====================================================================
 */
readonly class ImpositionQuoteDto
{
    /**
     * CHỨC NĂNG: Khởi tạo DTO báo giá bình bài hoàn chỉnh.
     * INPUT : Thông số phôi giấy, tem, kết quả bình, kế hoạch tờ, giá DC-A3 và gợi ý đơn nháp.
     * OUTPUT: Instance bất biến `ImpositionQuoteDto`. SIDE EFFECT: không.
     *
     * @param  array<string, mixed>  $preset
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $layout
     * @param  array<string, mixed>  $sheetsPlan
     * @param  array<string, mixed>  $pricing
     * @param  ?array<string, mixed>  $draftOrderHint
     */
    public function __construct(
        public array $preset,
        public array $item,
        public array $layout,
        public array $sheetsPlan,
        public array $pricing,
        public ?array $draftOrderHint = null,
    ) {}

    /**
     * CHỨC NĂNG: Chuyển DTO sang mảng JSON ổn định trả về cho API & Agent Hoa.
     * INPUT : không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'ok'               => true,
            'preset'           => $this->preset,
            'item'             => $this->item,
            'layout'           => $this->layout,
            'sheets_plan'      => $this->sheetsPlan,
            'pricing'          => $this->pricing,
            'draft_order_hint' => $this->draftOrderHint,
        ];
    }
}
