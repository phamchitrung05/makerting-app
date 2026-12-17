<?php

namespace Modules\Shipping\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Shipping\Http\Requests\StoreShippingDriverRequest;
use Modules\Shipping\Http\Requests\UpdateShippingDriverRequest;
use Modules\Shipping\Http\Resources\ShippingDriverResource;
use Modules\Shipping\Models\ShippingDriver;
use Modules\Shipping\Services\ShippingDirectoryService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller HTTP CRUD & thêm nhanh Tài xế / Nhà xe.
 * =====================================================================
 *
 * Prefix `/api/v1/admin/shipping/drivers`:
 * - index() / show() / store() / update() / destroy().
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP Request / FormRequest đã validate và `ShippingDriver`.
 * - OUTPUT: JsonResponse chuẩn `BaseResponse` kèm `ShippingDriverResource`.
 * =====================================================================
 */
class ShippingDriverController extends Controller
{
    public function __construct(
        private readonly ShippingDirectoryService $directoryService,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Danh sách tài xế / nhà xe có tìm theo tên, SĐT, biển số & lọc phương thức.
     * =====================================================================
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min($request->integer('itemsPerPage', 50), 200));
        $paginator = $this->directoryService->paginateDrivers([
            'q'                  => $request->query('q'),
            'search'             => $request->query('search'),
            'shipping_method_id' => $request->query('shipping_method_id'),
            'is_active'          => $request->query('is_active'),
        ], $perPage);

        return BaseResponse::success([
            'items'       => ShippingDriverResource::collection($paginator->getCollection())->resolve($request),
            'itemsLength' => $paginator->total(),
        ], 'Lấy danh sách tài xế thành công', [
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
     * CHỨC NĂNG: Xem chi tiết một hồ sơ tài xế / nhà xe.
     * =====================================================================
     */
    public function show(Request $request, ShippingDriver $shippingDriver): JsonResponse
    {
        $shippingDriver->load('shippingMethod:id,code,name,group_type');

        return BaseResponse::success(
            (new ShippingDriverResource($shippingDriver))->resolve($request),
            'Lấy chi tiết tài xế thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo mới hồ sơ tài xế / nhà xe (hỗ trợ thêm nhanh từ Order).
     * =====================================================================
     */
    public function store(StoreShippingDriverRequest $request): JsonResponse
    {
        $created = $this->directoryService->createDriver(
            $request->validated(),
            $request->user()?->id,
        );

        return BaseResponse::created(
            (new ShippingDriverResource($created))->resolve($request),
            'Thêm tài xế / nhà xe thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cập nhật hồ sơ tài xế / nhà xe.
     * =====================================================================
     */
    public function update(UpdateShippingDriverRequest $request, ShippingDriver $shippingDriver): JsonResponse
    {
        $updated = $this->directoryService->updateDriver(
            $shippingDriver,
            $request->validated(),
            $request->user()?->id,
        );

        return BaseResponse::success(
            (new ShippingDriverResource($updated))->resolve($request),
            'Cập nhật thông tin tài xế thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa mềm hồ sơ tài xế / nhà xe.
     * =====================================================================
     */
    public function destroy(Request $request, ShippingDriver $shippingDriver): JsonResponse
    {
        $this->directoryService->deleteDriver($shippingDriver, $request->user()?->id);

        return BaseResponse::success(null, 'Đã xóa tài xế thành công');
    }
}
