<?php

namespace Modules\AiWorkflow\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Http\Requests\StoreAiWorkflowRequest;
use Modules\AiWorkflow\Http\Requests\UpdateAiWorkflowRequest;
use Modules\AiWorkflow\Http\Resources\AiWorkflowResource;
use Modules\AiWorkflow\Http\Resources\AiWorkflowVersionResource;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Services\AiWorkflowService;
use Modules\AiWorkflow\Services\Graph\WorkflowGraphValidator;
use Modules\AiWorkflow\Services\Schedule\WorkflowScheduleReader;
use Modules\AiWorkflow\Tables\AiWorkflowTableSchemaProvider;
use Modules\Core\Http\Responses\BaseResponse;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller quản trị CRUD, kiểm định đồ thị, nhân bản,
 * xuất bản (`publish`) và lưu trữ (`archive`) quy trình `AiWorkflow`.
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(), index(), store(), show(), update(), destroy(): CRUD quy trình.
 * - duplicate(), archive(), validateGraph(), publish(): nhân bản, lưu trữ, kiểm định, xuất bản.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): HTTP và model → JSON BaseResponse hoặc lỗi kiểm định.
 * =====================================================================
 */
class AiWorkflowController extends Controller
{
    private const SORTABLE_COLUMNS = ['id', 'name', 'code', 'module_scope', 'trigger_type', 'status', 'published_version', 'waiting_runs_count', 'is_active', 'updated_at', 'created_at'];

    /** INPUT: Dịch vụ workflow, validator và lịch. OUTPUT: Controller điều phối HTTP. */
    public function __construct(
        private readonly AiWorkflowService $workflowService,
        private readonly WorkflowGraphValidator $graphValidator,
        private readonly WorkflowScheduleReader $scheduleReader,
    ) {}

    /** INPUT: Query lọc/phân trang; search chỉ nhận chuỗi. OUTPUT: JSON danh sách và thống kê. */
    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->integer('itemsPerPage', 15)));
        $page = max(1, (int) $request->integer('page', 1));
        $search = is_string($request->query('search')) ? $request->query('search') : null;

        $query = AiWorkflow::query()
            ->withCount([
                'runs',
                'runs as waiting_runs_count' => static function ($q): void {
                    $q->whereIn('status', [
                        WorkflowRunStatus::WaitingInput->value,
                        WorkflowRunStatus::WaitingApproval->value,
                    ])->where('is_sandbox', false);
                },
            ])
            ->search($search);

        (new AiWorkflowTableSchemaProvider())->applyFilters($query, $request);

        $requestedSort = (string) $request->query('sortBy', 'updated_at');
        $sortColumn = in_array($requestedSort, self::SORTABLE_COLUMNS, true) ? $requestedSort : 'updated_at';
        $sortDir = filter_var($request->query('sortDesc', true), FILTER_VALIDATE_BOOLEAN) ? 'desc' : 'asc';

        $paginator = $query->orderBy($sortColumn, $sortDir)->paginate($perPage, ['*'], 'page', $page);
        $this->scheduleReader->attachSummaries($paginator->items());

        return BaseResponse::success([
            'items'         => AiWorkflowResource::collection($paginator->items())->resolve($request),
            'itemsLength'   => $paginator->total(),
            'status_counts' => $this->workflowService->statusCounts(),
        ], 'Lấy danh sách quy trình Workflow thành công');
    }

    /** INPUT: Request hợp lệ. OUTPUT: JSON 201; SIDE EFFECT: tạo workflow. */
    public function store(StoreAiWorkflowRequest $request): JsonResponse
    {
        $workflow = $this->workflowService->create($request->validated(), $request->user()?->id);

        return BaseResponse::created(
            (new AiWorkflowResource($workflow))->resolve($request),
            'Tạo quy trình Workflow thành công',
        );
    }

    /** INPUT: Request và workflow. OUTPUT: JSON chi tiết kèm thống kê/lịch. */
    public function show(Request $request, AiWorkflow $workflow): JsonResponse
    {
        $workflow->loadCount([
            'runs',
            'runs as waiting_runs_count' => static function ($q): void {
                $q->whereIn('status', [
                    WorkflowRunStatus::WaitingInput->value,
                    WorkflowRunStatus::WaitingApproval->value,
                ])->where('is_sandbox', false);
            },
        ]);
        $this->scheduleReader->attachSummaries([$workflow]);

        return BaseResponse::success(
            (new AiWorkflowResource($workflow))->resolve($request),
            'Lấy chi tiết quy trình Workflow thành công',
        );
    }

    /** INPUT: Request hợp lệ và workflow. OUTPUT: JSON bản nháp mới; SIDE EFFECT: ghi DB. */
    public function update(UpdateAiWorkflowRequest $request, AiWorkflow $workflow): JsonResponse
    {
        $updated = $this->workflowService->update($workflow, $request->validated(), $request->user()?->id);

        return BaseResponse::success(
            (new AiWorkflowResource($updated))->resolve($request),
            'Cập nhật quy trình Workflow thành công',
        );
    }

    /** INPUT: Workflow. OUTPUT: HTTP 204 hoặc lỗi kiểm định; SIDE EFFECT: xóa mềm qua service. */
    public function destroy(AiWorkflow $workflow): JsonResponse
    {
        $this->workflowService->delete($workflow);

        return BaseResponse::noContent();
    }

    /** INPUT: Request và workflow gốc. OUTPUT: JSON 201; SIDE EFFECT: tạo bản sao. */
    public function duplicate(Request $request, AiWorkflow $workflow): JsonResponse
    {
        $copy = $this->workflowService->duplicate($workflow, $request->user()?->id);

        return BaseResponse::created(
            (new AiWorkflowResource($copy))->resolve($request),
            'Nhân bản quy trình Workflow thành công',
        );
    }

    /** INPUT: Request và workflow. OUTPUT: JSON đã lưu trữ; SIDE EFFECT: cập nhật trạng thái. */
    public function archive(Request $request, AiWorkflow $workflow): JsonResponse
    {
        $archived = $this->workflowService->archive($workflow, $request->user()?->id);

        return BaseResponse::success(
            (new AiWorkflowResource($archived))->resolve($request),
            'Đã lưu trữ quy trình Workflow',
        );
    }

    /** INPUT: Graph gửi qua HTTP. OUTPUT: JSON kết quả kiểm định, không ghi DB. */
    public function validateGraph(Request $request): JsonResponse
    {
        $graph = $request->input('graph_json');
        $errors = $this->graphValidator->validateForPublish(is_array($graph) ? $graph : null);

        return BaseResponse::success([
            'valid'  => $errors === [],
            'errors' => $errors,
        ], $errors === [] ? 'Sơ đồ hợp lệ' : 'Sơ đồ còn lỗi cần khắc phục');
    }

    /** INPUT: Workflow và change_note tối đa 255 ký tự. OUTPUT: JSON phiên bản; service kiểm định graph một lần và ghi snapshot. */
    public function publish(Request $request, AiWorkflow $workflow): JsonResponse
    {
        $validated = $request->validate(['change_note' => ['nullable', 'string', 'max:255']]);
        $changeNote = $validated['change_note'] ?? null;
        $version = $this->workflowService->publish($workflow, $request->user()?->id, $changeNote);

        return BaseResponse::success([
            'workflow' => (new AiWorkflowResource($workflow->fresh()))->resolve($request),
            'version'  => (new AiWorkflowVersionResource($version))->resolve($request),
        ], "Đã xuất bản phiên bản v{$version->version}");
    }
}
