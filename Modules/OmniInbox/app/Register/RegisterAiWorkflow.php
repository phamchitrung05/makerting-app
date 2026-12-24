<?php

namespace Modules\OmniInbox\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\WorkflowChannelResponderRegistryContract;
use Modules\OmniInbox\Services\InboxWorkflowChannelResponder;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký bộ phản hồi kênh `InboxWorkflowChannelResponder`
 * của `OmniInbox` vào `WorkflowChannelResponderRegistryContract` (Tầng 0 Core).
 * =====================================================================
 *
 * Bảo đảm giao tiếp 1 chiều an toàn (`$app->bound(...)`): không import trực
 * tiếp bất kỳ class nào trong `Modules/AiWorkflow`.
 * =====================================================================
 */
class RegisterAiWorkflow implements ModuleRegistrarContract
{
    public function register(Container $app): void
    {
        if ($app->bound(WorkflowChannelResponderRegistryContract::class)) {
            /** @var WorkflowChannelResponderRegistryContract $registry */
            $registry = $app->make(WorkflowChannelResponderRegistryContract::class);
            $registry->register($app->make(InboxWorkflowChannelResponder::class));
        }
    }
}
