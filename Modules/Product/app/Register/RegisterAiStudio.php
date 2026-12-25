<?php

namespace Modules\Product\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Product\Ai\Entities\ProductQueryEntity;
use Modules\Product\Ai\Skills\ProductCatalogLookupSkill;
use Modules\Product\Ai\Tools\MatchProductCatalogTool;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký nguồn dữ liệu `product` và Skill tra cứu sản
 * phẩm (`product.catalog_lookup`) vào AiAgentStudio.
 * =====================================================================
 *
 * Kiểm tra `$app->bound(...)` để giữ phụ thuộc lỏng — tắt `AiAgentStudio`
 * thì module `Product` vẫn chạy bình thường.
 * =====================================================================
 */
class RegisterAiStudio implements ModuleRegistrarContract
{
    public function register(Container $app): void
    {
        if ($app->bound(QueryableEntityRegistryContract::class)) {
            $app->make(QueryableEntityRegistryContract::class)
                ->register(new ProductQueryEntity());
        }

        if ($app->bound(AgentSkillRegistryContract::class)) {
            $app->make(AgentSkillRegistryContract::class)
                ->register(new ProductCatalogLookupSkill());
        }

        if ($app->bound(AgentToolRegistryContract::class)) {
            $app->make(AgentToolRegistryContract::class)
                ->register(new MatchProductCatalogTool());
        }
    }
}
