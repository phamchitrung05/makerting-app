<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Contracts\BulkActionContract;
use Modules\Core\Contracts\BulkActionRegistryContract;
use Modules\Core\Http\Requests\CoreBulkActionRequest;
use Modules\Core\Http\Responses\BaseResponse;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Điều phối thực thi thao tác hàng loạt (Bulk Actions) theo `scope`.
 * =====================================================================
 *
 * Endpoint: POST /api/v1/admin/core/tables/{scope}/bulk
 * - 404 nếu `scope` hoặc `action` chưa đăng ký trong `BulkActionRegistry`.
 * - 422 nếu dữ liệu không hợp lệ hoặc gọi action `mode: 'client'` lên server.
 * - 403 nếu user thiếu quyền `requiredPermission()`.
 * - 200 kèm kết quả chuẩn `BulkActionResultDto` (hỗ trợ partial success).
 * =====================================================================
 */
class CoreBulkActionController extends Controller
{
    public function __construct(
        private readonly BulkActionRegistryContract $registry,
    ) {}

    /**
     * CHỨC NĂNG: Thực thi một bulk action `mode: 'server'` đã đăng ký cho `scope`.
     * INPUT : CoreBulkActionRequest $request, string $scope.
     * OUTPUT: JsonResponse envelope `BaseResponse`.
     * SIDE EFFECT: ủy quyền xuống `BulkActionContract::execute()`.
     */
    public function execute(CoreBulkActionRequest $request, string $scope): JsonResponse
    {
        $user = $request->user();
        if ($user === null) {
            return BaseResponse::error('Chưa xác thực.', 401);
        }

        $validated = $request->validated();
        $actionKey = (string) $validated['action'];

        $action = $this->registry->find($scope, $actionKey);
        if ($action === null) {
            return BaseResponse::error(
                "Chưa đăng ký thao tác hàng loạt '{$actionKey}' cho phân vùng '{$scope}'.",
                404,
            );
        }

        if ($action->mode() !== BulkActionContract::MODE_SERVER) {
            return BaseResponse::error(
                "Thao tác '{$actionKey}' chỉ hỗ trợ thực thi ở phía giao diện.",
                422,
            );
        }

        $permission = $action->requiredPermission();
        if ($permission !== null && ! Gate::forUser($user)->allows($permission)) {
            return BaseResponse::error('Bạn không có quyền thực hiện thao tác hàng loạt này.', 403);
        }

        /** @var list<int> $ids */
        $ids = array_values(array_map('intval', $validated['ids']));
        /** @var array<string, mixed> $payload */
        $payload = $validated['payload'] ?? [];

        $result = $action->execute($ids, $user, $payload);

        return BaseResponse::success($result->toArray($action->key()), $result->message);
    }
}
