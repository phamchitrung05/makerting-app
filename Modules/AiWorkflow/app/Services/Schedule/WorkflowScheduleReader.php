<?php

namespace Modules\AiWorkflow\Services\Schedule;

use Illuminate\Support\Collection;
use Modules\AiWorkflow\Enums\WorkflowNodeType;
use Modules\AiWorkflow\Enums\WorkflowStatus;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Models\AiWorkflowScheduleSlot;
use Modules\AiWorkflow\Models\AiWorkflowVersion;
use Modules\Core\Contracts\WorkflowNodeRegistryContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đọc lịch của quy trình từ phiên bản ĐÃ XUẤT BẢN, để bản
 * nháp đang sửa không làm đổi giờ chạy thật.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nhận bộ tính lịch.
 * - publishedVersions(): các phiên bản đang chạy có nguồn kích hoạt là lịch.
 * - configFromGraph(): lấy cấu hình lịch từ node Trigger của sơ đồ.
 * - hasAgentStep(): sơ đồ có bước AI Agent hay không.
 * - attachSummaries(): gắn tóm tắt lịch vào danh sách quy trình cho API.
 * - nodes(): lọc các node có cấu trúc hợp lệ.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): graph/phiên bản xuất bản → cấu hình và tóm tắt lịch.
 * =====================================================================
 */
class WorkflowScheduleReader
{
    /** INPUT: Bộ tính thời điểm chạy. OUTPUT: Dịch vụ đọc lịch sẵn sàng sử dụng. */
    public function __construct(private readonly WorkflowScheduleCalculator $calculator) {}

    /**
     * CHỨC NĂNG: Lấy phiên bản đang xuất bản của các quy trình chạy theo lịch, gồm cả quy trình đang tắt.
     * INPUT: ?list<int> $workflowIds giới hạn quy trình. OUTPUT: Collection theo thứ tự ID quy trình.
     *
     * @param  list<int>|null  $workflowIds
     * @return Collection<int, AiWorkflowVersion>
     */
    public function publishedVersions(?array $workflowIds = null): Collection
    {
        return AiWorkflowVersion::query()
            ->with('workflow')
            ->where('trigger_type', WorkflowDispatchInputDto::TRIGGER_SCHEDULE_CRON)
            ->when($workflowIds !== null, static fn ($query) => $query->whereIn('workflow_id', $workflowIds))
            ->whereHas('workflow', static function ($query): void {
                $query->where('status', WorkflowStatus::Published->value)
                    ->whereColumn('ai_workflows.published_version', 'ai_workflow_versions.version');
            })
            ->orderBy('workflow_id')
            ->get();
    }

    /**
     * CHỨC NĂNG: Đọc lịch trên Trigger lõi hoặc plugin qua registry. INPUT: ?array $graph. OUTPUT: ?WorkflowScheduleConfig.
     *
     * @param  array<string, mixed>|null  $graph
     */
    public function configFromGraph(?array $graph): ?WorkflowScheduleConfig
    {
        $nodeRegistry = app()->bound(WorkflowNodeRegistryContract::class) ? app(WorkflowNodeRegistryContract::class) : null;
        foreach ($this->nodes($graph) as $node) {
            $type = trim((string) ($node['type'] ?? ''));
            if ($nodeRegistry?->isTriggerType($type) ?? $type === WorkflowNodeType::Trigger->value) {
                return WorkflowScheduleConfig::fromTriggerData(is_array($node['data'] ?? null) ? $node['data'] : []);
            }
        }

        return null;
    }

    /**
     * CHỨC NĂNG: Sơ đồ có bước AI Agent không (bước này cần tài khoản đại diện quyền).
     * INPUT: Graph. OUTPUT: bool, bỏ khoảng trắng thừa của node.type.
     *
     * @param  array<string, mixed>|null  $graph
     */
    public function hasAgentStep(?array $graph): bool
    {
        foreach ($this->nodes($graph) as $node) {
            if (trim((string) ($node['type'] ?? '')) === WorkflowNodeType::AgentStep->value) {
                return true;
            }
        }

        return false;
    }

    /**
     * CHỨC NĂNG: Gắn `schedule_summary` (lịch, lần chạy tới, kết quả lần trước) cho từng quy trình chạy theo lịch.
     * INPUT: iterable<AiWorkflow>. SIDE EFFECT: đặt thuộc tính tạm trên model, không ghi DB.
     * OUTPUT: void; model đầu vào có thêm schedule_summary khi đã xuất bản lịch.
     *
     * @param  iterable<AiWorkflow>  $workflows
     */
    public function attachSummaries(iterable $workflows): void
    {
        $byId = collect($workflows)->keyBy('id');
        if ($byId->isEmpty()) {
            return;
        }

        $versions = $this->publishedVersions($byId->keys()->map(static fn ($id): int => (int) $id)->all());
        if ($versions->isEmpty()) {
            return;
        }

        $latestIds = AiWorkflowScheduleSlot::query()
            ->whereIn('workflow_id', $versions->pluck('workflow_id'))
            ->selectRaw('MAX(id) as id')
            ->groupBy('workflow_id')
            ->pluck('id');
        $lastSlots = AiWorkflowScheduleSlot::query()->whereIn('id', $latestIds)->get()->keyBy('workflow_id');

        foreach ($versions as $version) {
            $config = $this->configFromGraph($version->graph_json);
            if ($config === null) {
                continue;
            }

            /** @var AiWorkflow $workflow */
            $workflow = $byId->get($version->workflow_id);
            /** @var AiWorkflowScheduleSlot|null $last */
            $last = $lastSlots->get($version->workflow_id);

            $workflow->setAttribute('schedule_summary', [
                'label'       => $config->label(),
                'next_run_at' => $workflow->is_active ? $this->calculator->next($config, now())->toIso8601String() : null,
                'last_slot'   => $last === null ? null : [
                    'slot_at'      => $last->slot_at->toIso8601String(),
                    'status'       => $last->status->value,
                    'status_label' => $last->status->label(),
                    'status_color' => $last->status->color(),
                    'error'        => $last->error,
                ],
            ]);
        }
    }

    /**
     * CHỨC NĂNG: Trả các node hợp lệ của sơ đồ.
     * INPUT: Graph hoặc null. OUTPUT: Danh sách node dạng mảng.
     *
     * @param  array<string, mixed>|null  $graph
     * @return list<array<string, mixed>>
     */
    private function nodes(?array $graph): array
    {
        return array_values(array_filter(is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [], 'is_array'));
    }
}
