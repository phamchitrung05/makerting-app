<?php

namespace Modules\AiWorkflow\Services\Engine;

use Illuminate\Support\Facades\DB;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Models\AiWorkflowRun;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chốt gác chống ghi đè phiên `AiWorkflowRun` đã bị hủy
 * (`WorkflowRunCancellationGuard`).
 * =====================================================================
 *
 * Ngăn phiên đã bị `WorkflowDispatcherService::cancelActiveRuns()` chuyển sang
 * `cancelled` tự sống lại khi `WorkflowGraphRunner` hoàn tất gọi AI.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - isCancelled(AiWorkflowRun $run): đọc cột `status` mới nhất từ DB để kiểm tra hủy.
 * - updateUnlessCancelled(AiWorkflowRun $run, array $attributes): khóa dòng bằng
 *   `lockForUpdate()` trong transaction và chỉ cập nhật khi phiên chưa bị hủy.
 * =====================================================================
 */
class WorkflowRunCancellationGuard
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra trạng thái mới nhất trong DB của phiên có phải `cancelled` không.
     * =====================================================================
     * INPUT : AiWorkflowRun $run — phiên cần kiểm tra.
     * OUTPUT: bool — `true` nếu cột `status` mới nhất trong DB là `cancelled`.
     * SIDE EFFECT: Truy vấn đọc cột `status` trên bảng `ai_workflow_runs`.
     * =====================================================================
     */
    public function isCancelled(AiWorkflowRun $run): bool
    {
        $latestStatus = AiWorkflowRun::query()
            ->whereKey($run->id)
            ->value('status');

        return $latestStatus === WorkflowRunStatus::Cancelled->value;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cập nhật phiên chạy trong transaction trừ khi phiên đã bị hủy.
     * =====================================================================
     * INPUT :
     * - AiWorkflowRun $run: model phiên chạy cần cập nhật.
     * - array<string, mixed> $attributes: các cột cần ghi.
     * OUTPUT: bool — `false` nếu phiên đã `cancelled` (không ghi gì); `true` nếu đã cập nhật.
     * SIDE EFFECT: Ghi bảng `ai_workflow_runs` khi trạng thái hiện tại khác `cancelled`.
     * EXCEPTION/TRANSACTION: Chạy trong `DB::transaction` kèm `lockForUpdate()`.
     * =====================================================================
     */
    public function updateUnlessCancelled(AiWorkflowRun $run, array $attributes): bool
    {
        return (bool) DB::transaction(function () use ($run, $attributes): bool {
            $latestStatus = AiWorkflowRun::query()
                ->whereKey($run->id)
                ->lockForUpdate()
                ->value('status');

            if ($latestStatus === null || $latestStatus === WorkflowRunStatus::Cancelled->value) {
                return false;
            }

            $run->update($attributes);

            return true;
        });
    }
}
