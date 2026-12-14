<?php

namespace Modules\Product\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Product\Ai\Entities\ProductQueryEntity;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký nguồn dữ liệu `product` vào AiAgentStudio.
 * =====================================================================
 *
 * Kiểm tra `$app->bound(QueryableEntityRegistryContract::class)` để giữ
 * phụ thuộc lỏng — tắt `AiAgentStudio` thì module `Product` vẫn chạy bình thường.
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
    }
}
