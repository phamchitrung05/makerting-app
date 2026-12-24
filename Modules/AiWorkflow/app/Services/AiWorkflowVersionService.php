<?php

namespace Modules\AiWorkflow\Services;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Modules\AiWorkflow\Enums\WorkflowStatus;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Models\AiWorkflowVersion;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Quản lý snapshot phiên bản bất biến (`ai_workflow_versions`)
 * và rollback an toàn cho `AiWorkflow`.
 * =====================================================================
 *
 * Bảo đảm mọi `ai_workflow_runs` đang đứng chờ ở bản `v1` luôn đọc đúng
 * bản vẽ `v1` bất kể Admin đang sửa bản nháp hoặc đã publish `v2`.
 * =====================================================================
 */
class AiWorkflowVersionService
{
    /**
     * Tạo một snapshot mới (tăng dần `version`) từ trạng thái hiện tại của Workflow.
     */
    public function publishSnapshot(
        AiWorkflow $workflow,
        ?int $userId = null,
        ?string $changeNote = null,
    ): AiWorkflowVersion {
        return DB::transaction(function () use ($workflow, $userId, $changeNote): AiWorkflowVersion {
            /** @var AiWorkflow $locked */
            $locked = AiWorkflow::query()->lockForUpdate()->findOrFail($workflow->id);

            $maxVersion = (int) AiWorkflowVersion::query()
                ->where('workflow_id', $locked->id)
                ->max('version');
            $nextVersion = $maxVersion + 1;

            $payload = [
                'name'                  => (string) $locked->name,
                'trigger_type'          => (string) $locked->trigger_type,
                'trigger_config_json'   => is_array($locked->trigger_config_json) ? $locked->trigger_config_json : null,
                'graph_json'            => is_array($locked->graph_json) ? $locked->graph_json : ['nodes' => [], 'edges' => []],
                'variables_schema_json' => is_array($locked->variables_schema_json) ? $locked->variables_schema_json : null,
                'settings_json'         => is_array($locked->settings_json) ? $locked->settings_json : null,
            ];

            $snapshot = AiWorkflowVersion::query()->create(array_merge($payload, [
                'workflow_id'  => $locked->id,
                'version'      => $nextVersion,
                'checksum'     => $this->computeChecksum($payload),
                'change_note'  => $changeNote !== null && trim($changeNote) !== '' ? trim($changeNote) : "Xuất bản phiên bản v{$nextVersion}",
                'published_by' => $userId ?? $locked->updated_by ?? $locked->created_by,
                'published_at' => now(),
            ]));

            $locked->update([
                'status'            => WorkflowStatus::Published->value,
                'published_version' => $nextVersion,
                'updated_by'        => $userId ?? $locked->updated_by,
            ]);

            return $snapshot;
        });
    }

    /**
     * Trả danh sách lịch sử phiên bản của 1 Workflow (mới nhất trước).
     *
     * @return Collection<int, AiWorkflowVersion>
     */
    public function listForWorkflow(AiWorkflow $workflow, int $limit = 50): Collection
    {
        return AiWorkflowVersion::query()
            ->where('workflow_id', $workflow->id)
            ->orderByDesc('version')
            ->limit(max(1, min(100, $limit)))
            ->get();
    }

    /**
     * Lấy đúng snapshot version mà 1 phiên chạy đang ghim.
     */
    public function findVersion(int $workflowId, int $version): ?AiWorkflowVersion
    {
        return AiWorkflowVersion::query()
            ->where('workflow_id', $workflowId)
            ->where('version', $version)
            ->first();
    }

    /**
     * Khôi phục Workflow về nội dung `$targetVersion` dưới dạng một phiên bản mới
     * (append-only, không ghi đè version cũ đang được các phiên chạy trước ghim).
     *
     * @throws ModelNotFoundException
     */
    public function rollback(AiWorkflow $workflow, int $targetVersion, ?int $userId = null): AiWorkflow
    {
        return DB::transaction(function () use ($workflow, $targetVersion, $userId): AiWorkflow {
            /** @var AiWorkflow $locked */
            $locked = AiWorkflow::query()->lockForUpdate()->findOrFail($workflow->id);

            /** @var AiWorkflowVersion|null $target */
            $target = AiWorkflowVersion::query()
                ->where('workflow_id', $locked->id)
                ->where('version', $targetVersion)
                ->first();

            if ($target === null) {
                throw (new ModelNotFoundException())->setModel(AiWorkflowVersion::class, [$targetVersion]);
            }

            $locked->update([
                'name'                  => $target->name,
                'trigger_type'          => $target->trigger_type,
                'trigger_config_json'   => $target->trigger_config_json,
                'graph_json'            => $target->graph_json,
                'variables_schema_json' => $target->variables_schema_json,
                'settings_json'         => $target->settings_json,
                'updated_by'            => $userId ?? $locked->updated_by,
            ]);

            $this->publishSnapshot(
                $locked->fresh(),
                $userId,
                "Khôi phục (rollback) từ phiên bản v{$targetVersion}",
            );

            return $locked->fresh();
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function computeChecksum(array $payload): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return hash('sha256', $json === false ? '' : $json);
    }
}
