<?php

namespace Modules\Order\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\BulkActionRegistryContract;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\TableSchemaRegistryContract;
use Modules\Identity\Registries\PermissionRegistry;
use Modules\Order\Actions\PrintOrdersBulkAction;
use Modules\Order\Tables\OrderTableSchemaProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký quyền `order.*` cho module Order vào Identity.
 * =====================================================================
 */
class RegisterCore implements ModuleRegistrarContract
{
    public function register(Container $app): void
    {
        if (class_exists(PermissionRegistry::class) && $app->bound(PermissionRegistry::class)) {
            $app->make(PermissionRegistry::class)->registerModule('order', [
                'label'       => 'Quản lý Đơn hàng (Order)',
                'permissions' => [
                    'order.view'   => 'Xem danh sách và chi tiết đơn hàng',
                    'order.create' => 'Tạo mới đơn hàng',
                    'order.update' => 'Cập nhật thông tin và trạng thái đơn hàng',
                    'order.manage' => 'Xóa đơn hàng',
                ],
            ]);
        }

        if ($app->bound(TableSchemaRegistryContract::class)) {
            $app->make(TableSchemaRegistryContract::class)->register(new OrderTableSchemaProvider());
        }

        if ($app->bound(BulkActionRegistryContract::class)) {
            $app->make(BulkActionRegistryContract::class)->register(new PrintOrdersBulkAction());
        }
    }
}
