<?php

namespace Modules\OmniInbox\Enums;

/**
 * CHỨC NĂNG: Chiều đi/đến của tin nhắn.
 */
enum MessageDirection: string
{
    case Inbound = 'inbound';
    case Outbound = 'outbound';
}
