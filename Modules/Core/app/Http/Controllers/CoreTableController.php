<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Contracts\BulkActionRegistryContract;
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
        private readonly BulkActionRegistryContract $bulkActions,
    ) {}

    /**
     * GET /api/v1/admin/core/tables/{scope}
     * Trả `{ scope, filters, columns, bulk_actions }` cho component `<CoreTableToolbar>`.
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

        $description = $this->registry->describe($scope);
        $description['bulk_actions'] = $this->bulkActions->describeForUser($scope, $user);

        return BaseResponse::success(
            $description,
            'Lấy cấu hình bộ lọc và cột bảng thành công',
        );
    }
}
