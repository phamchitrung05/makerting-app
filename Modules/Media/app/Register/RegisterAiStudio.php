<?php

namespace Modules\Media\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Media\Ai\Entities\MediaQueryEntity;
use Modules\Media\Ai\Tools\AttachLibraryImageTool;
use Modules\Media\Ai\Tools\GenerateDirectAiImageTool;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký AI Tool đặc thù & nguồn dữ liệu `media` vào AiAgentStudio.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): Đăng ký `GenerateDirectAiImageTool` & `MediaQueryEntity`.
 * =====================================================================
 */
class RegisterAiStudio implements ModuleRegistrarContract
{
    /**
     * CHỨC NĂNG: Đăng ký tool sinh ảnh AI và nguồn dữ liệu đọc `media`.
     * INPUT: Container $app. OUTPUT: void.
     * SIDE EFFECT: Cập nhật AgentToolRegistryContract & QueryableEntityRegistryContract.
     */
    public function register(Container $app): void
    {
        if ($app->bound(AgentToolRegistryContract::class)) {
            /** @var AgentToolRegistryContract $toolRegistry */
            $toolRegistry = $app->make(AgentToolRegistryContract::class);
            $toolRegistry->register(new GenerateDirectAiImageTool());
            $toolRegistry->register(new AttachLibraryImageTool());
        }

        if ($app->bound(QueryableEntityRegistryContract::class)) {
            $app->make(QueryableEntityRegistryContract::class)
                ->register(new MediaQueryEntity());
        }
    }
}
