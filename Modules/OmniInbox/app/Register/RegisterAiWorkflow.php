<?php

namespace Modules\OmniInbox\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\WorkflowChannelResponderRegistryContract;
use Modules\OmniInbox\Services\Executive\ExecutiveRoomWorkflowResponder;
use Modules\OmniInbox\Services\InboxWorkflowChannelResponder;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký các bộ phản hồi kênh (`InboxWorkflowChannelResponder`
 * và `ExecutiveRoomWorkflowResponder`) của `OmniInbox` vào
 * `WorkflowChannelResponderRegistryContract` (Tầng 0 Core).
 * =====================================================================
 *
 * Bảo đảm giao tiếp 1 chiều an toàn (`$app->bound(...)`): không import trực
 * tiếp bất kỳ class nào trong `Modules/AiWorkflow`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(): đăng ký bộ phản hồi hội thoại khách và phòng Điều hành vào registry.
 * =====================================================================
 */
class RegisterAiWorkflow implements ModuleRegistrarContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký các bộ phản hồi kênh của `OmniInbox` vào registry workflow.
     * =====================================================================
     * INPUT : Container $app.
     * OUTPUT: void.
     * SIDE EFFECT: Đăng ký `InboxWorkflowChannelResponder` và
     *              `ExecutiveRoomWorkflowResponder` vào `WorkflowChannelResponderRegistryContract`.
     * =====================================================================
     */
    public function register(Container $app): void
    {
        if ($app->bound(WorkflowChannelResponderRegistryContract::class)) {
            /** @var WorkflowChannelResponderRegistryContract $registry */
            $registry = $app->make(WorkflowChannelResponderRegistryContract::class);
            $registry->register($app->make(InboxWorkflowChannelResponder::class));
            $registry->register($app->make(ExecutiveRoomWorkflowResponder::class));
        }
    }
}
