<?php

namespace Modules\AiAgentStudio\Services;

use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Identity\Models\User;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Helper kiểm tra quyền Spatie (`guard = admin`) dùng chung
 * cho `StudioDataQueryExecutor` và `ExecutiveSummaryExecutor`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - allows(?string $permission, AgentExecutionContextContract $context): kiểm tra quyền user.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Tên quyền Spatie (`?string`) và `AgentExecutionContextContract`.
 * - OUTPUT: `bool` xác nhận user có được phép đọc dữ liệu/báo cáo hay không.
 * =====================================================================
 */
class StudioUserPermissionChecker
{
    /**
     * CHỨC NĂNG: Kiểm tra user trong `AgentExecutionContextContract` có quyền đọc tương ứng không.
     * INPUT: ?string $permission, AgentExecutionContextContract $context.
     * OUTPUT: bool (`true` nếu `$permission` rỗng, user là `super-admin`, hoặc có quyền trên guard `admin`).
     */
    public static function allows(?string $permission, AgentExecutionContextContract $context): bool
    {
        if ($permission === null || trim($permission) === '') {
            return true;
        }

        $userId = $context->userId();
        if ($userId === null) {
            return false;
        }

        $user = User::query()->find($userId);
        if ($user === null) {
            return false;
        }

        if ($user->hasRole('super-admin', 'admin') || $user->isSuperAdmin()) {
            return true;
        }

        try {
            return $user->hasPermissionTo($permission, 'admin');
        } catch (PermissionDoesNotExist) {
            return false;
        }
    }
}
