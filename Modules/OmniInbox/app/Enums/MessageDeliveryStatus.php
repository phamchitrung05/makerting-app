<?php

namespace Modules\OmniInbox\Enums;

/**
 * CHỨC NĂNG: Trạng thái gửi tin nhắn ra nền tảng ngoài.
 */
enum MessageDeliveryStatus: string
{
    case Pending = 'pending';
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Failed = 'failed';
}
