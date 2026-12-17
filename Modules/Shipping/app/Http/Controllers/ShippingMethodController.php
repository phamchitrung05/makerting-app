<?php

namespace Modules\Shipping\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Shipping\Http\Requests\UpdateShippingMethodRequest;
use Modules\Shipping\Http\Resources\ShippingMethodResource;
use Modules\Shipping\Models\ShippingMethodConfig;
use Modules\Shipping\Services\ShippingDirectoryService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller HTTP xem & cập nhật cấu hình Phương thức vận chuyển cố định.
 * =====================================================================
 *
 * Prefix `/api/v1/admin/shipping/methods`:
 * - index() / show() / update() (chỉ cấu hình các phương thức nền, không tạo/xóa thêm).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP Request / `UpdateShippingMethodRequest` và `ShippingMethodConfig`.
 * - OUTPUT: JsonResponse chuẩn `BaseResponse` kèm `ShippingMethodResource`.
 * =====================================================================
 */
class ShippingMethodController extends Controller
{
    public function __construct(
        private readonly ShippingDirectoryService $directoryService,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy danh sách phương thức vận chuyển có lọc và phân trang.
     * =====================================================================
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min($request->integer('itemsPerPage', 50), 200));
        $paginator = $this->directoryService->paginateMethods([
            'q'          => $request->query('q'),
            'search'     => $request->query('search'),
            'group_type' => $request->query('group_type'),
            'is_active'  => $request->query('is_active'),
        ], $perPage);

        return BaseResponse::success([
            'items'       => ShippingMethodResource::collection($paginator->getCollection())->resolve($request),
            'itemsLength' => $paginator->total(),
        ], 'Lấy danh sách phương thức vận chuyển thành công', [
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
                'last_page'    => $paginator->lastPage(),
            ],
        ]);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xem chi tiết một phương thức vận chuyển.
     * =====================================================================
     */
    public function show(Request $request, ShippingMethodConfig $shippingMethod): JsonResponse
    {
        return BaseResponse::success(
            (new ShippingMethodResource($shippingMethod))->resolve($request),
            'Lấy chi tiết phương thức vận chuyển thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cập nhật cấu hình phương thức vận chuyển hiện có.
     * =====================================================================
     */
    public function update(UpdateShippingMethodRequest $request, ShippingMethodConfig $shippingMethod): JsonResponse
    {
        $updated = $this->directoryService->updateMethod(
            $shippingMethod,
            $request->validated(),
            $request->user()?->id,
        );

        return BaseResponse::success(
            (new ShippingMethodResource($updated))->resolve($request),
            'Cập nhật phương thức vận chuyển thành công',
        );
    }
}
