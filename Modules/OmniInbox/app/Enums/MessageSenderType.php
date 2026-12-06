<?php

namespace Modules\OmniInbox\Enums;

/**
 * CHỨC NĂNG: Vai trò người gửi tin nhắn.
 */
enum MessageSenderType: string
{
    case Customer = 'customer';
    case Staff = 'staff';
    case AiAuto = 'ai_auto';
    case System = 'system';
}
