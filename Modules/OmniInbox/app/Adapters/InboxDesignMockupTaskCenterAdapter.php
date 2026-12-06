<?php

namespace Modules\OmniInbox\Adapters;

use Illuminate\Support\Str;
use Modules\TaskCenter\Adapters\BaseTaskRunAdapter;
use Modules\TaskCenter\Models\SystemTaskRun;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Adapter TaskCenter theo dõi tiến trình AI tạo ảnh
 * mockup / tư vấn hình ảnh trực tiếp trong hội thoại OmniInbox.
 * =====================================================================
 */
class InboxDesignMockupTaskCenterAdapter extends BaseTaskRunAdapter
{
    public const MODULE = 'omniinbox';
    public const TASK_TYPE = 'inbox.design_mockup';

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
        return 'Sinh ảnh mockup tư vấn Inbox';
    }

    public function icon(): string
    {
        return 'tabler-photo-spark';
    }

    public function category(): string
    {
        return self::CATEGORY_AI;
    }

    public function formatTitle(array $context = []): string
    {
        $suffix = trim((string) ($context['customer_name'] ?? $context['name'] ?? ''));

        return $suffix === ''
            ? $this->label()
            : 'Ảnh tư vấn Inbox — ' . Str::limit($suffix, 90, '');
    }

    public function detailRoute(?SystemTaskRun $task = null): string|array|null
    {
        return 'admin-omni-inbox-conversations';
    }
}
