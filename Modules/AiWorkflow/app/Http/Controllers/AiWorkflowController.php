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
use Modules\Core\Http\Responses\BaseResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller quản trị CRUD, kiểm định đồ thị, nhân bản,
 * xuất bản (`publish`) và lưu trữ (`archive`) quy trình `AiWorkflow`.
 * =====================================================================
 */
class AiWorkflowController extends Controller
{
    private const SORTABLE_COLUMNS = ['id', 'name', 'code', 'module_scope', 'trigger_type', 'status', 'published_version', 'updated_at', 'created_at'];

    public function __construct(
        private readonly AiWorkflowService $workflowService,
        private readonly WorkflowGraphValidator $graphValidator,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->integer('itemsPerPage', 15)));
        $page = max(1, (int) $request->integer('page', 1));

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
            ->search($request->query('search'));

        if ($scope = trim((string) $request->query('module_scope', ''))) {
            $query->where('module_scope', $scope);
        }
        if ($trigger = trim((string) $request->query('trigger_type', ''))) {
            $query->where('trigger_type', $trigger);
        }
        if ($status = trim((string) $request->query('status', ''))) {
            $query->where('status', $status);
        }
        if ($request->query('is_active') !== null && $request->query('is_active') !== '') {
            $query->where('is_active', filter_var($request->query('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        $requestedSort = (string) $request->query('sortBy', 'updated_at');
        $sortColumn = in_array($requestedSort, self::SORTABLE_COLUMNS, true) ? $requestedSort : 'updated_at';
        $sortDir = filter_var($request->query('sortDesc', true), FILTER_VALIDATE_BOOLEAN) ? 'desc' : 'asc';

        $paginator = $query->orderBy($sortColumn, $sortDir)->paginate($perPage, ['*'], 'page', $page);

        return BaseResponse::success([
            'items'         => AiWorkflowResource::collection($paginator->items())->resolve($request),
            'itemsLength'   => $paginator->total(),
            'status_counts' => $this->workflowService->statusCounts(),
        ], 'Lấy danh sách quy trình Workflow thành công');
    }

    public function store(StoreAiWorkflowRequest $request): JsonResponse
    {
        $workflow = $this->workflowService->create($request->validated(), $request->user()?->id);

        return BaseResponse::created(
            (new AiWorkflowResource($workflow))->resolve($request),
            'Tạo quy trình Workflow thành công',
        );
    }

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

        return BaseResponse::success(
            (new AiWorkflowResource($workflow))->resolve($request),
            'Lấy chi tiết quy trình Workflow thành công',
        );
    }

    public function update(UpdateAiWorkflowRequest $request, AiWorkflow $workflow): JsonResponse
    {
        $updated = $this->workflowService->update($workflow, $request->validated(), $request->user()?->id);

        return BaseResponse::success(
            (new AiWorkflowResource($updated))->resolve($request),
            'Cập nhật quy trình Workflow thành công',
        );
    }

    public function destroy(AiWorkflow $workflow): JsonResponse
    {
        $this->workflowService->delete($workflow);

        return BaseResponse::noContent();
    }

    public function duplicate(Request $request, AiWorkflow $workflow): JsonResponse
    {
        $copy = $this->workflowService->duplicate($workflow, $request->user()?->id);

        return BaseResponse::created(
            (new AiWorkflowResource($copy))->resolve($request),
            'Nhân bản quy trình Workflow thành công',
        );
    }

    public function archive(Request $request, AiWorkflow $workflow): JsonResponse
    {
        $archived = $this->workflowService->archive($workflow, $request->user()?->id);

        return BaseResponse::success(
            (new AiWorkflowResource($archived))->resolve($request),
            'Đã lưu trữ quy trình Workflow',
        );
    }

    public function validateGraph(Request $request): JsonResponse
    {
        $graph = $request->input('graph_json');
        $errors = $this->graphValidator->validateForPublish(is_array($graph) ? $graph : null);

        return BaseResponse::success([
            'valid'  => $errors === [],
            'errors' => $errors,
        ], $errors === [] ? 'Sơ đồ hợp lệ' : 'Sơ đồ còn lỗi cần khắc phục');
    }

    public function publish(Request $request, AiWorkflow $workflow): JsonResponse
    {
        $graphErrors = $this->graphValidator->validateForPublish($workflow->graph_json);
        if ($graphErrors !== []) {
            $messages = array_map(
                static fn (array $e): string => ($e['node_id'] !== null ? "[{$e['node_id']}] " : '') . $e['message'],
                $graphErrors,
            );

            return BaseResponse::error(
                'Sơ đồ quy trình chưa hợp lệ để xuất bản.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                [
                    'graph_json'        => $messages,
                    'validation_errors' => $graphErrors,
                ],
            );
        }

        $changeNote = $request->string('change_note')->toString() ?: null;
        $version = $this->workflowService->publish($workflow, $request->user()?->id, $changeNote);

        return BaseResponse::success([
            'workflow' => (new AiWorkflowResource($workflow->fresh()))->resolve($request),
            'version'  => (new AiWorkflowVersionResource($version))->resolve($request),
        ], "Đã xuất bản phiên bản v{$version->version}");
    }
}
