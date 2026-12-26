<?php

namespace Modules\Imposition\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Imposition\Ai\Tools\ImpositionAnalyzeAndQuoteTool;
use Modules\Imposition\Ai\Tools\ImpositionQuoteTool;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký AI Tool `imposition.calculate_and_quote` của
 * `Modules/Imposition` vào `AiAgentStudio` qua Core Contract.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(): đưa `ImpositionQuoteTool` vào `AgentToolRegistryContract`.
 * =====================================================================
 */
class RegisterAiStudio implements ModuleRegistrarContract
{
    /**
     * CHỨC NĂNG: Đăng ký tool báo giá bình bài cho Agent Hoa & `AiWorkflow`.
     * INPUT : Container $app. OUTPUT: void. SIDE EFFECT: ghi đăng ký vào `AgentToolRegistryContract`.
     */
    public function register(Container $app): void
    {
        if ($app->bound(AgentToolRegistryContract::class)) {
            /** @var AgentToolRegistryContract $toolRegistry */
            $toolRegistry = $app->make(AgentToolRegistryContract::class);
            $toolRegistry->register(new ImpositionQuoteTool());
            $toolRegistry->register(new ImpositionAnalyzeAndQuoteTool());
        }
    }
}
