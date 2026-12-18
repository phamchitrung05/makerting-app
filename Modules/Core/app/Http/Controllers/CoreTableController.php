<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Contracts\TableSchemaRegistryContract;
use Modules\Core\Http\Responses\BaseResponse;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Trả cấu hình Filter & Cột hiển thị đã đăng ký theo `scope`.
 * =====================================================================
 */
class CoreTableController extends Controller
{
    public function __construct(
        private readonly TableSchemaRegistryContract $registry,
    ) {}

    /**
     * GET /api/v1/admin/core/tables/{scope}
     * Trả `{ scope, filters, columns }` cho component `<CoreTableToolbar>`.
     */
    public function show(Request $request, string $scope): JsonResponse
    {
        $schema = $this->registry->get($scope);
        if ($schema === null) {
            return BaseResponse::error("Chưa đăng ký cấu hình bảng cho phân vùng '{$scope}'.", 404);
        }

        $permission = $schema->requiredPermission();
        $user = $request->user();
        if ($permission !== null && ($user === null || ! $user->can($permission))) {
            return BaseResponse::error('Bạn không có quyền truy cập cấu hình bảng này.', 403);
        }

        return BaseResponse::success(
            $this->registry->describe($scope),
            'Lấy cấu hình bộ lọc và cột bảng thành công',
        );
    }
}
