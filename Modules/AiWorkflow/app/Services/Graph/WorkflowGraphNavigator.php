<?php

namespace Modules\AiWorkflow\Services\Graph;

use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Services\AiWorkflowVersionService;
use Modules\Core\Contracts\WorkflowNodeRegistryContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ nạp snapshot đồ thị và điều hướng node/handle
 * (`WorkflowGraphNavigator`), tách khỏi `WorkflowGraphRunner` để giữ mỗi
 * Service `< 450` dòng theo `BACKEND_FOLDER_NAMING_STANDARD.md`.
 * =====================================================================
 */
class WorkflowGraphNavigator
{
    public function __construct(
        private readonly WorkflowNodeRegistryContract $nodeRegistry,
        private readonly AiWorkflowVersionService $versionService,
    ) {}

    /**
     * Đọc `graph_json` từ snapshot `ai_workflow_versions` mà phiên chạy đang ghim (fallback bản hiện tại).
     *
     * @return array<string, mixed>
     */
    public function resolveGraph(AiWorkflowRun $run, ?AiWorkflow $workflow): array
    {
        if ($run->workflow_version > 0) {
            $ver = $this->versionService->findVersion((int) $run->workflow_id, (int) $run->workflow_version);
            if ($ver !== null && is_array($ver->graph_json)) {
                return $ver->graph_json;
            }
        }

        return is_array($workflow?->graph_json) ? $workflow->graph_json : [];
    }

    /**
     * Đọc `settings_json` từ snapshot `ai_workflow_versions` mà phiên chạy đang ghim.
     *
     * @return array<string, mixed>
     */
    public function resolveSettings(AiWorkflowRun $run, ?AiWorkflow $workflow): array
    {
        if ($run->workflow_version > 0) {
            $ver = $this->versionService->findVersion((int) $run->workflow_id, (int) $run->workflow_version);
            if ($ver !== null && is_array($ver->settings_json)) {
                return $ver->settings_json;
            }
        }

        return is_array($workflow?->settings_json) ? $workflow->settings_json : [];
    }

    /**
     * Lập chỉ mục danh sách `nodes` và danh sách kề `outgoing` từ `graph_json`.
     *
     * @param  array<string, mixed>  $graph
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, list<array{target: string, handle: ?string}>>}
     */
    public function indexGraph(array $graph): array
    {
        $nodeMap = [];
        foreach (is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [] as $node) {
            if (is_array($node) && isset($node['id']) && trim((string) $node['id']) !== '') {
                $nodeMap[trim((string) $node['id'])] = $node;
            }
        }

        $outgoing = [];
        foreach (is_array($graph['edges'] ?? null) ? $graph['edges'] : [] as $edge) {
            if (! is_array($edge)) {
                continue;
            }
            $src = trim((string) ($edge['source'] ?? ''));
            $tgt = trim((string) ($edge['target'] ?? ''));
            if ($src !== '' && $tgt !== '' && isset($nodeMap[$src], $nodeMap[$tgt])) {
                $handle = isset($edge['sourceHandle']) && $edge['sourceHandle'] !== ''
                    ? (string) $edge['sourceHandle']
                    : null;
                $outgoing[$src][] = ['target' => $tgt, 'handle' => $handle];
            }
        }

        return [$nodeMap, $outgoing];
    }

    /**
     * Xác định node bắt đầu lượt tick (resume tại `current_node_id`, ép sang `force_edge_handle` hoặc vào `trigger`).
     *
     * @param  array<string, array<string, mixed>>  $nodeMap
     * @param  array<string, list<array{target: string, handle: ?string}>>  $outgoing
     */
    public function resolveEntryNodeId(
        AiWorkflowRun $run,
        array $nodeMap,
        array $outgoing,
        WorkflowDispatchInputDto $input,
        bool &$isResumingFirstStep,
    ): ?string {
        if ($run->current_node_id !== null && isset($nodeMap[$run->current_node_id])) {
            $forcedHandle = isset($input->payload['force_edge_handle']) ? trim((string) $input->payload['force_edge_handle']) : '';
            if ($forcedHandle !== '') {
                [$target] = $this->resolveNextTarget($outgoing[$run->current_node_id] ?? [], $forcedHandle);

                return $target;
            }

            $isResumingFirstStep = true;

            return $run->current_node_id;
        }

        foreach ($nodeMap as $id => $node) {
            $nodeType = (string) ($node['type'] ?? '');
            if ($nodeType !== '' && $this->nodeRegistry->isTriggerType($nodeType)) {
                return $id;
            }
        }

        return null;
    }

    /**
     * @param  list<array{target: string, handle: ?string}>  $edges
     * @return list<string>
     */
    public function extractWiredHandles(array $edges): array
    {
        $handles = [];
        foreach ($edges as $edge) {
            if ($edge['handle'] !== null) {
                $handles[] = $edge['handle'];
            }
        }

        return array_values(array_unique($handles));
    }

    /**
     * @param  list<array{target: string, handle: ?string}>  $edges
     * @return array{0: ?string, 1: ?string}
     */
    public function resolveNextTarget(array $edges, string $desiredHandle): array
    {
        foreach ($edges as $edge) {
            if ($edge['handle'] === $desiredHandle) {
                return [$edge['target'], $desiredHandle];
            }
        }

        if (count($edges) === 1 && $edges[0]['handle'] === null) {
            return [$edges[0]['target'], $desiredHandle];
        }

        return [null, null];
    }
}
