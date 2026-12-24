<?php

namespace Modules\AiWorkflow\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Services\AiWorkflowVersionService;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `workflow.inspect_runs` cho Center Agent (Mai)
 * tổng hợp nhanh tình trạng các phiên chạy AI Workflow đang mở / chờ duyệt / lỗi.
 * =====================================================================
 */
class InspectWorkflowRunsTool implements StudioToolContract, HasToolMetadataContract
{
    public const KEY = 'workflow.inspect_runs';

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'aiworkflow';
    }

    public function label(): string
    {
        return 'Kiểm tra tiến độ phiên AI Workflow';
    }

    public function description(): string
    {
        return 'Thống kê tổng số phiên chạy AI Workflow theo trạng thái (đang chờ khách gom thông số, đang chờ chủ shop duyệt, bị lỗi, đã chuyển nhân viên) và liệt kê chi tiết các phiên nổi bật.';
    }

    public function requiredPermission(): ?string
    {
        return 'workflow.view';
    }

    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_SPECIFIC;
    }

    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_READ;
    }

    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        return new class($owner, $context) implements Tool
        {
            public function __construct(
                protected InspectWorkflowRunsTool $owner,
                protected AgentExecutionContextContract $context,
            ) {}

            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            public function handle(Request $request): Stringable|string
            {
                return $this->owner->execute($request->all(), $this->context);
            }

            public function schema(JsonSchema $schema): array
            {
                return [
                    'workflow_id' => $schema->integer()
                        ->min(1)
                        ->description('Lọc riêng một ID quy trình (bỏ trống để xem toàn bộ).'),
                    'workflow_code' => $schema->string()
                        ->description('Lọc riêng một mã quy trình (vd: sales_sticker_consultation).'),
                    'status' => $schema->string()
                        ->enum(['active', 'waiting_input', 'waiting_approval', 'failed', 'escalated', 'completed', 'all'])
                        ->description('Nhóm trạng thái muốn xem danh sách chi tiết (mặc định: active).'),
                    'limit' => $schema->integer()
                        ->min(1)
                        ->max(30)
                        ->description('Số phiên chi tiết tối đa trả về (mặc định 15).'),
                ];
            }
        };
    }

    /**
     * @param  array<string, mixed>  $args
     */
    public function execute(array $args, AgentExecutionContextContract $context): string
    {
        $workflowId = isset($args['workflow_id']) && is_numeric($args['workflow_id']) ? (int) $args['workflow_id'] : null;
        $workflowCode = trim((string) ($args['workflow_code'] ?? ''));
        $statusFilter = trim((string) ($args['status'] ?? 'active')) ?: 'active';
        $limit = max(1, min(30, (int) ($args['limit'] ?? 15)));

        $baseQuery = AiWorkflowRun::query()->where('is_sandbox', false);

        if ($workflowId !== null && $workflowId > 0) {
            $baseQuery->where('workflow_id', $workflowId);
        } elseif ($workflowCode !== '') {
            $wf = AiWorkflow::query()->where('code', $workflowCode)->first();
            if ($wf === null) {
                return $this->encodeJson([
                    'ok'      => false,
                    'error'   => 'workflow_not_found',
                    'message' => "Không tìm thấy quy trình Workflow `{$workflowCode}`.",
                ]);
            }
            $baseQuery->where('workflow_id', $wf->id);
        }

        $countsByStatus = (clone $baseQuery)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(static fn ($v): int => (int) $v)
            ->all();

        $summary = [
            'running'          => $countsByStatus[WorkflowRunStatus::Running->value] ?? 0,
            'waiting_input'    => $countsByStatus[WorkflowRunStatus::WaitingInput->value] ?? 0,
            'waiting_approval' => $countsByStatus[WorkflowRunStatus::WaitingApproval->value] ?? 0,
            'escalated'        => $countsByStatus[WorkflowRunStatus::Escalated->value] ?? 0,
            'failed'           => $countsByStatus[WorkflowRunStatus::Failed->value] ?? 0,
            'completed'        => $countsByStatus[WorkflowRunStatus::Completed->value] ?? 0,
            'cancelled'        => $countsByStatus[WorkflowRunStatus::Cancelled->value] ?? 0,
        ];
        $summary['active_total'] = $summary['running'] + $summary['waiting_input'] + $summary['waiting_approval'];

        $listQuery = (clone $baseQuery)->with('workflow:id,code,name,status,is_active,graph_json');
        $this->applyStatusFilter($listQuery, $statusFilter);

        $runs = $listQuery
            ->orderByDesc('last_activity_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        $versionService = app(AiWorkflowVersionService::class);
        $items = $runs->map(function (AiWorkflowRun $run) use ($versionService): array {
            $statusEnum = $run->statusEnum();
            $state = is_array($run->state_json) ? $run->state_json : [];

            return [
                'run_id'             => (int) $run->id,
                'workflow_id'        => (int) $run->workflow_id,
                'workflow_code'      => $run->workflow?->code,
                'workflow_name'      => $run->workflow?->name,
                'correlation_type'   => $run->correlation_type,
                'correlation_id'     => $run->correlation_id ? (int) $run->correlation_id : null,
                'status'             => $statusEnum->value,
                'status_label'       => $statusEnum->label(),
                'current_node_id'    => $run->current_node_id,
                'current_node_label' => $this->resolveNodeLabel($run, $versionService),
                'missing_slots'      => is_array($run->missing_slots_json) ? array_values($run->missing_slots_json) : [],
                'collected_slots'    => is_array($state['slots'] ?? null) ? $state['slots'] : [],
                'reminder_count'     => (int) $run->reminder_count,
                'timeout_at'         => $run->timeout_at?->toIso8601String(),
                'last_error'         => $run->last_error,
                'last_activity_at'   => $run->last_activity_at?->toIso8601String(),
            ];
        })->values()->all();

        $workflows = AiWorkflow::query()
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'status', 'is_active', 'published_version'])
            ->map(static fn (AiWorkflow $w): array => [
                'id'                => (int) $w->id,
                'code'              => $w->code,
                'name'              => $w->name,
                'status'            => $w->status,
                'is_active'         => (bool) $w->is_active,
                'published_version' => $w->published_version ? (int) $w->published_version : null,
            ])
            ->values()
            ->all();

        return $this->encodeJson([
            'ok'        => true,
            'filter'    => $statusFilter,
            'summary'   => $summary,
            'runs'      => $items,
            'workflows' => $workflows,
        ]);
    }

    protected function applyStatusFilter(Builder $query, string $statusFilter): void
    {
        if ($statusFilter === 'all') {
            return;
        }

        if ($statusFilter === 'active') {
            $query->active();

            return;
        }

        $query->where('status', $statusFilter);
    }

    protected function resolveNodeLabel(AiWorkflowRun $run, AiWorkflowVersionService $versionService): ?string
    {
        if ($run->current_node_id === null || $run->current_node_id === '') {
            return null;
        }

        $graph = null;
        if ($run->workflow_version > 0) {
            $ver = $versionService->findVersion((int) $run->workflow_id, (int) $run->workflow_version);
            if ($ver !== null && is_array($ver->graph_json)) {
                $graph = $ver->graph_json;
            }
        }
        if ($graph === null && is_array($run->workflow?->graph_json)) {
            $graph = $run->workflow->graph_json;
        }

        foreach (is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [] as $node) {
            if (is_array($node) && (string) ($node['id'] ?? '') === (string) $run->current_node_id) {
                $label = trim((string) data_get($node, 'data.label', $node['label'] ?? ''));

                return $label !== '' ? $label : $run->current_node_id;
            }
        }

        return $run->current_node_id;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function encodeJson(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }
}
