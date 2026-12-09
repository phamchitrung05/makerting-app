<?php

namespace Modules\Media\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Media\Ai\Tools\GenerateDirectAiImageTool;
use Modules\Media\Ai\Tools\SearchMediaAssetsTool;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký AI Tools của module Media vào AgentToolRegistry.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): Đăng ký SearchMediaAssetsTool & GenerateDirectAiImageTool.
 * =====================================================================
 */
class RegisterAiStudio implements ModuleRegistrarContract
{
    /**
     * CHỨC NĂNG: Đăng ký các AI Agent tools của Media khi AgentToolRegistryContract khả dụng.
     * INPUT: Container $app. OUTPUT: void.
     * SIDE EFFECT: Cập nhật AgentToolRegistryContract.
     */
    public function register(Container $app): void
    {
        if (! $app->bound(AgentToolRegistryContract::class)) {
            return;
        }

        /** @var AgentToolRegistryContract $toolRegistry */
        $toolRegistry = $app->make(AgentToolRegistryContract::class);
        $toolRegistry->register(new SearchMediaAssetsTool());
        $toolRegistry->register(new GenerateDirectAiImageTool());
    }
}
