<?php

namespace Modules\Order\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Order\Services\DebtAlert\OrderDebtAlertService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller trả trạng thái cấu hình và số đơn đến hạn
 * báo nợ cho màn hình cài đặt thông báo đơn hàng.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - status(): trả trạng thái phòng Điều hành và số đơn nợ quá hạn hiện tại.
 * =====================================================================
 */
class OrderDebtAlertController extends Controller
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Tiêm dịch vụ báo nợ đơn hàng.
     * =====================================================================
     * INPUT : OrderDebtAlertService $debtAlertService.
     * OUTPUT: instance OrderDebtAlertController.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function __construct(
        private readonly OrderDebtAlertService $debtAlertService,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả trạng thái phòng Điều hành và số lượng đơn nợ quá hạn chưa báo.
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: JsonResponse chuẩn `BaseResponse` với `room_available`, `room_label`, `due_count`.
     * SIDE EFFECT: Chỉ đọc trạng thái phòng và đếm đơn đến hạn.
     * =====================================================================
     */
    public function status(): JsonResponse
    {
        return BaseResponse::success($this->debtAlertService->status());
    }
}
