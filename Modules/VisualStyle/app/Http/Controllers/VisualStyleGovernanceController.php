<?php

namespace Modules\VisualStyle\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\VisualStyle\Http\Requests\ReviewVisualStyleVariantProposalRequest;
use Modules\VisualStyle\Http\Requests\UpsertVisualStyleAgentPolicyRequest;
use Modules\VisualStyle\Models\VisualStyleVariantProposal;
use Modules\VisualStyle\Services\Governance\VisualStyleAutoSelectPolicyService;
use Modules\VisualStyle\Services\Governance\VisualStyleVariantProposalService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller REST API cho Task 3.4 — Quản trị Công tắc
 * Tự chọn theo từng Agent & Phiếu Đề xuất tách Biến thể Style mới.
 * =====================================================================
 */
class VisualStyleGovernanceController extends Controller
{
    /** CHỨC NĂNG: Nhận các dịch vụ phụ thuộc qua DI. */
    public function __construct(
        protected readonly VisualStyleAutoSelectPolicyService $policyService,
        protected readonly VisualStyleVariantProposalService $proposalService,
    ) {}

    /** CHỨC NĂNG: Liệt kê chính sách tự chọn Style của từng Agent. */
    public function listPolicies(): JsonResponse
    {
        return BaseResponse::success([
            'items' => $this->policyService->listPolicies(),
        ]);
    }

    /** CHỨC NĂNG: Bật/tắt công tắc tự chọn & cấu hình ngưỡng an toàn cho 1 `agent_code`. */
    public function upsertPolicy(UpsertVisualStyleAgentPolicyRequest $request, string $agentCode): JsonResponse
    {
        $userId = is_numeric($request->user()?->id) ? (int) $request->user()->id : null;
        $policy = $this->policyService->upsertPolicy($agentCode, $request->validated(), $userId);

        return BaseResponse::success(
            $this->policyService->formatPolicy($policy),
            'Đã cập nhật chính sách tự chọn Visual Style cho Agent',
        );
    }

    /** CHỨC NĂNG: Liệt kê các phiếu Đề xuất tách Biến thể Style mới. */
    public function listProposals(Request $request): JsonResponse
    {
        $status = $request->query('status');

        return BaseResponse::success([
            'items' => $this->proposalService->listProposals(is_string($status) ? $status : null),
        ]);
    }

    /** CHỨC NĂNG: Quét phản hồi `wrong_style` trên nhiều ca độc lập để sinh đề xuất biến thể. */
    public function scanProposals(Request $request): JsonResponse
    {
        $minCases = max(2, min(20, (int) $request->input('min_distinct_cases', VisualStyleVariantProposalService::DEFAULT_MIN_DISTINCT_CASES)));
        $result = $this->proposalService->scanAndPropose($minCases);

        return BaseResponse::success($result, 'Đã quét bằng chứng phản hồi để đề xuất biến thể Style mới');
    }

    /** CHỨC NĂNG: Duyệt phiếu đề xuất -> tạo mới 1 Visual Style ở trạng thái `draft` (không tự publish). */
    public function approveProposal(ReviewVisualStyleVariantProposalRequest $request, VisualStyleVariantProposal $proposal): JsonResponse
    {
        $userId = is_numeric($request->user()?->id) ? (int) $request->user()->id : null;
        $result = $this->proposalService->approve($proposal, $request->validated(), $userId);

        return BaseResponse::success($result, 'Đã duyệt đề xuất và tạo hồ sơ Visual Style biến thể ở trạng thái Nháp');
    }

    /** CHỨC NĂNG: Từ chối phiếu đề xuất biến thể kèm ghi chú. */
    public function rejectProposal(ReviewVisualStyleVariantProposalRequest $request, VisualStyleVariantProposal $proposal): JsonResponse
    {
        $userId = is_numeric($request->user()?->id) ? (int) $request->user()->id : null;
        $updated = $this->proposalService->reject($proposal, $request->validated()['review_note'] ?? null, $userId);

        return BaseResponse::success($updated, 'Đã từ chối đề xuất biến thể Style');
    }
}
