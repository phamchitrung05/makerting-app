<?php

namespace Modules\AiAgentStudio\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\Http\Requests\PreviewResourceRequest;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Services\GenericTools\AggregateExecutor;
use Modules\AiAgentStudio\Services\GenericTools\GenericToolResponse;
use Modules\AiAgentStudio\Services\Query\StudioDataQueryExecutor;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\Http\Responses\BaseResponse;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cung cấp API chi tiết và chạy thử chỉ đọc (Preview /
 * Playground) cho các Nguồn dữ liệu (`QueryableEntity`) qua chính
 * `StudioDataQueryExecutor` và `AggregateExecutor`.
 * =====================================================================
 *
 * Bảo mật `G14`:
 * - KHÔNG mở endpoint chạy SQL tùy ý.
 * - Khi mô phỏng theo `agent_id`, luôn áp GIAO quyền của người đang đăng nhập
 *   và `allowed_query_entities` của Agent (không bao giờ leo thang quyền).
 * =====================================================================
 */
class AiResourcePreviewController extends Controller
{
    public function __construct(
        protected QueryableEntityRegistryContract $entityRegistry,
        protected StudioDataQueryExecutor $queryExecutor,
        protected AggregateExecutor $aggregateExecutor,
    ) {}

    /**
     * CHỨC NĂNG: Trả chi tiết schema 1 nguồn dữ liệu theo khóa `key`.
     * ROUTE: GET /api/v1/admin/ai-agent-studio/query-entities/{key}
     */
    public function show(string $key): JsonResponse
    {
        $normalized = strtolower(trim($key));
        $catalog = $this->entityRegistry->describeForCatalog([$normalized]);

        if ($catalog === []) {
            return BaseResponse::error("Không tìm thấy nguồn dữ liệu '{$normalized}'.", 404);
        }

        return BaseResponse::success($catalog[0]);
    }

    /**
     * CHỨC NĂNG: Thực thi chạy thử chỉ đọc (`query` hoặc `aggregate`) đi qua cùng Executor & policy.
     * ROUTE: POST /api/v1/admin/ai-agent-studio/query-entities/{key}/preview
     */
    public function preview(PreviewResourceRequest $request, string $key): JsonResponse
    {
        $resourceKey = strtolower(trim($key));
        $validated = $request->validated();
        $mode = (string) ($validated['mode'] ?? 'query');

        $variables = [
            'preview_mode' => true,
            'trace_id'     => GenericToolResponse::resolveTraceId(null),
        ];

        $simulatedAgent = null;
        if (! empty($validated['agent_id'])) {
            $simulatedAgent = AiAgent::query()->find((int) $validated['agent_id']);
            if ($simulatedAgent === null) {
                return BaseResponse::error('Không tìm thấy Agent mô phỏng.', 404);
            }

            $variables['agent_code'] = (string) $simulatedAgent->code;
            $variables['allow_any_query_entity'] = false;
            $variables['allowed_query_entities'] = $simulatedAgent->allowedQueryEntities();
        } else {
            $variables['allow_any_query_entity'] = true;
            $variables['allowed_query_entities'] = [];
        }

        $context = new AgentExecutionContext(
            userId: (int) $request->user()->id,
            variables: $variables,
        );

        if ($mode === 'aggregate') {
            $result = $this->aggregateExecutor->execute([
                'resource'  => $resourceKey,
                'operation' => $validated['operation'] ?? 'count',
                'field'     => $validated['field'] ?? null,
                'filters'   => $validated['filters'] ?? [],
                'group_by'  => $validated['group_by'] ?? [],
            ], $context);
        } else {
            $args = [
                'entity' => $resourceKey,
                'limit'  => $validated['limit'] ?? 20,
            ];

            foreach (['keyword', 'fields', 'filters', 'filters_json', 'includes', 'sort', 'sorts', 'cursor'] as $param) {
                if (array_key_exists($param, $validated) && $validated[$param] !== null && $validated[$param] !== '') {
                    $args[$param] = $validated[$param];
                }
            }

            $result = $this->queryExecutor->execute($args, $context);
        }

        return BaseResponse::success([
            'mode'            => $mode,
            'resource'        => $resourceKey,
            'simulated_agent' => $simulatedAgent ? [
                'id'   => $simulatedAgent->id,
                'code' => $simulatedAgent->code,
                'name' => $simulatedAgent->name,
            ] : null,
            'result' => $result,
        ]);
    }
}
