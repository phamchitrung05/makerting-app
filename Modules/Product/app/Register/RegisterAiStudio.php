<?php

namespace Modules\Product\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Product\Ai\Tools\GetProductDetailTool;
use Modules\Product\Ai\Tools\SearchProductsTool;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký Tools tra cứu sản phẩm vào AiAgentStudio.
 * =====================================================================
 *
 * Kiểm tra `$app->bound(AgentToolRegistryContract::class)` để giữ phụ thuộc
 * lỏng — tắt `AiAgentStudio` thì module `Product` vẫn chạy bình thường.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): đăng ký `SearchProductsTool` và `GetProductDetailTool`.
 * =====================================================================
 */
class RegisterAiStudio implements ModuleRegistrarContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký 2 AI tools tra cứu sản phẩm vào `AgentToolRegistryContract`.
     * =====================================================================
     * INPUT: Container $app.
     * OUTPUT: void.
     * SIDE EFFECT: ghi `product.search` và `product.get_detail` vào Agent Tool Registry.
     * =====================================================================
     */
    public function register(Container $app): void
    {
        if (! $app->bound(AgentToolRegistryContract::class)) {
            return;
        }

        /** @var AgentToolRegistryContract $registry */
        $registry = $app->make(AgentToolRegistryContract::class);
        $registry->register(new SearchProductsTool());
        $registry->register(new GetProductDetailTool());
    }
}
