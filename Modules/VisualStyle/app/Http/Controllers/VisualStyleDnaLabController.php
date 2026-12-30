<?php

namespace Modules\VisualStyle\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\VisualStyle\Http\Requests\RunDnaLabRequest;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Services\VisualStyleLabService;
use Symfony\Component\HttpFoundation\Response;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller điều phối Phòng thử DNA (`VisualStyle` Tab 2).
 * =====================================================================
 *
 * Cung cấp 2 endpoint bất đồng bộ qua `AiAgentStudio`:
 * - POST /v1/admin/visual-style/styles/{visual_style}/dna-lab -> 202 Accepted
 * - GET  /v1/admin/visual-style/styles/dna-lab/{taskRun}       -> 200 OK | 404
 * =====================================================================
 */
class VisualStyleDnaLabController extends Controller
{
    /** CHỨC NĂNG: Nhận các dịch vụ phụ thuộc qua DI. */
    public function __construct(
        protected readonly VisualStyleLabService $labService,
    ) {}

    /**
     * =====================================================================
     * POST /api/v1/admin/visual-style/styles/{visual_style}/dna-lab
     * =====================================================================
     * CHỨC NĂNG: Tiếp nhận kịch bản thử DNA, đẩy job Agent `visual_style.art_director`.
     * INPUT: RunDnaLabRequest $request, VisualStyle $visualStyle.
     * OUTPUT: JsonResponse 202 BaseResponse::accepted.
     * =====================================================================
     */
    public function store(RunDnaLabRequest $request, VisualStyle $visualStyle): JsonResponse
    {
        $userId = $request->user()?->id;

        try {
            $result = $this->labService->dispatch(
                style: $visualStyle,
                payload: $request->validated(),
                userId: is_numeric($userId) ? (int) $userId : null,
            );
        } catch (AiGatewayException $e) {
            return BaseResponse::error(
                $e->getMessage(),
                Response::HTTP_UNPROCESSABLE_ENTITY,
                [],
                ['error_code' => $e->errorCode()]
            );
        }

        return BaseResponse::accepted($result, 'Đã gửi yêu cầu thử nghiệm DNA tới AI Agent');
    }

    /**
     * =====================================================================
     * GET /api/v1/admin/visual-style/styles/dna-lab/{taskRun}
     * =====================================================================
     * CHỨC NĂNG: Poll trạng thái & ảnh kết quả của phiên chạy Phòng thử DNA.
     * INPUT: string $taskRun (UUID SystemTaskRun).
     * OUTPUT: JsonResponse 200 BaseResponse::success hoặc 404.
     * =====================================================================
     */
    public function show(string $taskRun): JsonResponse
    {
        $status = $this->labService->status($taskRun);
        if ($status === null) {
            return BaseResponse::error(
                'Không tìm thấy phiên chạy Phòng thử DNA.',
                Response::HTTP_NOT_FOUND
            );
        }

        return BaseResponse::success($status, 'Lấy trạng thái Phòng thử DNA thành công');
    }
}
