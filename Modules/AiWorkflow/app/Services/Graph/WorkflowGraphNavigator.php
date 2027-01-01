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
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(), resolveGraph(), resolveSettings(): lấy snapshot của phiên chạy.
 * - indexGraph(), resolveEntryNodeId(): lập chỉ mục và chọn node bắt đầu/tiếp tục.
 * - extractWiredHandles(), resolveNextTarget(): đọc cổng nối và tìm node đích.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): phiên chạy/snapshot → đồ thị, cấu hình và node đích.
 * =====================================================================
 */
class WorkflowGraphNavigator
{
    /** INPUT: Registry node và dịch vụ phiên bản. OUTPUT: Bộ điều hướng sẵn sàng sử dụng. */
    public function __construct(
        private readonly WorkflowNodeRegistryContract $nodeRegistry,
        private readonly AiWorkflowVersionService $versionService,
    ) {}

    /**
     * Đọc `graph_json` từ snapshot `ai_workflow_versions` mà phiên chạy đang ghim (fallback bản hiện tại).
     * INPUT: Phiên chạy và workflow. OUTPUT: Graph snapshot hoặc graph hiện tại.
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
     * INPUT: Phiên chạy và workflow. OUTPUT: Cấu hình snapshot hoặc cấu hình hiện tại.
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
     * Lập chỉ mục nodes/outgoing và chuẩn hóa node.type trước khi Runner gọi registry.
     * INPUT: Graph. OUTPUT: Node map và danh sách cạnh đi ra.
     *
     * @param  array<string, mixed>  $graph
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, list<array{target: string, handle: ?string}>>}
     */
    public function indexGraph(array $graph): array
    {
        $nodeMap = [];
        foreach (is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [] as $node) {
            if (is_array($node) && isset($node['id']) && trim((string) $node['id']) !== '') {
                $node['type'] = trim((string) ($node['type'] ?? ''));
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
     * Node đang chạy bị xóa thì trả null, tuyệt đối không chạy lại từ Trigger.
     * INPUT: Phiên chạy, chỉ mục graph, sự kiện và cờ resume. OUTPUT: ID đích hoặc null; cập nhật cờ resume.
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
        if ($run->current_node_id !== null && trim($run->current_node_id) !== '') {
            if (! isset($nodeMap[$run->current_node_id])) {
                return null;
            }
            $forcedHandle = isset($input->payload['force_edge_handle']) ? trim((string) $input->payload['force_edge_handle']) : '';
            if ($forcedHandle !== '') {
                [$target] = $this->resolveNextTarget($outgoing[$run->current_node_id] ?? [], $forcedHandle);

                return $target;
            }

            $isResumingFirstStep = true;

            return $run->current_node_id;
        }

        foreach ($nodeMap as $id => $node) {
            $nodeType = trim((string) ($node['type'] ?? ''));
            if ($nodeType !== '' && $this->nodeRegistry->isTriggerType($nodeType)) {
                return $id;
            }
        }

        return null;
    }

    /**
     * INPUT: Các cạnh đi ra. OUTPUT: Danh sách cổng đã nối, không trùng.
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
     * INPUT: Các cạnh và cổng mong muốn. OUTPUT: Cặp node đích/cổng hoặc null.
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
