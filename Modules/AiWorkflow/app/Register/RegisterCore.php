<?php

namespace Modules\AiWorkflow\Register;

use Illuminate\Contracts\Container\Container;
use Modules\AiWorkflow\Tables\AiWorkflowTableSchemaProvider;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\TableSchemaRegistryContract;
use Modules\Identity\Registries\PermissionRegistry;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký nhóm quyền `workflow.*` của module AiWorkflow
 * vào `PermissionRegistry` (`Identity`).
 * =====================================================================
 */
class RegisterCore implements ModuleRegistrarContract
{
    public function register(Container $app): void
    {
        if (class_exists(PermissionRegistry::class) && $app->bound(PermissionRegistry::class)) {
            $app->make(PermissionRegistry::class)->registerModule('workflow', [
                'label'       => 'Quy trình Workflow (AI Canvas)',
                'permissions' => [
                    'workflow.view'    => 'Xem danh sách quy trình, sơ đồ Canvas và lịch sử phiên chạy',
                    'workflow.create'  => 'Tạo quy trình Workflow mới hoặc khởi tạo từ mẫu',
                    'workflow.update'  => 'Chỉnh sửa sơ đồ Canvas, cấu hình Node và chạy thử Sandbox',
                    'workflow.publish' => 'Xuất bản phiên bản mới (Publish) và khôi phục phiên bản cũ (Rollback)',
                    'workflow.manage'  => 'Xóa quy trình, tạm dừng/hủy phiên chạy và quản trị cấu hình Workflow',
                ],
            ]);
        }

        if ($app->bound(TableSchemaRegistryContract::class)) {
            $app->make(TableSchemaRegistryContract::class)->register(new AiWorkflowTableSchemaProvider());
        }
    }
}
