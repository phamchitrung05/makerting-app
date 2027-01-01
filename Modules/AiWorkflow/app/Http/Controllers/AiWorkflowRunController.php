<?php

namespace Modules\AiWorkflow\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\AiWorkflow\Http\Requests\SimulateAiWorkflowRequest;
use Modules\AiWorkflow\Http\Resources\AiWorkflowRunResource;
use Modules\AiWorkflow\Http\Resources\AiWorkflowRunStepResource;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Services\AiWorkflowRunService;
use Modules\Core\Http\Responses\BaseResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller điều phối HTTP mỏng (`< 350` dòng) cho
 * Phiên chạy (`AiWorkflowRun`), Sandbox giả lập, Tua nhanh Timeout và
 * Duyệt / Hủy / Chuyển nhân viên — ủy quyền cho `AiWorkflowRunService`.
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(), index(), show(): nhận service và đọc phiên chạy.
 * - simulate(), simulateTimeout(), approve(), cancel(), escalate(): điều phối thao tác trên phiên.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): HTTP và model → JSON BaseResponse hoặc lỗi kiểm định.
 * =====================================================================
 */
class AiWorkflowRunController extends Controller
{
    /** INPUT: Dịch vụ phiên chạy. OUTPUT: Controller điều phối HTTP. */
    public function __construct(
        private readonly AiWorkflowRunService $runService,
    ) {}

    /** INPUT: Workflow và query; status chỉ nhận chuỗi. OUTPUT: JSON phân trang và tóm tắt phiên chạy. */
    public function index(Request $request, AiWorkflow $workflow): JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->integer('itemsPerPage', 20)));
        $page = max(1, (int) $request->integer('page', 1));

        $paginator = $this->runService->paginateForWorkflow($workflow, [
            'status'           => is_string($request->query('status')) ? $request->query('status') : null,
            'correlation_type' => $request->query('correlation_type'),
            'is_sandbox'       => $request->query('is_sandbox'),
            'is_shadow'        => $request->query('is_shadow'),
            'run_mode'         => $request->query('run_mode'),
        ], $perPage, $page);

        return BaseResponse::success([
            'items'       => AiWorkflowRunResource::collection($paginator->items())->resolve($request),
            'itemsLength' => $paginator->total(),
            'summary'     => $this->runService->summaryForWorkflow((int) $workflow->id),
        ], 'Lấy danh sách phiên chạy Workflow thành công');
    }

    /** INPUT: Workflow và phiên chạy. OUTPUT: JSON chi tiết/bước hoặc lỗi 404 nếu sai workflow. */
    public function show(Request $request, AiWorkflow $workflow, AiWorkflowRun $run): JsonResponse
    {
        if ((int) $run->workflow_id !== (int) $workflow->id) {
            return BaseResponse::error('Phiên chạy không thuộc quy trình này.', Response::HTTP_NOT_FOUND);
        }

        $run->load('steps');

        return BaseResponse::success(
            (new AiWorkflowRunResource($run))->resolve($request),
            'Lấy chi tiết phiên chạy thành công',
        );
    }

    /** INPUT: Request mô phỏng hợp lệ và workflow. OUTPUT: JSON kết quả; SIDE EFFECT: service chạy lượt sandbox. */
    public function simulate(SimulateAiWorkflowRequest $request, AiWorkflow $workflow): JsonResponse
    {
        try {
            $bundle = $this->runService->simulateTurn(
                $workflow,
                $request->validated(),
                $request->user()?->id ? (int) $request->user()->id : null,
            );
        } catch (InvalidArgumentException $e) {
            $msg = $e->getMessage();
            if (str_starts_with($msg, 'not_found:')) {
                return BaseResponse::error(substr($msg, 10), Response::HTTP_NOT_FOUND);
            }

            return BaseResponse::error($msg, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return BaseResponse::success([
            'run'       => (new AiWorkflowRunResource($bundle['run']))->resolve($request),
            'result'    => $bundle['result'],
            'new_steps' => AiWorkflowRunStepResource::collection($bundle['new_steps'])->resolve($request),
        ], 'Chạy thử Sandbox thành công');
    }

    /** INPUT: Workflow và phiên chạy. OUTPUT: JSON kết quả; SIDE EFFECT: thực thi nhánh timeout sandbox. */
    public function simulateTimeout(Request $request, AiWorkflow $workflow, AiWorkflowRun $run): JsonResponse
    {
        if ((int) $run->workflow_id !== (int) $workflow->id) {
            return BaseResponse::error('Phiên chạy không thuộc quy trình này.', Response::HTTP_NOT_FOUND);
        }

        try {
            $bundle = $this->runService->simulateTimeout(
                $run,
                $request->user()?->id ? (int) $request->user()->id : null,
            );
        } catch (InvalidArgumentException $e) {
            return BaseResponse::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return BaseResponse::success([
            'run'       => (new AiWorkflowRunResource($bundle['run']))->resolve($request),
            'result'    => $bundle['result'],
            'new_steps' => AiWorkflowRunStepResource::collection($bundle['new_steps'])->resolve($request),
        ], 'Đã tua nhanh Timeout và thực thi nhánh nhắc khách');
    }

    /** INPUT: Phiên chạy và quyết định duyệt. OUTPUT: JSON kết quả; SIDE EFFECT: service tiếp tục phiên chờ duyệt. */
    public function approve(Request $request, AiWorkflow $workflow, AiWorkflowRun $run): JsonResponse
    {
        if ((int) $run->workflow_id !== (int) $workflow->id) {
            return BaseResponse::error('Phiên chạy không thuộc quy trình này.', Response::HTTP_NOT_FOUND);
        }

        $decision = strtolower(trim((string) $request->input('decision', '')));

        try {
            $bundle = $this->runService->approveRun(
                $run,
                $decision,
                $request->string('note')->toString() ?: null,
                $request->user()?->id ? (int) $request->user()->id : null,
            );
        } catch (InvalidArgumentException $e) {
            return BaseResponse::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return BaseResponse::success([
            'run'       => (new AiWorkflowRunResource($bundle['run']))->resolve($request),
            'result'    => $bundle['result'],
            'new_steps' => AiWorkflowRunStepResource::collection($bundle['new_steps'])->resolve($request),
        ], $decision === 'approved' ? 'Đã duyệt bước quy trình' : 'Đã từ chối bước quy trình');
    }

    /** INPUT: Phiên chạy và reason chuỗi/null tối đa 500 ký tự. OUTPUT: JSON hoặc 422; SIDE EFFECT: hủy phiên hợp lệ. */
    public function cancel(Request $request, AiWorkflow $workflow, AiWorkflowRun $run): JsonResponse
    {
        if ((int) $run->workflow_id !== (int) $workflow->id) {
            return BaseResponse::error('Phiên chạy không thuộc quy trình này.', Response::HTTP_NOT_FOUND);
        }

        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        try {
            $updated = $this->runService->cancelRun($run, $validated['reason'] ?? null);
        } catch (InvalidArgumentException $e) {
            return BaseResponse::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return BaseResponse::success(
            (new AiWorkflowRunResource($updated))->resolve($request),
            'Đã hủy phiên chạy Workflow',
        );
    }

    /** INPUT: Phiên chạy và reason chuỗi/null tối đa 500 ký tự. OUTPUT: JSON hoặc 422; SIDE EFFECT: chuyển nhân viên. */
    public function escalate(Request $request, AiWorkflow $workflow, AiWorkflowRun $run): JsonResponse
    {
        if ((int) $run->workflow_id !== (int) $workflow->id) {
            return BaseResponse::error('Phiên chạy không thuộc quy trình này.', Response::HTTP_NOT_FOUND);
        }

        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        try {
            $updated = $this->runService->escalateRun($run, $validated['reason'] ?? null);
        } catch (InvalidArgumentException $e) {
            return BaseResponse::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return BaseResponse::success(
            (new AiWorkflowRunResource($updated))->resolve($request),
            'Đã chuyển phiên chạy sang nhân viên xử lý',
        );
    }
}
