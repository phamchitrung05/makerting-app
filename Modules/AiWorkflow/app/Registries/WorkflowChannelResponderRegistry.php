<?php

namespace Modules\AiWorkflow\Registries;

use Modules\Core\Contracts\WorkflowChannelResponderContract;
use Modules\Core\Contracts\WorkflowChannelResponderRegistryContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Registry lưu các `WorkflowChannelResponderContract`
 * theo `channelType()` (vd `'inbox_conversation'`) do các module Tầng 4 đăng ký.
 * =====================================================================
 */
class WorkflowChannelResponderRegistry implements WorkflowChannelResponderRegistryContract
{
    /**
     * @var array<string, WorkflowChannelResponderContract>
     */
    private array $responders = [];

    public function register(WorkflowChannelResponderContract $responder): void
    {
        $this->responders[$responder->channelType()] = $responder;
    }

    public function get(string $channelType): ?WorkflowChannelResponderContract
    {
        return $this->responders[$channelType] ?? null;
    }
}
