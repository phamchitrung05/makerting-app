<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Core\Contracts\PythonEngineClientContract;
use Modules\Core\Http\Responses\BaseResponse;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller kiểm tra tình trạng sống của Python Engine
 * dùng chung toàn hệ thống (`GET /api/v1/admin/core/python-engine/health`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): tiêm `PythonEngineClientContract`.
 * - show(): gọi `health()` và trả kết quả qua `BaseResponse::success()`.
 * =====================================================================
 */
class PythonEngineHealthController extends Controller
{
    /**
     * CHỨC NĂNG: Tiêm client Python Engine dùng chung tầng Core.
     * INPUT : PythonEngineClientContract. OUTPUT: void. SIDE EFFECT: không.
     */
    public function __construct(
        private readonly PythonEngineClientContract $pythonEngine,
    ) {}

    /**
     * CHỨC NĂNG: Trả trạng thái kết nối, phiên bản và danh sách feature của Python Engine.
     * INPUT : không (đã qua `auth:sanctum`). OUTPUT: JsonResponse. SIDE EFFECT: HTTP GET `/health`.
     */
    public function show(): JsonResponse
    {
        return BaseResponse::success($this->pythonEngine->health());
    }
}
