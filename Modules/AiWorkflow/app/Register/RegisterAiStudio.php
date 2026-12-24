<?php

namespace Modules\AiWorkflow\Register;

use Illuminate\Contracts\Container\Container;
use Modules\AiWorkflow\Ai\Entities\AiWorkflowRunQueryEntity;
use Modules\AiWorkflow\Ai\Tools\ControlWorkflowRunTool;
use Modules\AiWorkflow\Ai\Tools\InspectWorkflowRunsTool;
use Modules\AiWorkflow\Ai\Tools\ToggleWorkflowStatusTool;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký nguồn dữ liệu `ai_workflow_run` và 3 Tool quản trị
 * Workflow (`workflow.inspect_runs`, `workflow.control_run`, `workflow.toggle_status`)
 * vào `AiAgentStudio` cho Center Agent (Mai) qua Core Contracts.
 * =====================================================================
 */
class RegisterAiStudio implements ModuleRegistrarContract
{
    public function register(Container $app): void
    {
        if ($app->bound(QueryableEntityRegistryContract::class)) {
            /** @var QueryableEntityRegistryContract $entityRegistry */
            $entityRegistry = $app->make(QueryableEntityRegistryContract::class);
            $entityRegistry->register(new AiWorkflowRunQueryEntity());
        }

        if ($app->bound(AgentToolRegistryContract::class)) {
            /** @var AgentToolRegistryContract $toolRegistry */
            $toolRegistry = $app->make(AgentToolRegistryContract::class);
            $toolRegistry->register(new InspectWorkflowRunsTool());
            $toolRegistry->register(new ControlWorkflowRunTool());
            $toolRegistry->register(new ToggleWorkflowStatusTool());
        }
    }
}
