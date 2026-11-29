<?php

namespace Modules\AiAgentStudio\TaskCenter;

use Modules\TaskCenter\Contracts\TaskRunAdapterContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Adapter hiển thị tiến trình chạy AI Agent trên TaskCenter.
 * =====================================================================
 *
 * Đăng ký vào `TaskRunAdapterRegistry` trong `AiAgentStudioServiceProvider::boot()`
 * để `<SystemTaskQueuePopup>` hiển thị đúng nhãn, icon và đường dẫn chi tiết.
 * =====================================================================
 */
class StudioAgentTaskAdapter implements TaskRunAdapterContract
{
    public const TASK_TYPE = 'ai_agent.run';

    public function module(): string
    {
        return 'aiagentstudio';
    }

    public function taskType(): string
    {
        return self::TASK_TYPE;
    }

    public function label(): string
    {
        return 'Chạy AI Agent';
    }

    public function icon(): string
    {
        return 'tabler-robot';
    }

    public function detailRoute(): ?string
    {
        return 'admin-ai-agent-studio-agents-list';
    }
}
