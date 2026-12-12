<?php

namespace Modules\TaskCenter\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\TaskCenter\Contracts\RetryableTaskAdapterContract;
use Modules\TaskCenter\Contracts\TaskRunAdapterContract;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\DTOs\CreateTaskRunDto;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\TaskCenter\Registries\TaskRunAdapterRegistry;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller điều phối API quản lý tiến trình nền TaskCenter.
 * =====================================================================
 *
 * Kết hợp dữ liệu bảng `system_task_runs` với metadata & quy tắc hành vi
 * từ `TaskRunAdapterRegistry` (phân loại AI/Thường, quyền hủy, ẩn/hiện
 * trên panel ngày, đường dẫn gốc và cây bước Timeline Tree).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - index()                      : danh sách phân trang + bộ lọc cho trang /tasks.
 * - active()                     : danh sách trong ngày cho panel nổi (lọc visibleInPanel).
 * - show()                       : chi tiết 1 task kèm steps (Timeline Tree) & ai_execution.
 * - store()                      : tạo mới task từ HTTP (hỗ trợ dedupe 201/202).
 * - cancel()                     : hủy task đang chạy (kiểm tra isFinished & cancellable).
 * - adapters()                   : trả danh mục toàn bộ adapter đã đăng ký.
 * - serialize()                  : chuẩn hóa payload 1 SystemTaskRun.
 * - resolveCategory()            : ưu tiên category() từ Adapter -> meta -> config.
 * - resolveAiExecutionSummary()  : nạp ngữ cảnh AiAgentExecution + AiUsageLog.
 * - resolveTaskSteps()           : dựng cây bước Timeline từ Adapter + AiRunStep/tool_trace.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP Request (auth:sanctum + permission task-center.view/manage).
 * - OUTPUT: JsonResponse chuẩn BaseResponse.
 * =====================================================================
 */
class TaskRunController extends Controller
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo controller với TaskTrackerContract và Registry.
     * =====================================================================
     * INPUT: TaskTrackerContract $tracker, TaskRunAdapterRegistry $adapters.
     * OUTPUT: void. SIDE EFFECT: không.
     */
    public function __construct(
        private readonly TaskTrackerContract $tracker,
        private readonly TaskRunAdapterRegistry $adapters,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả danh sách tiến trình có phân trang và bộ lọc.
     * =====================================================================
     * INPUT: Request $request (status, module, task_type, search, per_page).
     * OUTPUT: JsonResponse BaseResponse::dataTable. SIDE EFFECT: không.
     */
    public function index(Request $request): JsonResponse
    {
        $q = SystemTaskRun::query()->latest();
        if ($status = $request->query('status')) {
            $q->where('status', $status);
        }
        if ($module = $request->query('module')) {
            $q->where('module', $module);
        }
        if ($type = $request->query('task_type')) {
            $q->where('task_type', $type);
        }
        if ($s = $request->query('search')) {
            $q->where('title', 'like', '%' . $s . '%');
        }

        $paginator = $q->paginate((int) $request->query('per_page', 15));
        $paginator->setCollection(
            $paginator->getCollection()->map(fn (SystemTaskRun $t) => $this->serialize($t))
        );

        return BaseResponse::dataTable($paginator);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả danh sách tiến trình cho SystemTaskQueueDialog:
     * - Tab `ai` / `normal`: hiển thị các task trong ngày + task đang chạy.
     * - Tab `ai_learning`: hiển thị mọi task `queued`, `running`, `failed`
     *   (không giới hạn ngày để lỗi không biến mất qua 00:00) và tự ẩn task
     *   đã `completed` hoặc `cancelled`.
     * =====================================================================
     * INPUT: không. OUTPUT: JsonResponse {items, active_count, failed_learning_count, day_key}.
     * SIDE EFFECT: không.
     */
    public function active(): JsonResponse
    {
        $timezone = (string) config('taskcenter.timezone', 'Asia/Ho_Chi_Minh');
        $limit = max(1, (int) config('taskcenter.dialog.limit', 50));
        $startOfDayUtc = now($timezone)->startOfDay()->utc();

        $candidates = SystemTaskRun::query()
            ->where(function ($sub) use ($startOfDayUtc) {
                $sub->whereIn('status', [
                    SystemTaskRun::STATUS_QUEUED,
                    SystemTaskRun::STATUS_RUNNING,
                    SystemTaskRun::STATUS_FAILED,
                ])
                    ->orWhere('created_at', '>=', $startOfDayUtc);
            })
            ->orderByRaw("CASE WHEN status IN ('running', 'queued') THEN 0 WHEN status = 'failed' THEN 1 ELSE 2 END ASC")
            ->latest('created_at')
            ->limit($limit * 3)
            ->get();

        $items = $candidates
            ->filter(function (SystemTaskRun $t) use ($startOfDayUtc): bool {
                $adapter = $this->adapters->resolve($t->module, $t->task_type);
                if ($adapter !== null && ! $adapter->visibleInPanel()) {
                    return false;
                }

                $category = $this->resolveCategory($t);
                if ($category === TaskRunAdapterContract::CATEGORY_AI_LEARNING) {
                    return in_array($t->status, [
                        SystemTaskRun::STATUS_QUEUED,
                        SystemTaskRun::STATUS_RUNNING,
                        SystemTaskRun::STATUS_FAILED,
                    ], true);
                }

                return in_array($t->status, [
                    SystemTaskRun::STATUS_QUEUED,
                    SystemTaskRun::STATUS_RUNNING,
                ], true) || ($t->created_at !== null && $t->created_at->greaterThanOrEqualTo($startOfDayUtc));
            })
            ->take($limit)
            ->map(fn (SystemTaskRun $t) => $this->serialize($t))
            ->values();

        $activeCount = $items->whereIn('status', [
            SystemTaskRun::STATUS_QUEUED,
            SystemTaskRun::STATUS_RUNNING,
        ])->count();

        $failedLearningCount = $items->filter(static fn (array $item): bool => ($item['category'] ?? null) === TaskRunAdapterContract::CATEGORY_AI_LEARNING
            && ($item['status'] ?? null) === SystemTaskRun::STATUS_FAILED)->count();

        return BaseResponse::success([
            'items' => $items,
            'active_count' => $activeCount,
            'failed_learning_count' => $failedLearningCount,
            'day_key' => now($timezone)->format('Y-m-d'),
        ]);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả chi tiết 1 tiến trình kèm cây bước xử lý (steps) và
     * ngữ cảnh AI execution (nếu có) cho TaskRunDetailDialog.
     * =====================================================================
     * INPUT: string $id (UUID tiến trình).
     * OUTPUT: JsonResponse BaseResponse::success. SIDE EFFECT: không.
     */
    public function show(string $id): JsonResponse
    {
        $task = $this->tracker->get($id);
        $data = $this->serialize($task);
        $aiExecution = $this->resolveAiExecutionSummary($task);

        $data['ai_execution'] = $aiExecution;
        $data['steps'] = $this->resolveTaskSteps($task, $aiExecution);
        $data['image_preview'] = $this->adapters->imagePreview($task);

        return BaseResponse::success($data);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo mới tiến trình từ API (chống trùng dedupe_key -> 201/202).
     * =====================================================================
     * INPUT: Request $request.
     * OUTPUT: JsonResponse 201 Created hoặc 202 Accepted.
     * SIDE EFFECT: INSERT bảng system_task_runs nếu chưa có dedupe_key.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'dedupe_key' => ['required', 'string', 'max:191'],
            'module' => ['required', 'string', 'max:50'],
            'task_type' => ['required', 'string', 'max:80'],
            'title' => ['nullable', 'string', 'max:255'],
            'channel_group_id' => ['nullable', 'integer'],
            'taskable_type' => ['nullable', 'string', 'max:64'],
            'taskable_id' => ['nullable', 'string', 'max:64'],
            'meta' => ['nullable', 'array'],
        ]);

        $dto = new CreateTaskRunDto(
            dedupeKey: $data['dedupe_key'],
            module: $data['module'],
            taskType: $data['task_type'],
            title: (string) ($data['title'] ?? ''),
            channelGroupId: isset($data['channel_group_id']) ? (string) $data['channel_group_id'] : null,
            taskableType: $data['taskable_type'] ?? null,
            taskableId: $data['taskable_id'] ?? null,
            initiatedBy: $request->user()?->id,
            meta: $data['meta'] ?? null,
        );

        $task = $this->tracker->create($dto);

        if (! $task->wasRecentlyCreated) {
            return BaseResponse::accepted($this->serialize($task), 'Tác vụ đã được xếp hàng trước đó');
        }

        return BaseResponse::created($this->serialize($task), 'Đã tạo tác vụ');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Hủy một tiến trình đang queued/running (tôn trọng cancellable()).
     * =====================================================================
     * INPUT: string $id.
     * OUTPUT: JsonResponse 200 hoặc 409 Conflict.
     * SIDE EFFECT: UPDATE status='cancelled' khi hợp lệ.
     */
    public function cancel(string $id): JsonResponse
    {
        $task = $this->tracker->get($id);

        if ($task->isFinished()) {
            return BaseResponse::error('Tác vụ đã kết thúc, không thể hủy', 409);
        }

        $adapter = $this->adapters->resolve($task->module, $task->task_type);
        if ($adapter !== null && ! $adapter->cancellable()) {
            return BaseResponse::error('Loại tác vụ này không cho phép hủy ngang', 409);
        }

        $task = $this->tracker->cancel($id);

        return BaseResponse::success($this->serialize($task), 'Đã hủy tác vụ');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chạy lại thủ công một tiến trình đang ở trạng thái `failed`
     * thông qua `RetryableTaskAdapterContract::retry()`.
     * =====================================================================
     * INPUT: string $id.
     * OUTPUT: JsonResponse 200, 409 Conflict (không phải failed) hoặc 422 (adapter không hỗ trợ).
     * SIDE EFFECT: reset trạng thái sang `queued` và dispatch lại Job qua Adapter.
     */
    public function retry(string $id): JsonResponse
    {
        $task = $this->tracker->get($id);

        if ($task->status !== SystemTaskRun::STATUS_FAILED) {
            return BaseResponse::error('Chỉ có thể chạy lại tác vụ đang ở trạng thái thất bại', 409);
        }

        $adapter = $this->adapters->resolve($task->module, $task->task_type);
        if (! $adapter instanceof RetryableTaskAdapterContract) {
            return BaseResponse::error('Loại tác vụ này không hỗ trợ chạy lại thủ công', 422);
        }

        $retried = $adapter->retry($task);

        return BaseResponse::success($this->serialize($retried), 'Đã đưa tác vụ vào hàng đợi chạy lại');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả danh mục toàn bộ các Adapter đã đăng ký trong hệ thống.
     * =====================================================================
     * INPUT: không. OUTPUT: JsonResponse. SIDE EFFECT: không.
     */
    public function adapters(): JsonResponse
    {
        return BaseResponse::success(['adapters' => $this->adapters->all()]);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa dữ liệu một bản ghi SystemTaskRun trả về cho FE.
     * =====================================================================
     * INPUT: SystemTaskRun $t. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     */
    private function serialize(SystemTaskRun $t): array
    {
        return [
            'id' => $t->id,
            'module' => $t->module,
            'task_type' => $t->task_type,
            'category' => $this->resolveCategory($t),
            'title' => $t->title,
            'status' => $t->status,
            'progress' => $t->progress,
            'channel_group_id' => $t->channel_group_id,
            'taskable_type' => $t->taskable_type,
            'taskable_id' => $t->taskable_id,
            'meta' => $t->meta_json,
            'error_code' => $t->error_code,
            'error_message' => $t->error_message,
            'started_at' => $t->started_at?->toIso8601String(),
            'completed_at' => $t->completed_at?->toIso8601String(),
            'created_at' => $t->created_at?->toIso8601String(),
            'ui' => $this->adapters->meta($t->module, $t->task_type, $t),
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Phân loại tiến trình ('ai' | 'normal') — ưu tiên Adapter đã
     * đăng ký, sau đó đến cờ meta_json và cuối cùng là fallback config.
     * =====================================================================
     * INPUT: SystemTaskRun $t. OUTPUT: string ('ai' | 'normal'). SIDE EFFECT: không.
     */
    private function resolveCategory(SystemTaskRun $t): string
    {
        $validCategories = [
            TaskRunAdapterContract::CATEGORY_AI,
            TaskRunAdapterContract::CATEGORY_AI_LEARNING,
            TaskRunAdapterContract::CATEGORY_NORMAL,
        ];

        $meta = is_array($t->meta_json) ? $t->meta_json : [];
        if (isset($meta['task_category']) && in_array($meta['task_category'], $validCategories, true)) {
            return $meta['task_category'];
        }
        if (array_key_exists('is_ai', $meta)) {
            return $meta['is_ai'] ? TaskRunAdapterContract::CATEGORY_AI : TaskRunAdapterContract::CATEGORY_NORMAL;
        }

        $adapterCategory = $this->adapters->resolve($t->module, $t->task_type)?->category();
        if (in_array($adapterCategory, $validCategories, true)) {
            return $adapterCategory;
        }

        $rules = (array) config('taskcenter.categories.ai', []);
        $aiModules = (array) ($rules['modules'] ?? ['aiagentstudio', 'coreai', 'visualstyle', 'writingstyle']);
        $aiPrefixes = (array) ($rules['task_type_prefixes'] ?? ['ai']);
        $aiContains = (array) ($rules['task_type_contains'] ?? ['.analyze']);
        $aiMetaKeys = (array) ($rules['meta_keys'] ?? ['agent_code', 'execution_id', 'ai_run_id']);

        $module = strtolower(trim((string) $t->module));
        $type = strtolower(trim((string) $t->task_type));

        if (in_array($module, $aiModules, true)) {
            return 'ai';
        }

        foreach ($aiPrefixes as $prefix) {
            if ($prefix !== '' && str_starts_with($type, (string) $prefix)) {
                return 'ai';
            }
        }

        foreach ($aiContains as $needle) {
            if ($needle !== '' && str_contains($type, (string) $needle)) {
                return 'ai';
            }
        }

        foreach ($aiMetaKeys as $metaKey) {
            if (isset($meta[$metaKey])) {
                return 'ai';
            }
        }

        return 'normal';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Bổ sung thông tin AI Agent / UsageLog / ToolTrace liên kết
     * (kiểm tra an toàn class_exists khi module AiAgentStudio tắt).
     * =====================================================================
     * INPUT: SystemTaskRun $t. OUTPUT: array<string, mixed>|null. SIDE EFFECT: không.
     */
    private function resolveAiExecutionSummary(SystemTaskRun $t): ?array
    {
        if (! class_exists(\Modules\AiAgentStudio\Models\AiAgentExecution::class)) {
            return null;
        }

        try {
            $execution = \Modules\AiAgentStudio\Models\AiAgentExecution::query()
                ->with(['agent:id,code,name', 'usageLog'])
                ->where('task_run_id', $t->id)
                ->latest('created_at')
                ->first();

            if ($execution === null) {
                return null;
            }

            $toolTraces = is_array($execution->tool_trace_json) ? $execution->tool_trace_json : [];

            return [
                'execution_id' => $execution->id,
                'ai_run_id' => $execution->ai_run_id,
                'agent_code' => $execution->agent?->code,
                'agent_name' => $execution->agent?->name,
                'status' => $execution->status,
                'output_text' => $execution->output_text,
                'tool_calls_count' => count($toolTraces),
                'tool_traces' => array_slice($toolTraces, 0, 20),
                'usage' => $execution->usageLog ? [
                    'provider' => $execution->usageLog->provider,
                    'model' => $execution->usageLog->model,
                    'input_units' => (int) $execution->usageLog->input_units,
                    'output_units' => (int) $execution->usageLog->output_units,
                    'estimated_cost_usd' => $execution->usageLog->estimated_cost_usd !== null
                        ? (float) $execution->usageLog->estimated_cost_usd
                        : null,
                ] : null,
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Dựng cây bước xử lý (Timeline Tree) từ Adapter đã đăng ký,
     * đồng thời nối thêm các bước thực tế từ bảng `ai_run_steps` & `tool_traces`.
     * =====================================================================
     * INPUT: SystemTaskRun $task, ?array $aiExecution.
     * OUTPUT: array<int, array<string, mixed>>|null.
     * SIDE EFFECT: đọc thêm ai_run_steps nếu CoreAi đang bật và có ai_run_id.
     */
    private function resolveTaskSteps(SystemTaskRun $task, ?array $aiExecution): ?array
    {
        $steps = $this->adapters->steps($task);
        $runtimeBranches = $this->collectAiRuntimeBranches($aiExecution);

        if ($steps === null) {
            return null;
        }

        if ($runtimeBranches === []) {
            return $steps;
        }

        foreach ($steps as &$step) {
            if (($step['id'] ?? '') === 'execute') {
                $existing = is_array($step['children'] ?? null) ? $step['children'] : [];
                $step['children'] = array_merge($existing, $runtimeBranches);
                break;
            }
        }
        unset($step);

        return $steps;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thu thập các nhánh con thực tế từ bảng `ai_run_steps` (CoreAi)
     * và `tool_traces` (AiAgentStudio) để gắn vào bước thực thi của Timeline Tree.
     * =====================================================================
     * INPUT: ?array $aiExecution. OUTPUT: array<int, array<string, mixed>>.
     * SIDE EFFECT: không.
     */
    private function collectAiRuntimeBranches(?array $aiExecution): array
    {
        if ($aiExecution === null) {
            return [];
        }

        $branches = [];
        $tz = (string) config('taskcenter.timezone', 'Asia/Ho_Chi_Minh');
        $aiRunId = $aiExecution['ai_run_id'] ?? null;

        if ($aiRunId && class_exists(\Modules\CoreAi\Models\AiRunStep::class)) {
            try {
                $runSteps = \Modules\CoreAi\Models\AiRunStep::query()
                    ->where('ai_run_id', $aiRunId)
                    ->orderBy('id')
                    ->limit(20)
                    ->get();

                foreach ($runSteps as $rs) {
                    $status = match ($rs->status) {
                        'ready' => 'done',
                        'running' => 'processing',
                        'failed' => 'error',
                        default => 'pending',
                    };

                    $latency = $rs->latency_ms !== null ? " ({$rs->latency_ms}ms)" : '';
                    $branches[] = [
                        'id' => 'ai-step-' . $rs->id,
                        'title' => 'Bước AI',
                        'value' => $rs->step_key . $latency,
                        'status' => $status,
                        'time' => $rs->created_at ? $rs->created_at->timezone($tz)->format('H:i:s d/m') : '',
                    ];
                }
            } catch (\Throwable) {
                // Bỏ qua an toàn nếu bảng chưa sẵn sàng.
            }
        }

        foreach (($aiExecution['tool_traces'] ?? []) as $idx => $trace) {
            if (! is_array($trace)) {
                continue;
            }
            $toolName = '';
            foreach (['tool_key', 'tool', 'name', 'sdk_name'] as $nameField) {
                $candidate = trim((string) ($trace[$nameField] ?? ''));
                if ($candidate !== '') {
                    $toolName = $candidate;
                    break;
                }
            }
            if ($toolName === '') {
                $toolName = 'tool_' . ($idx + 1);
            }

            $latency = isset($trace['latency_ms']) && is_numeric($trace['latency_ms'])
                ? ' (' . (int) $trace['latency_ms'] . 'ms)'
                : '';
            $isError = ! empty($trace['error']) || in_array((string) ($trace['status'] ?? ''), ['error', 'blocked', 'failed'], true);
            $time = '';
            if (! empty($trace['at'])) {
                try {
                    $time = \Carbon\CarbonImmutable::parse((string) $trace['at'])->timezone($tz)->format('H:i:s d/m');
                } catch (\Throwable) {
                    $time = '';
                }
            }

            $branches[] = [
                'id' => 'tool-trace-' . ($idx + 1),
                'title' => 'Gọi Tool',
                'value' => $toolName . $latency,
                'status' => $isError ? 'error' : 'done',
                'time' => $time,
            ];
        }

        return $branches;
    }
}
