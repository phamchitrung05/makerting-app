<?php

namespace Modules\OmniInbox\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum vai trò người gửi tin nhắn (`inbox_messages.sender_type`).
 * =====================================================================
 *
 * Phân biệt tin do khách hàng, nhân viên CSKH, AI gửi tự động hay thông báo
 * hệ thống phát ra.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - Không có (Backed Enum thuần).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : case `Customer | Staff | AiAuto | System`.
 * - OUTPUT: giá trị string tương ứng lưu DB.
 * =====================================================================
 */
enum MessageSenderType: string
{
    case Customer = 'customer';
    case Staff = 'staff';
    case AiAuto = 'ai_auto';
    case System = 'system';
}
