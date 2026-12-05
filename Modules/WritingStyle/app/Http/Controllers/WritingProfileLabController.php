<?php

namespace Modules\WritingStyle\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\WritingStyle\Http\Requests\RunWritingLabRequest;
use Modules\WritingStyle\Models\WritingProfile;
use Modules\WritingStyle\Services\WritingStyleLabService;
use Symfony\Component\HttpFoundation\Response;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller điều phối Phòng thử Văn phong (`WritingStyle`).
 * =====================================================================
 *
 * Cung cấp 2 endpoint bất đồng bộ qua `AiAgentStudio`:
 * - POST /api/v1/admin/writing-style/profiles/{profile}/dna-lab -> 202 Accepted
 * - GET  /api/v1/admin/writing-style/profiles/dna-lab/{taskRun}  -> 200 OK | 404
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : RunWritingLabRequest + WritingProfile hoặc UUID taskRun.
 * - OUTPUT: 202 BaseResponse::accepted hoặc 200 BaseResponse::success / 404.
 * =====================================================================
 */
class WritingProfileLabController extends Controller
{
    public function __construct(
        protected readonly WritingStyleLabService $labService,
    ) {}

    /**
     * =====================================================================
     * POST /api/v1/admin/writing-style/profiles/{profile}/dna-lab
     * =====================================================================
     * CHỨC NĂNG: Tiếp nhận Brief viết thử, đẩy job Agent `writing_style.writer`.
     * INPUT: RunWritingLabRequest $request, WritingProfile $profile.
     * OUTPUT: JsonResponse 202 BaseResponse::accepted.
     * =====================================================================
     */
    public function store(RunWritingLabRequest $request, WritingProfile $profile): JsonResponse
    {
        $userId = $request->user()?->id;

        try {
            $result = $this->labService->dispatch(
                profile: $profile,
                payload: $request->validated(),
                userId:  is_numeric($userId) ? (int) $userId : null,
            );
        } catch (AiGatewayException $e) {
            return BaseResponse::error(
                $e->getMessage(),
                Response::HTTP_UNPROCESSABLE_ENTITY,
                [],
                ['error_code' => $e->errorCode()],
            );
        }

        return BaseResponse::accepted($result, 'Đã gửi yêu cầu viết thử văn phong tới AI Agent');
    }

    /**
     * =====================================================================
     * GET /api/v1/admin/writing-style/profiles/dna-lab/{taskRun}
     * =====================================================================
     * CHỨC NĂNG: Poll trạng thái, bài viết thử & trace gọi tool của Phòng thử Văn phong.
     * INPUT: string $taskRun (UUID SystemTaskRun).
     * OUTPUT: JsonResponse 200 BaseResponse::success hoặc 404.
     * =====================================================================
     */
    public function show(string $taskRun): JsonResponse
    {
        $status = $this->labService->status($taskRun);
        if ($status === null) {
            return BaseResponse::error(
                'Không tìm thấy phiên chạy Phòng thử Văn phong.',
                Response::HTTP_NOT_FOUND,
            );
        }

        return BaseResponse::success($status, 'Lấy trạng thái Phòng thử Văn phong thành công');
    }
}
