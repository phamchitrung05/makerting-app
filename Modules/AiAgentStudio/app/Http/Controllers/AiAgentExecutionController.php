<?php

namespace Modules\AiAgentStudio\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\AiAgentStudio\Http\Resources\AiAgentExecutionResource;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentExecution;
use Modules\Core\Http\Responses\BaseResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tra cứu lịch sử & chi tiết lượt chạy `AiAgentExecution`.
 * =====================================================================
 * - `indexForAgent()` : phân trang danh sách lượt chạy của 1 Agent.
 * - `show()`          : xem chi tiết 1 lượt chạy theo `execution_id`
 *                       hoặc `task_run_id` (tiện cho FE poll từ TaskCenter).
 * =====================================================================
 */
class AiAgentExecutionController extends Controller
{
    /**
     * GET /api/v1/admin/ai-agent-studio/agents/{ai_agent}/executions
     * INPUT: Request (?status, ?itemsPerPage), AiAgent.
     * OUTPUT: BaseResponse::dataTable items=AiAgentExecutionResource.
     */
    public function indexForAgent(Request $request, AiAgent $aiAgent): JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->integer('itemsPerPage', $request->integer('per_page', 15))));
        $status = trim((string) $request->query('status', ''));

        $hasPromptCol = Schema::hasColumn('ai_agent_executions', 'compiled_prompt_json');
        $selectColumns = [
            'id',
            'ai_agent_id',
            'conversation_id',
            'ai_run_id',
            'task_run_id',
            'initiated_by',
            'channel_group_id',
            'status',
            'input_summary',
            'output_text',
            'output_data_json',
            'tool_trace_json',
            'error_code',
            'error_message',
            'started_at',
            'completed_at',
            'created_at',
            'updated_at',
        ];
        if ($hasPromptCol) {
            $selectColumns[] = DB::raw('CASE WHEN compiled_prompt_json IS NOT NULL THEN 1 ELSE 0 END as has_compiled_prompt');
        }

        $query = $aiAgent->executions()
            ->select($selectColumns)
            ->with(['agent', 'usageLog'])
            ->when($status !== '', fn ($q) => $q->where('status', $status))
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $paginator = $query->paginate($perPage)->appends($request->query());

        return BaseResponse::dataTable(
            $paginator->setCollection(
                AiAgentExecutionResource::collection($paginator->getCollection())->collection
            )
        );
    }

    /**
     * GET /api/v1/admin/ai-agent-studio/executions/{identifier}
     * INPUT: string $identifier (`ai_agent_executions.id` hoặc `task_run_id`).
     * OUTPUT: BaseResponse::success AiAgentExecutionResource hoặc 404.
     */
    public function show(string $identifier): JsonResponse
    {
        $execution = AiAgentExecution::query()
            ->with(['agent', 'usageLog'])
            ->where('id', $identifier)
            ->orWhere('task_run_id', $identifier)
            ->first();

        if ($execution === null) {
            return BaseResponse::error(
                'Không tìm thấy lượt thực thi AI Agent.',
                Response::HTTP_NOT_FOUND
            );
        }

        return BaseResponse::success(new AiAgentExecutionResource($execution));
    }
}
