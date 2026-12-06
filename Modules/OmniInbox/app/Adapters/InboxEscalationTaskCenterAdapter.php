<?php

namespace Modules\OmniInbox\Adapters;

use Illuminate\Support\Str;
use Modules\TaskCenter\Adapters\BaseTaskRunAdapter;
use Modules\TaskCenter\Models\SystemTaskRun;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Adapter TaskCenter ghi nhận cảnh báo khi AI Agent
 * chuyển giao hội thoại OmniInbox cho nhân viên thật xử lý.
 * =====================================================================
 */
class InboxEscalationTaskCenterAdapter extends BaseTaskRunAdapter
{
    public const MODULE = 'omniinbox';
    public const TASK_TYPE = 'inbox.escalate_to_staff';

    public function module(): string
    {
        return self::MODULE;
    }

    public function taskType(): string
    {
        return self::TASK_TYPE;
    }

    public function label(): string
    {
        return 'Khách Inbox cần nhân viên hỗ trợ';
    }

    public function icon(): string
    {
        return 'tabler-bell-ringing';
    }

    public function category(): string
    {
        return self::CATEGORY_NORMAL;
    }

    public function formatTitle(array $context = []): string
    {
        $customer = trim((string) ($context['customer_name'] ?? 'Khách hàng'));
        $reason = trim((string) ($context['reason'] ?? ''));

        return $reason !== ''
            ? Str::limit("Cần hỗ trợ: {$customer} — {$reason}", 120, '')
            : "Cần hỗ trợ: {$customer}";
    }

    public function detailRoute(?SystemTaskRun $task = null): string|array|null
    {
        return 'admin-omni-inbox-conversations';
    }
}
