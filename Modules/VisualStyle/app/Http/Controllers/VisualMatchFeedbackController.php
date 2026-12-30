<?php

namespace Modules\VisualStyle\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\VisualStyle\Http\Requests\SubmitVisualMatchFeedbackRequest;
use Modules\VisualStyle\Models\VisualMatch;
use Modules\VisualStyle\Services\Feedback\VisualMatchFeedbackService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller REST API cho Vòng phản hồi vận hành trên
 * `visual_matches` (Giai đoạn 3 — Task 3.3).
 * =====================================================================
 *
 * - GET  /visual-matches                  : danh sách lịch sử đề xuất & phản hồi.
 * - GET  /visual-matches/metrics          : thống kê tỷ lệ từ chối Style & phân bố 5 lý do.
 * - POST /visual-matches/{match}/feedback : gửi phản hồi nhân viên &/hoặc chốt Style cuối.
 * =====================================================================
 */
class VisualMatchFeedbackController extends Controller
{
    /** CHỨC NĂNG: Nhận các dịch vụ phụ thuộc qua DI. */
    public function __construct(
        protected readonly VisualMatchFeedbackService $feedbackService,
    ) {}

    /** CHỨC NĂNG: Liệt kê lịch sử tìm kiếm Style & phản hồi nhân viên. */
    public function index(Request $request): JsonResponse
    {
        $data = $this->feedbackService->listMatches($request->only([
            'case_id',
            'decision',
            'feedback_reason',
            'style_id',
            'only_style_rejections',
            'limit',
        ]));

        return BaseResponse::success($data);
    }

    /** CHỨC NĂNG: Tổng hợp KPI phản hồi vận hành (tách riêng `wrong_style` với các lỗi khác). */
    public function metrics(Request $request): JsonResponse
    {
        return BaseResponse::success([
            'metrics'        => $this->feedbackService->summarizeMetrics($request->only(['design_type', 'days'])),
            'reason_options' => $this->feedbackService->reasonOptions(),
        ]);
    }

    /** CHỨC NĂNG: Ghi nhận phản hồi nhân viên cho 1 bản ghi `visual_matches`. */
    public function storeFeedback(SubmitVisualMatchFeedbackRequest $request, VisualMatch $visualMatch): JsonResponse
    {
        $userId = is_numeric($request->user()?->id) ? (int) $request->user()->id : null;
        $updated = $this->feedbackService->submitFeedback($visualMatch, $request->validated(), $userId);

        return BaseResponse::success(
            $this->feedbackService->formatMatch($updated),
            'Đã lưu phản hồi vận hành cho lượt tìm Style (không làm thay đổi Style gốc trong kho)',
        );
    }
}
