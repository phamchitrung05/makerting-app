<?php

namespace Modules\OmniInbox\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum trạng thái gửi tin nhắn ra nền tảng ngoài
 * (`inbox_messages.delivery_status`).
 * =====================================================================
 *
 * Dùng để theo dõi vòng đời tin nhắn đi qua `SendOutboundMessageJob`
 * và cho phép nhân viên bấm gửi lại khi `failed`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - Không có (Backed Enum thuần định nghĩa các case trạng thái).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : case `Pending | Sent | Delivered | Failed`.
 * - OUTPUT: giá trị string tương ứng trong DB.
 * =====================================================================
 */
enum MessageDeliveryStatus: string
{
    case Pending = 'pending';
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Failed = 'failed';
}
