<?php

namespace Modules\AiWorkflow\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Enums\WorkflowStatus;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Models\AiWorkflowVersion;
use Modules\AiWorkflow\Services\Graph\WorkflowGraphValidator;
use Modules\AiWorkflow\Services\Schedule\WorkflowScheduleReader;
use Modules\Core\DTOs\WorkflowDispatchInputDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service xử lý nghiệp vụ CRUD, nhân bản, kiểm định,
 * xuất bản (`publish`) và lưu trữ (`archive`) cho `AiWorkflow`.
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(), statusCounts(), create(), update(): nhận phụ thuộc, thống kê và lưu bản nháp.
 * - publish(), archive(), duplicate(), delete(): quản lý vòng đời workflow.
 * - normalizeCode(), ensureUniqueCode(): chuẩn hóa và bảo đảm mã không trùng.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): dữ liệu/model → model hoặc lỗi kiểm định; có thao tác DB.
 * =====================================================================
 */
class AiWorkflowService
{
    /** INPUT: Validator, dịch vụ phiên bản và đọc lịch. OUTPUT: Dịch vụ quản lý workflow. */
    public function __construct(
        private readonly WorkflowGraphValidator $validator,
        private readonly AiWorkflowVersionService $versionService,
        private readonly WorkflowScheduleReader $scheduleReader,
    ) {}

    /**
     * Thống kê KPI nhanh theo trạng thái quy trình & số phiên đang chờ khách.
     * INPUT: Không có. OUTPUT: Số lượng workflow/phiên đang chờ.
     *
     * @return array{all: int, published: int, draft: int, archived: int, waiting_runs: int}
     */
    public function statusCounts(): array
    {
        $row = AiWorkflow::query()
            ->selectRaw('COUNT(*) as total_all')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as published_count', [WorkflowStatus::Published->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as draft_count', [WorkflowStatus::Draft->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as archived_count', [WorkflowStatus::Archived->value])
            ->first();

        $waitingRuns = AiWorkflowRun::query()
            ->whereIn('status', [
                WorkflowRunStatus::WaitingInput->value,
                WorkflowRunStatus::WaitingApproval->value,
            ])
            ->where('is_sandbox', false)
            ->count();

        return [
            'all'          => (int) ($row?->total_all ?? 0),
            'published'    => (int) ($row?->published_count ?? 0),
            'draft'        => (int) ($row?->draft_count ?? 0),
            'archived'     => (int) ($row?->archived_count ?? 0),
            'waiting_runs' => (int) $waitingRuns,
        ];
    }

    /**
     * INPUT: Dữ liệu tạo và người dùng. OUTPUT: Workflow draft; SIDE EFFECT: tạo bản ghi DB.
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, ?int $userId = null): AiWorkflow
    {
        $code = $this->normalizeCode((string) ($data['code'] ?? ''), (string) ($data['name'] ?? 'workflow'));

        return AiWorkflow::query()->create([
            'code'                  => $this->ensureUniqueCode($code),
            'name'                  => trim((string) $data['name']),
            'description'           => isset($data['description']) ? trim((string) $data['description']) : null,
            'module_scope'          => (string) ($data['module_scope'] ?? 'general'),
            'trigger_type'          => (string) ($data['trigger_type'] ?? 'inbox_message'),
            'trigger_config_json'   => is_array($data['trigger_config_json'] ?? null) ? $data['trigger_config_json'] : null,
            'graph_json'            => is_array($data['graph_json'] ?? null) ? $data['graph_json'] : ['nodes' => [], 'edges' => []],
            'variables_schema_json' => is_array($data['variables_schema_json'] ?? null) ? $data['variables_schema_json'] : null,
            'settings_json'         => is_array($data['settings_json'] ?? null) ? $data['settings_json'] : null,
            'status'                => WorkflowStatus::Draft->value,
            'published_version'     => null,
            'is_system'             => false,
            'is_active'             => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
            'created_by'            => $userId,
            'updated_by'            => $userId,
        ]);
    }

    /**
     * Cập nhật bản nháp; bỏ qua module_scope/trigger_type null hoặc rỗng để giữ ràng buộc NOT NULL.
     * INPUT: Workflow, dữ liệu cập nhật và người dùng. OUTPUT: Model mới; SIDE EFFECT: ghi bản nháp vào DB.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(AiWorkflow $workflow, array $data, ?int $userId = null): AiWorkflow
    {
        $attributes = ['updated_by' => $userId];

        foreach (['name', 'description', 'module_scope', 'trigger_type'] as $field) {
            if (array_key_exists($field, $data)) {
                if (in_array($field, ['module_scope', 'trigger_type'], true)
                    && ($data[$field] === null || trim((string) $data[$field]) === '')) {
                    continue;
                }
                $attributes[$field] = $data[$field] !== null ? trim((string) $data[$field]) : null;
            }
        }

        foreach (['trigger_config_json', 'graph_json', 'variables_schema_json', 'settings_json'] as $jsonField) {
            if (array_key_exists($jsonField, $data)) {
                $attributes[$jsonField] = is_array($data[$jsonField]) ? $data[$jsonField] : null;
            }
        }

        if (array_key_exists('is_active', $data)) {
            $attributes['is_active'] = (bool) $data['is_active'];
        }

        $workflow->update($attributes);

        return $workflow->fresh();
    }

    /**
     * Kiểm định một lần, gồm nguồn lịch ở cấp workflow, rồi xuất bản snapshot bất biến.
     * INPUT: Workflow, người dùng và ghi chú. OUTPUT: Phiên bản mới; SIDE EFFECT: service phiên bản ghi DB.
     *
     * @throws ValidationException
     */
    public function publish(AiWorkflow $workflow, ?int $userId = null, ?string $changeNote = null): AiWorkflowVersion
    {
        $graph = $workflow->graph_json;
        if (is_array($graph) && $graph !== []) {
            // Chỉ thêm ngữ cảnh kiểm định vào bản sao, không đổi graph lưu trong snapshot.
            $graph['trigger_type'] = $workflow->trigger_type;
        }
        $errors = $this->validator->validateForPublish($graph);
        if ($errors === []
            && $workflow->trigger_type === WorkflowDispatchInputDto::TRIGGER_SCHEDULE_CRON
            && $this->scheduleReader->configFromGraph($workflow->graph_json) === null) {
            $errors[] = ['node_id' => null, 'edge_id' => null, 'code' => 'invalid_schedule', 'message' => 'Node Kích hoạt chưa có lịch chạy hợp lệ.'];
        }
        if ($errors !== []) {
            $messages = array_map(
                static fn (array $e): string => ($e['node_id'] !== null ? "[{$e['node_id']}] " : '') . $e['message'],
                $errors,
            );

            throw ValidationException::withMessages([
                'graph_json'        => $messages,
                'validation_errors' => $errors,
            ]);
        }

        return $this->versionService->publishSnapshot($workflow, $userId, $changeNote);
    }

    /** INPUT: Workflow và người dùng. OUTPUT: Model mới; SIDE EFFECT: tắt và lưu trữ workflow. */
    public function archive(AiWorkflow $workflow, ?int $userId = null): AiWorkflow
    {
        $workflow->update([
            'status'     => WorkflowStatus::Archived->value,
            'is_active'  => false,
            'updated_by' => $userId,
        ]);

        return $workflow->fresh();
    }

    /** INPUT: Workflow gốc và người tạo. OUTPUT: Bản sao draft, tên không quá 191 ký tự; TRANSACTION: tạo bản sao. */
    public function duplicate(AiWorkflow $workflow, ?int $userId = null): AiWorkflow
    {
        return DB::transaction(function () use ($workflow, $userId): AiWorkflow {
            $copyCode = $this->ensureUniqueCode(substr($workflow->code, 0, 68) . '_copy');

            return AiWorkflow::query()->create([
                'code'                  => $copyCode,
                'name'                  => mb_substr($workflow->name, 0, 180) . ' (Bản sao)',
                'description'           => $workflow->description,
                'module_scope'          => $workflow->module_scope,
                'trigger_type'          => $workflow->trigger_type,
                'trigger_config_json'   => $workflow->trigger_config_json,
                'graph_json'            => $workflow->graph_json,
                'variables_schema_json' => $workflow->variables_schema_json,
                'settings_json'         => $workflow->settings_json,
                'status'                => WorkflowStatus::Draft->value,
                'published_version'     => null,
                'is_system'             => false,
                'is_active'             => false,
                'created_by'            => $userId,
                'updated_by'            => $userId,
            ]);
        });
    }

    /**
     * Khóa workflow rồi kiểm tra phiên chạy và xóa mềm trong cùng transaction.
     * INPUT: Workflow. OUTPUT: void hoặc ValidationException; TRANSACTION: khóa, kiểm tra và xóa mềm.
     *
     * @throws ValidationException
     */
    public function delete(AiWorkflow $workflow): void
    {
        DB::transaction(function () use ($workflow): void {
            $lockedWorkflow = AiWorkflow::query()->lockForUpdate()->findOrFail($workflow->id);
            if ($lockedWorkflow->is_system) {
                throw ValidationException::withMessages([
                    'workflow' => ['Không thể xóa quy trình mặc định của hệ thống.'],
                ]);
            }

            $hasActiveRuns = AiWorkflowRun::query()
                ->where('workflow_id', $lockedWorkflow->id)
                ->active()
                ->where('is_sandbox', false)
                ->lockForUpdate()
                ->first(['id']) !== null;

            if ($hasActiveRuns) {
                throw ValidationException::withMessages([
                    'workflow' => ['Quy trình đang có phiên chạy chưa kết thúc. Vui lòng tạm dừng/lưu trữ hoặc hủy phiên chạy trước khi xóa.'],
                ]);
            }

            $lockedWorkflow->delete();
        });
    }

    /** INPUT: Mã thô và tên dự phòng. OUTPUT: Slug tối đa 72 ký tự. */
    private function normalizeCode(string $rawCode, string $fallbackName): string
    {
        $source = trim($rawCode) !== '' ? $rawCode : $fallbackName;
        $slug = Str::slug($source, '_');

        return substr($slug !== '' ? $slug : 'workflow', 0, 72);
    }

    /** INPUT: Mã cơ sở. OUTPUT: Mã không trùng kể cả bản ghi đã xóa mềm; chỉ đọc DB. */
    private function ensureUniqueCode(string $base): string
    {
        $candidate = $base;
        $suffix = 1;

        while (AiWorkflow::withTrashed()->where('code', $candidate)->exists()) {
            $suffix++;
            $candidate = substr($base, 0, 70) . '_' . $suffix;
        }

        return $candidate;
    }
}
