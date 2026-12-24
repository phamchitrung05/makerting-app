<?php

namespace Modules\AiWorkflow\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\AiWorkflow\Http\Resources\AiWorkflowResource;
use Modules\AiWorkflow\Http\Resources\AiWorkflowVersionResource;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Services\AiWorkflowVersionService;
use Modules\Core\Http\Responses\BaseResponse;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller quản lý lịch sử phiên bản & rollback `AiWorkflow`.
 * =====================================================================
 */
class AiWorkflowVersionController extends Controller
{
    public function __construct(
        private readonly AiWorkflowVersionService $versionService,
    ) {}

    public function index(Request $request, AiWorkflow $workflow): JsonResponse
    {
        $limit = max(1, min(100, (int) $request->integer('limit', 50)));
        $versions = $this->versionService->listForWorkflow($workflow, $limit);

        return BaseResponse::success([
            'items' => AiWorkflowVersionResource::collection($versions)->resolve($request),
        ], 'Lấy lịch sử phiên bản thành công');
    }

    public function rollback(Request $request, AiWorkflow $workflow, int $version): JsonResponse
    {
        $restored = $this->versionService->rollback($workflow, $version, $request->user()?->id);

        return BaseResponse::success(
            (new AiWorkflowResource($restored))->resolve($request),
            "Đã khôi phục quy trình về phiên bản v{$version}",
        );
    }
}
