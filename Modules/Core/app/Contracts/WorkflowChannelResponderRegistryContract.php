<?php

namespace Modules\Core\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Contract Registry đăng ký các `WorkflowChannelResponderContract`
 * tại Tầng 0 (`Core`) để các module Tầng 4 (`OmniInbox`, ...) tự đăng ký
 * bộ phản hồi mà không phải import class của `Modules/AiWorkflow`.
 * =====================================================================
 */
interface WorkflowChannelResponderRegistryContract
{
    public function register(WorkflowChannelResponderContract $responder): void;

    public function get(string $channelType): ?WorkflowChannelResponderContract;
}
