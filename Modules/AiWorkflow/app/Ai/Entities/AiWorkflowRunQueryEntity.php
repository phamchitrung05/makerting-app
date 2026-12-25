<?php

namespace Modules\AiWorkflow\Ai\Entities;

use Illuminate\Database\Eloquent\Builder;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Models\AiWorkflowRunStep;
use Modules\AiWorkflow\Services\AiWorkflowVersionService;
use Modules\Core\Contracts\QueryableEntityContract;
use Modules\Core\DTOs\QueryEntityRequestDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo nguồn dữ liệu đọc `ai_workflow_run` cho
 * Universal Data Query Tool (`studio.query_data`) phục vụ Center Agent (Mai).
 * =====================================================================
 *
 * Cho phép Chủ shop hỏi chi tiết khách nào đang neo ở bước nào trong sơ đồ
 * Workflow, đang thiếu thông số gì, có phiên nào chờ duyệt hoặc bị lỗi không.
 * Mặc định chỉ truy vấn phiên chạy thật (`is_sandbox = false`).
 * =====================================================================
 */
class AiWorkflowRunQueryEntity implements QueryableEntityContract
{
    public const ENTITY_KEY = 'ai_workflow_run';

    private const MAX_STEPS_PER_RUN = 10;

    public function entity(): string
    {
        return self::ENTITY_KEY;
    }

    public function module(): string
    {
        return 'aiworkflow';
    }

    public function label(): string
    {
        return 'Phiên chạy AI Workflow';
    }

    public function description(): string
    {
        return 'Tra cứu các phiên chạy quy trình AI Workflow: khách đang neo ở bước nào, thiếu thông số gì, đang chờ chủ duyệt, lịch hẹn nhắc khách hoặc các phiên gặp lỗi.';
    }

    public function requiredPermission(): ?string
    {
        return 'workflow.view';
    }

    /**
     * @return array<string, string>
     */
    public function allowedFields(): array
    {
        return [
            'id'                 => 'ID phiên chạy Workflow',
            'workflow_id'        => 'ID quy trình Workflow',
            'workflow_code'      => 'Mã quy trình Workflow',
            'workflow_name'      => 'Tên quy trình Workflow',
            'workflow_version'   => 'Phiên bản sơ đồ đang ghim',
            'correlation_type'   => 'Loại đối tượng gắn (vd: inbox_conversation, order)',
            'correlation_id'     => 'ID đối tượng gắn (vd: ID hội thoại OmniInbox)',
            'status'             => 'Trạng thái phiên (running, waiting_input, waiting_approval, completed, escalated, failed, cancelled)',
            'status_label'       => 'Nhãn trạng thái tiếng Việt',
            'current_node_id'    => 'Mã node hiện tại',
            'current_node_label' => 'Tên bước hiện tại trên Canvas',
            'missing_slots'      => 'Danh sách thông số khách còn thiếu',
            'slots'              => 'Các thông số đã thu thập được',
            'reminder_count'     => 'Số lần đã nhắc khách',
            'timeout_at'         => 'Thời điểm dự kiến kích hoạt nhắc khách (ISO 8601)',
            'is_sandbox'         => 'Cờ phiên chạy thử Sandbox',
            'last_error'         => 'Thông báo lỗi gần nhất (nếu failed)',
            'started_at'         => 'Thời điểm bắt đầu (ISO 8601)',
            'last_activity_at'   => 'Thời điểm tương tác gần nhất (ISO 8601)',
            'completed_at'       => 'Thời điểm kết thúc (ISO 8601)',
        ];
    }

    /**
     * @return list<string>
     */
    public function defaultFields(): array
    {
        return [
            'id',
            'workflow_name',
            'correlation_type',
            'correlation_id',
            'status',
            'status_label',
            'current_node_label',
            'missing_slots',
            'reminder_count',
            'timeout_at',
            'last_error',
            'last_activity_at',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function allowedFilters(): array
    {
        return [
            'workflow_id'      => 'Lọc theo ID quy trình Workflow',
            'workflow_code'    => 'Lọc theo mã quy trình Workflow',
            'status'           => 'Lọc theo trạng thái: running, waiting_input, waiting_approval, completed, escalated, failed, cancelled',
            'active_only'      => 'true = chỉ lấy các phiên đang mở (running, waiting_input, waiting_approval)',
            'waiting_only'     => 'true = chỉ lấy các phiên đang chờ khách hoặc chờ chủ duyệt',
            'failed_only'      => 'true = chỉ lấy các phiên gặp lỗi (failed)',
            'correlation_type' => 'Lọc theo loại đối tượng gắn (vd: inbox_conversation)',
            'correlation_id'   => 'Lọc theo ID đối tượng gắn (vd: ID hội thoại OmniInbox)',
            'include_sandbox'  => 'true = bao gồm cả phiên chạy thử Sandbox (mặc định false)',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function allowedIncludes(): array
    {
        return [
            'recent_steps' => 'Tối đa 10 bước thực thi gần nhất của phiên chạy',
            'workflow'     => 'Thông tin tóm tắt quy trình Workflow chủ quản',
        ];
    }

    /**
     * @return list<string>
     */
    public function allowedSorts(): array
    {
        return ['id', 'last_activity_at', 'started_at', 'timeout_at', 'created_at'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function executeQuery(QueryEntityRequestDto $request): array
    {
        $query = AiWorkflowRun::query()->with('workflow:id,code,name,status,is_active,published_version,graph_json');

        if ($request->id !== null && $request->id !== '') {
            $query->whereKey((int) $request->id);
        } else {
            $this->applyFilters($query, $request);
        }

        $this->applySort($query, $request->sort);

        $runs = $query
            ->limit(max(1, $request->limit))
            ->get();

        $stepsByRunId = $request->hasInclude('recent_steps')
            ? $this->loadRecentStepsMap($runs->pluck('id')->all())
            : [];

        $versionService = app(AiWorkflowVersionService::class);

        return $runs
            ->map(fn (AiWorkflowRun $run): array => $this->mapRow(
                $run,
                $request,
                $versionService,
                $stepsByRunId[$run->id] ?? [],
            ))
            ->values()
            ->all();
    }

    protected function applyFilters(Builder $query, QueryEntityRequestDto $request): void
    {
        if (! $this->toBool($request->filter('include_sandbox', false))) {
            $query->where('is_sandbox', false);
        }

        if (! $this->toBool($request->filter('include_shadow', false))) {
            $query->where('is_shadow', false);
        }

        if (($wfId = (int) $request->filter('workflow_id', 0)) > 0) {
            $query->where('workflow_id', $wfId);
        }

        if (($wfCode = trim((string) $request->filter('workflow_code', ''))) !== '') {
            $query->whereHas('workflow', static fn (Builder $q) => $q->where('code', $wfCode));
        }

        if (($status = trim((string) $request->filter('status', ''))) !== '') {
            $query->where('status', $status);
        }

        if ($this->toBool($request->filter('active_only', false))) {
            $query->active();
        }

        if ($this->toBool($request->filter('waiting_only', false))) {
            $query->whereIn('status', [
                WorkflowRunStatus::WaitingInput->value,
                WorkflowRunStatus::WaitingApproval->value,
            ]);
        }

        if ($this->toBool($request->filter('failed_only', false))) {
            $query->where('status', WorkflowRunStatus::Failed->value);
        }

        if (($corrType = trim((string) $request->filter('correlation_type', ''))) !== '') {
            $query->where('correlation_type', $corrType);
        }

        if (($corrId = (int) $request->filter('correlation_id', 0)) > 0) {
            $query->where('correlation_id', $corrId);
        }

        if ($request->keyword !== null && trim($request->keyword) !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($request->keyword));
            $query->where(static function (Builder $sub) use ($escaped): void {
                $sub->where('current_node_id', 'like', "%{$escaped}%")
                    ->orWhere('last_error', 'like', "%{$escaped}%")
                    ->orWhereHas('workflow', static function (Builder $wfQ) use ($escaped): void {
                        $wfQ->where('name', 'like', "%{$escaped}%")
                            ->orWhere('code', 'like', "%{$escaped}%");
                    });
            });
        }
    }

    protected function applySort(Builder $query, ?string $sort): void
    {
        if ($sort === null || trim($sort) === '') {
            $query->orderByDesc('last_activity_at')->orderByDesc('id');

            return;
        }

        $desc = str_starts_with($sort, '-');
        $col = ltrim($sort, '-');
        $query->orderBy($col, $desc ? 'desc' : 'asc');
    }

    /**
     * @param  list<int|string>  $runIds
     * @return array<int, list<array<string, mixed>>>
     */
    protected function loadRecentStepsMap(array $runIds): array
    {
        $map = [];
        foreach ($runIds as $rawId) {
            $runId = (int) $rawId;
            if ($runId <= 0) {
                continue;
            }

            $steps = AiWorkflowRunStep::query()
                ->where('run_id', $runId)
                ->orderByDesc('step_no')
                ->limit(self::MAX_STEPS_PER_RUN)
                ->get(['step_no', 'node_id', 'node_type', 'execution_mode', 'status', 'edge_handle_taken', 'duration_ms', 'error_message', 'created_at'])
                ->reverse()
                ->values();

            $map[$runId] = $steps->map(static fn (AiWorkflowRunStep $s): array => [
                'step_no'           => (int) $s->step_no,
                'node_id'           => $s->node_id,
                'node_type'         => $s->node_type,
                'execution_mode'    => $s->execution_mode,
                'status'            => $s->status,
                'edge_handle_taken' => $s->edge_handle_taken,
                'duration_ms'       => (int) $s->duration_ms,
                'error_message'     => $s->error_message,
                'created_at'        => $s->created_at?->toIso8601String(),
            ])->all();
        }

        return $map;
    }

    /**
     * @param  list<array<string, mixed>>  $recentSteps
     * @return array<string, mixed>
     */
    protected function mapRow(
        AiWorkflowRun $run,
        QueryEntityRequestDto $request,
        AiWorkflowVersionService $versionService,
        array $recentSteps,
    ): array {
        $fields = array_flip($request->fields);
        $statusEnum = $run->statusEnum();
        $state = is_array($run->state_json) ? $run->state_json : [];

        $all = [
            'id'                 => (int) $run->id,
            'workflow_id'        => (int) $run->workflow_id,
            'workflow_code'      => $run->workflow?->code,
            'workflow_name'      => $run->workflow?->name,
            'workflow_version'   => (int) $run->workflow_version,
            'correlation_type'   => $run->correlation_type,
            'correlation_id'     => $run->correlation_id ? (int) $run->correlation_id : null,
            'status'             => $statusEnum->value,
            'status_label'       => $statusEnum->label(),
            'current_node_id'    => $run->current_node_id,
            'current_node_label' => $this->resolveNodeLabel($run, $versionService),
            'missing_slots'      => is_array($run->missing_slots_json) ? array_values($run->missing_slots_json) : [],
            'slots'              => is_array($state['slots'] ?? null) ? $state['slots'] : [],
            'reminder_count'     => (int) $run->reminder_count,
            'timeout_at'         => $run->timeout_at?->toIso8601String(),
            'is_sandbox'         => (bool) $run->is_sandbox,
            'last_error'         => $run->last_error,
            'started_at'         => $run->started_at?->toIso8601String(),
            'last_activity_at'   => $run->last_activity_at?->toIso8601String(),
            'completed_at'       => $run->completed_at?->toIso8601String(),
        ];

        $row = [];
        foreach ($all as $key => $val) {
            if (isset($fields[$key])) {
                $row[$key] = $val;
            }
        }

        if ($request->hasInclude('recent_steps')) {
            $row['recent_steps'] = $recentSteps;
        }

        if ($request->hasInclude('workflow') && $run->workflow !== null) {
            $row['workflow'] = [
                'id'                => (int) $run->workflow->id,
                'code'              => $run->workflow->code,
                'name'              => $run->workflow->name,
                'status'            => $run->workflow->status,
                'is_active'         => (bool) $run->workflow->is_active,
                'published_version' => $run->workflow->published_version ? (int) $run->workflow->published_version : null,
            ];
        }

        return $row;
    }

    protected function resolveNodeLabel(AiWorkflowRun $run, AiWorkflowVersionService $versionService): ?string
    {
        if ($run->current_node_id === null || $run->current_node_id === '') {
            return null;
        }

        $graph = null;
        if ($run->workflow_version > 0) {
            $version = $versionService->findVersion((int) $run->workflow_id, (int) $run->workflow_version);
            if ($version !== null && is_array($version->graph_json)) {
                $graph = $version->graph_json;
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

    protected function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (int) $value === 1;
        }

        return in_array(strtolower(trim((string) $value)), ['true', 'yes', 'on', '1'], true);
    }
}
