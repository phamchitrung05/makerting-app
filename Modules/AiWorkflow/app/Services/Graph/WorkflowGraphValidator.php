<?php

namespace Modules\AiWorkflow\Services\Graph;

use Modules\Core\Contracts\WorkflowNodeRegistryContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm định cấu trúc đồ thị `{ nodes, edges }` của `AiWorkflow`.
 * =====================================================================
 *
 * Thiết kế hoàn toàn mở theo `WorkflowNodeRegistryContract` (Open-Closed):
 * - Không khóa cứng vào `WorkflowNodeType` enum.
 * - Mọi Node mới đăng ký vào `WorkflowNodeRegistryContract` tự động được
 *   nhận diện loại, cổng ra hợp lệ (`allowedSourceHandles`), hành vi tạm dừng
 *   (`pausesExecution`) và luật kiểm định cấu hình riêng (`validateNodeData`).
 * =====================================================================
 */
class WorkflowGraphValidator
{
    public function __construct(
        private readonly WorkflowNodeRegistryContract $nodeRegistry,
    ) {}

    /**
     * Kiểm định sơ đồ trước khi `Publish` (chặt chẽ).
     *
     * @param  array<string, mixed>|null  $graph
     * @return list<array{node_id: ?string, edge_id: ?string, code: string, message: string}>
     */
    public function validateForPublish(?array $graph): array
    {
        return $this->validate($graph, true);
    }

    /**
     * Kiểm định cơ bản khi lưu bản nháp (`draft` — cho phép sơ đồ rỗng đang vẽ dở).
     *
     * @param  array<string, mixed>|null  $graph
     * @return list<array{node_id: ?string, edge_id: ?string, code: string, message: string}>
     */
    public function validateForDraft(?array $graph): array
    {
        return $this->validate($graph, false);
    }

    /**
     * @param  array<string, mixed>|null  $graph
     * @return list<array{node_id: ?string, edge_id: ?string, code: string, message: string}>
     */
    public function validate(?array $graph, bool $strict): array
    {
        if ($graph === null || $graph === []) {
            return $strict
                ? [$this->error(null, null, 'empty_graph', 'Sơ đồ quy trình chưa có node nào để xuất bản.')]
                : [];
        }

        $nodes = $graph['nodes'] ?? null;
        $edges = $graph['edges'] ?? [];
        if (! is_array($nodes) || ! is_array($edges)) {
            return [$this->error(null, null, 'invalid_structure', 'Cấu trúc graph_json phải chứa mảng `nodes` và `edges`.')];
        }

        if ($nodes === []) {
            return $strict
                ? [$this->error(null, null, 'empty_nodes', 'Sơ đồ quy trình bắt buộc phải có ít nhất 1 node Trigger.')]
                : [];
        }

        $errors = [];
        $nodeMap = [];
        $triggerIds = [];

        foreach ($nodes as $node) {
            if (! is_array($node)) {
                $errors[] = $this->error(null, null, 'invalid_node', 'Mỗi phần tử trong `nodes` phải là object.');
                continue;
            }

            $nodeId = trim((string) ($node['id'] ?? ''));
            if ($nodeId === '') {
                $errors[] = $this->error(null, null, 'missing_node_id', 'Tồn tại node thiếu mã định danh `id`.');
                continue;
            }

            if (isset($nodeMap[$nodeId])) {
                $errors[] = $this->error($nodeId, null, 'duplicate_node_id', "Trùng lặp mã node `{$nodeId}`.");
                continue;
            }

            $typeRaw = trim((string) ($node['type'] ?? ''));
            if ($typeRaw === '' || ! $this->nodeRegistry->isKnownType($typeRaw)) {
                $errors[] = $this->error($nodeId, null, 'invalid_node_type', "Loại node `{$typeRaw}` không hợp lệ hoặc chưa được đăng ký.");
                continue;
            }

            $nodeMap[$nodeId] = $node;
            if ($this->nodeRegistry->isTriggerType($typeRaw)) {
                $triggerIds[] = $nodeId;
            }

            $nodeData = is_array($node['data'] ?? null) ? $node['data'] : [];
            foreach ($this->nodeRegistry->validateNodeData($typeRaw, $nodeData, $strict) as $dataErr) {
                $errors[] = $this->error(
                    $nodeId,
                    null,
                    (string) ($dataErr['code'] ?? 'invalid_node_data'),
                    (string) ($dataErr['message'] ?? "Dữ liệu node `{$nodeId}` không hợp lệ."),
                );
            }
        }

        if ($strict) {
            if (count($triggerIds) === 0) {
                $errors[] = $this->error(null, null, 'missing_trigger', 'Quy trình bắt buộc phải có đúng 1 node Trigger.');
            } elseif (count($triggerIds) > 1) {
                foreach (array_slice($triggerIds, 1) as $extraId) {
                    $errors[] = $this->error($extraId, null, 'multiple_triggers', 'Mỗi quy trình chỉ được phép có duy nhất 1 node Trigger.');
                }
            }
        }

        $adjacency = [];
        foreach ($edges as $edge) {
            if (! is_array($edge)) {
                $errors[] = $this->error(null, null, 'invalid_edge', 'Mỗi phần tử trong `edges` phải là object.');
                continue;
            }

            $edgeId = isset($edge['id']) ? (string) $edge['id'] : null;
            $source = trim((string) ($edge['source'] ?? ''));
            $target = trim((string) ($edge['target'] ?? ''));
            $sourceHandle = isset($edge['sourceHandle']) && $edge['sourceHandle'] !== '' ? (string) $edge['sourceHandle'] : null;

            if ($source === '' || ! isset($nodeMap[$source])) {
                $errors[] = $this->error(null, $edgeId, 'invalid_edge_source', "Dây nối trỏ tới node nguồn không tồn tại: `{$source}`.");
                continue;
            }

            if ($target === '' || ! isset($nodeMap[$target])) {
                $errors[] = $this->error(null, $edgeId, 'invalid_edge_target', "Dây nối trỏ tới node đích không tồn tại: `{$target}`.");
                continue;
            }

            if ($sourceHandle !== null) {
                $srcNode = $nodeMap[$source];
                $srcType = (string) $srcNode['type'];
                $srcData = is_array($srcNode['data'] ?? null) ? $srcNode['data'] : [];
                $allowedHandles = $this->nodeRegistry->allowedSourceHandles($srcType, $srcData);
                if (! in_array($sourceHandle, $allowedHandles, true)) {
                    $errors[] = $this->error($source, $edgeId, 'invalid_source_handle', "Cổng ra `{$sourceHandle}` không hợp lệ cho node `{$source}` ({$srcType}).");
                    continue;
                }
            }

            $adjacency[$source][] = ['target' => $target, 'handle' => $sourceHandle];
        }

        if ($strict && count($triggerIds) === 1) {
            $this->checkScheduledGraph($nodeMap[$triggerIds[0]], $nodeMap, $errors);
            $this->checkReachability($triggerIds[0], $nodeMap, $adjacency, $errors);
            $this->checkInstantCycles($nodeMap, $adjacency, $errors);
        }

        return $errors;
    }

    /**
     * @param  array<string, array<string, mixed>>  $nodeMap
     * @param  array<string, list<array{target: string, handle: ?string}>>  $adjacency
     * @param  list<array{node_id: ?string, edge_id: ?string, code: string, message: string}>  $errors
     */
    private function checkReachability(string $triggerId, array $nodeMap, array $adjacency, array &$errors): void
    {
        $visited = [$triggerId => true];
        $queue = [$triggerId];

        while ($queue !== []) {
            $current = array_shift($queue);
            foreach ($adjacency[$current] ?? [] as $edge) {
                $next = $edge['target'];
                if (! isset($visited[$next])) {
                    $visited[$next] = true;
                    $queue[] = $next;
                }
            }
        }

        foreach (array_keys($nodeMap) as $nodeId) {
            if (! isset($visited[$nodeId])) {
                $errors[] = $this->error($nodeId, null, 'orphan_node', "Node `{$nodeId}` bị cô lập (không có đường nối tới từ Trigger).");
            }
        }
    }

    /**
     * Phát hiện vòng lặp kín không đi qua bất kỳ node nào có tạm dừng (`pausesExecution = true`).
     *
     * @param  array<string, array<string, mixed>>  $nodeMap
     * @param  array<string, list<array{target: string, handle: ?string}>>  $adjacency
     * @param  list<array{node_id: ?string, edge_id: ?string, code: string, message: string}>  $errors
     */
    private function checkInstantCycles(array $nodeMap, array $adjacency, array &$errors): void
    {
        $color = [];
        $reported = [];

        $dfs = function (string $nodeId) use (&$dfs, &$color, &$reported, $nodeMap, $adjacency, &$errors): void {
            $color[$nodeId] = 1;
            $node = $nodeMap[$nodeId];
            $type = (string) $node['type'];
            $data = is_array($node['data'] ?? null) ? $node['data'] : [];

            if (! $this->nodeRegistry->pausesExecution($type, $data)) {
                foreach ($adjacency[$nodeId] ?? [] as $edge) {
                    $next = $edge['target'];
                    $nextColor = $color[$next] ?? 0;

                    if ($nextColor === 1) {
                        if (! isset($reported[$next])) {
                            $reported[$next] = true;
                            $errors[] = $this->error($next, null, 'infinite_loop', "Phát hiện vòng lặp kín không có điểm dừng qua node `{$next}`.");
                        }
                    } elseif ($nextColor === 0) {
                        $dfs($next);
                    }
                }
            }

            $color[$nodeId] = 2;
        };

        foreach (array_keys($nodeMap) as $nodeId) {
            if (($color[$nodeId] ?? 0) === 0) {
                $dfs($nodeId);
            }
        }
    }

    /**
     * CHỨC NĂNG: Quy trình chạy theo lịch không có ai trả lời, nên không được có bước dừng chờ phản hồi.
     *
     * @param  array<string, mixed>  $trigger
     * @param  array<string, array<string, mixed>>  $nodeMap
     * @param  list<array{node_id: ?string, edge_id: ?string, code: string, message: string}>  $errors
     */
    private function checkScheduledGraph(array $trigger, array $nodeMap, array &$errors): void
    {
        if (($trigger['data']['trigger_type'] ?? null) !== WorkflowDispatchInputDto::TRIGGER_SCHEDULE_CRON) {
            return;
        }

        foreach ($nodeMap as $nodeId => $node) {
            $data = is_array($node['data'] ?? null) ? $node['data'] : [];
            if ($this->nodeRegistry->pausesExecution((string) $node['type'], $data)) {
                $errors[] = $this->error((string) $nodeId, null, 'schedule_cannot_wait', 'Quy trình chạy theo lịch không dùng được bước dừng chờ phản hồi.');
            }
        }
    }

    /**
     * @return array{node_id: ?string, edge_id: ?string, code: string, message: string}
     */
    private function error(?string $nodeId, ?string $edgeId, string $code, string $message): array
    {
        return [
            'node_id' => $nodeId,
            'edge_id' => $edgeId,
            'code'    => $code,
            'message' => $message,
        ];
    }
}
