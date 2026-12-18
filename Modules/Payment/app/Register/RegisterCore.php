<?php

namespace Modules\Payment\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\TableSchemaRegistryContract;
use Modules\Identity\Registries\PermissionRegistry;
use Modules\Payment\Tables\PaymentTableSchemaProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký quyền `payment.*` cho module Payment vào Identity.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): đăng ký 4 quyền `payment.view`, `payment.create`,
 *   `payment.update`, `payment.manage`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Service Container `$app`.
 * - OUTPUT: Đưa nhóm quyền `payment` vào `PermissionRegistry`.
 * =====================================================================
 */
class RegisterCore implements ModuleRegistrarContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký nhóm quyền quản trị Thanh toán & Công nợ vào `PermissionRegistry`.
     * =====================================================================
     *
     * INPUT: Container $app.
     * OUTPUT: void.
     * SIDE EFFECT: Ghi danh sách quyền vào `PermissionRegistry` trong container.
     * =====================================================================
     */
    public function register(Container $app): void
    {
        if (class_exists(PermissionRegistry::class) && $app->bound(PermissionRegistry::class)) {
            $app->make(PermissionRegistry::class)->registerModule('payment', [
                'label'       => 'Thanh toán & Công nợ (Payment)',
                'permissions' => [
                    'payment.view'   => 'Xem danh sách, chi tiết và thống kê các đợt thanh toán',
                    'payment.create' => 'Ghi nhận giao dịch đặt cọc, thu tiền theo đợt và hoàn tiền',
                    'payment.update' => 'Cập nhật, xác nhận đối soát hoặc hủy giao dịch thanh toán',
                    'payment.manage' => 'Xóa giao dịch thanh toán và đồng bộ lại công nợ đơn hàng',
                ],
            ]);
        }

        if ($app->bound(TableSchemaRegistryContract::class)) {
            $app->make(TableSchemaRegistryContract::class)->register(new PaymentTableSchemaProvider());
        }
    }
}
