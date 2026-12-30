<?php

namespace Modules\VisualStyle\Services\Exploration;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\DTOs\TaskProgressUpdateDto;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\VisualStyle\Enums\VisualExplorationPackStatus;
use Modules\VisualStyle\Enums\VisualExplorationVariantStatus;
use Modules\VisualStyle\Jobs\GenerateVisualExplorationVariantJob;
use Modules\VisualStyle\Models\VisualExplorationPack;
use Modules\VisualStyle\Models\VisualExplorationVariant;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Điều phối "làn" chạy song song cho bộ phương án
 * (`VisualExplorationPack`): mở làn, giành biến thể nguyên tử, chốt kết
 * quả có điều kiện chống job cũ, báo tiến độ, xử lý hủy và chốt pack.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - startLanes()          : mở `min(max_concurrency, total)` làn sau commit.
 * - advanceLane()         : báo tiến độ, đi tiếp biến thể kế hoặc chốt pack.
 * - releaseCancelled()    : nhả biến thể bị hủy về Ready/Planned và chốt pack.
 * - settleVariant()       : update biến thể có điều kiện `generating` + đúng `task_run_id`.
 * - findTaskRun()         : lấy `SystemTaskRun` an toàn không ném ngoại lệ.
 * - claimNextAndDispatch(): giành 1 biến thể `queued -> generating` và dispatch job.
 * - reportProgress()      : tính % và gửi message `Đã xử lý x/n ảnh`.
 * - finalizePackIfDone()  : khóa pack, chốt trạng thái đúng 1 lần và báo TaskCenter.
 * - countStatuses()       : đếm số biến thể theo từng trạng thái.
 * =====================================================================
 */
class VisualExplorationLaneCoordinator
{
    /** CHỨC NĂNG: Nhận các dịch vụ phụ thuộc qua DI. */
    public function __construct(
        private readonly TaskTrackerContract $taskTracker,
        private readonly Dispatcher $dispatcher,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi động tối đa `min(max_concurrency, targetCount)` làn sau commit.
     * =====================================================================
     * INPUT : int $packId, string $taskRunId, int $targetCount.
     * OUTPUT: void.
     * SIDE EFFECT: start task (nếu đang queued), giành variant và dispatch job.
     * =====================================================================
     */
    public function startLanes(int $packId, string $taskRunId, int $targetCount): void
    {
        $taskRun = $this->findTaskRun($taskRunId);
        if ($taskRun !== null && $taskRun->status === SystemTaskRun::STATUS_QUEUED) {
            $this->taskTracker->start($taskRunId);
        }

        $lanes = min(max(1, (int) config('visualstyle.exploration.max_concurrency', 2)), max(0, $targetCount));
        if ($lanes === 0) {
            $this->finalizePackIfDone($packId, $taskRunId);

            return;
        }

        for ($i = 0; $i < $lanes; $i++) {
            if (! $this->claimNextAndDispatch($packId, $taskRunId)) {
                $this->finalizePackIfDone($packId, $taskRunId);

                return;
            }
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Báo tiến độ sau khi 1 biến thể hoàn tất rồi đi tiếp làn hoặc chốt pack.
     * =====================================================================
     * INPUT : int $packId, string $taskRunId.
     * OUTPUT: void.
     * SIDE EFFECT: cập nhật tiến độ TaskCenter, dispatch job kế tiếp hoặc chốt pack.
     * =====================================================================
     */
    public function advanceLane(int $packId, string $taskRunId): void
    {
        $this->reportProgress($packId, $taskRunId);

        $taskRun = $this->findTaskRun($taskRunId);
        if ($taskRun !== null && $taskRun->status === SystemTaskRun::STATUS_CANCELLED) {
            $this->releaseCancelled($packId, $taskRunId, null);

            return;
        }

        $active = VisualExplorationPack::query()
            ->whereKey($packId)
            ->where('status', VisualExplorationPackStatus::Generating->value)
            ->where('task_run_id', $taskRunId)
            ->exists();

        if ($active && ! $this->claimNextAndDispatch($packId, $taskRunId)) {
            $this->finalizePackIfDone($packId, $taskRunId);
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Khi task đã bị hủy, trả biến thể đang chạy/chờ về `Ready`
     * (nếu còn `media_asset_id`) hoặc `Planned`, rồi chốt pack mà không đổi task.
     * =====================================================================
     * INPUT : int $packId, string $taskRunId, ?int $currentVariantId.
     * OUTPUT: void.
     * SIDE EFFECT: cập nhật trạng thái các biến thể và chốt pack nếu hết làn.
     * =====================================================================
     */
    public function releaseCancelled(int $packId, string $taskRunId, ?int $currentVariantId = null): void
    {
        DB::transaction(function () use ($packId, $taskRunId, $currentVariantId): void {
            $lockedPack = VisualExplorationPack::query()->whereKey($packId)->lockForUpdate()->first();
            if ($lockedPack === null || $lockedPack->task_run_id !== $taskRunId) {
                return;
            }

            $scope = static function ($query) use ($packId, $currentVariantId): void {
                $query->where('pack_id', $packId)->where(function ($sub) use ($currentVariantId): void {
                    $sub->where('status', VisualExplorationVariantStatus::Queued->value);
                    if ($currentVariantId !== null) {
                        $sub->orWhere(fn ($cur) => $cur->where('id', $currentVariantId)
                            ->where('status', VisualExplorationVariantStatus::Generating->value));
                    }
                });
            };

            VisualExplorationVariant::query()->tap($scope)->whereNotNull('media_asset_id')
                ->update(['status' => VisualExplorationVariantStatus::Ready->value]);
            VisualExplorationVariant::query()->tap($scope)->whereNull('media_asset_id')
                ->update(['status' => VisualExplorationVariantStatus::Planned->value]);
        });

        $this->finalizePackIfDone($packId, $taskRunId);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chốt kết quả biến thể có điều kiện — chỉ update khi biến thể
     * còn `generating` VÀ pack của nó khớp `task_run_id` hiện tại.
     * =====================================================================
     * INPUT : int $variantId, string $taskRunId, array<string, mixed> $attributes.
     * OUTPUT: bool (true nếu cập nhật đúng 1 dòng).
     * SIDE EFFECT: UPDATE có điều kiện trên bảng `visual_exploration_variants`.
     * =====================================================================
     *
     * @param  array<string, mixed>  $attributes
     */
    public function settleVariant(int $variantId, string $taskRunId, array $attributes): bool
    {
        $affected = VisualExplorationVariant::query()
            ->where('id', $variantId)
            ->where('status', VisualExplorationVariantStatus::Generating->value)
            ->whereIn('pack_id', static function ($sub) use ($taskRunId): void {
                $sub->select('id')
                    ->from('visual_exploration_packs')
                    ->where('task_run_id', $taskRunId);
            })
            ->update($attributes);

        return $affected === 1;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy bản ghi SystemTaskRun an toàn (trả null nếu không tồn tại).
     * =====================================================================
     * INPUT : string $taskRunId. OUTPUT: ?SystemTaskRun. SIDE EFFECT: không.
     * =====================================================================
     */
    public function findTaskRun(string $taskRunId): ?SystemTaskRun
    {
        try {
            return $this->taskTracker->get($taskRunId);
        } catch (ModelNotFoundException) {
            return null;
        }
    }

    /** Giành nguyên tử 1 biến thể `queued -> generating` và dispatch; nếu dispatch lỗi thì đánh Failed rồi thử kế tiếp. */
    private function claimNextAndDispatch(int $packId, string $taskRunId): bool
    {
        while (true) {
            $candidate = VisualExplorationVariant::query()
                ->where('pack_id', $packId)
                ->where('status', VisualExplorationVariantStatus::Queued->value)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->first(['id']);

            if ($candidate === null) {
                return false;
            }

            $affected = VisualExplorationVariant::query()
                ->where('id', $candidate->id)
                ->where('status', VisualExplorationVariantStatus::Queued->value)
                ->update(['status' => VisualExplorationVariantStatus::Generating->value]);

            if ($affected !== 1) {
                continue;
            }

            try {
                $this->dispatcher->dispatch(new GenerateVisualExplorationVariantJob((int) $candidate->id, $taskRunId));

                return true;
            } catch (Throwable $e) {
                $settled = $this->settleVariant((int) $candidate->id, $taskRunId, [
                    'status'        => VisualExplorationVariantStatus::Failed->value,
                    'error_message' => 'Không đưa được vào hàng đợi tạo ảnh.',
                ]);

                Log::warning('VisualExploration failed to dispatch variant job', [
                    'pack_id'     => $packId,
                    'variant_id'  => (int) $candidate->id,
                    'task_run_id' => $taskRunId,
                    'error'       => $e->getMessage(),
                ]);

                if ($settled) {
                    $this->reportProgress($packId, $taskRunId);
                }
            }
        }
    }

    /** Tính % tiến độ lượt chạy hiện tại và báo message `Đã xử lý x/n ảnh` lên TaskCenter. */
    private function reportProgress(int $packId, string $taskRunId): void
    {
        $taskRun = $this->findTaskRun($taskRunId);
        if ($taskRun === null || ! $taskRun->isActive()) {
            return;
        }

        $meta = is_array($taskRun->meta_json) ? $taskRun->meta_json : [];
        $targetIds = is_array($meta['target_ids'] ?? null)
            ? array_values(array_filter(array_map('intval', $meta['target_ids']), static fn (int $id): bool => $id > 0))
            : [];
        $total = (int) ($meta['total'] ?? count($targetIds));
        if ($total <= 0) {
            return;
        }

        $counts = $this->countStatuses($packId, $targetIds);
        $done = max(0, min($total, $total - ($counts['queued'] + $counts['generating'])));

        $this->taskTracker->progress($taskRunId, new TaskProgressUpdateDto(
            progress: (int) min(100, round(($done * 100) / $total)),
            message: "Đã xử lý {$done}/{$total} ảnh",
            meta: [
                'completed' => $done,
                'succeeded' => $counts['ready'],
                'failed'    => $counts['failed'],
                'total'     => $total,
            ],
        ));
    }

    /** Khóa pack, chốt trạng thái đúng 1 lần khi hết `queued`/`generating`, rồi báo TaskCenter sau commit. */
    private function finalizePackIfDone(int $packId, string $taskRunId): void
    {
        $summary = DB::transaction(function () use ($packId, $taskRunId): ?array {
            $lockedPack = VisualExplorationPack::query()->whereKey($packId)->lockForUpdate()->first();
            if (
                $lockedPack === null
                || $lockedPack->status !== VisualExplorationPackStatus::Generating
                || $lockedPack->task_run_id !== $taskRunId
            ) {
                return null;
            }

            $counts = $this->countStatuses($packId);
            if (($counts['queued'] + $counts['generating']) > 0) {
                return null;
            }

            $finalStatus = match (true) {
                $counts['ready'] > 0 && $counts['failed'] > 0  => VisualExplorationPackStatus::Partial,
                $counts['ready'] === 0 && $counts['failed'] > 0 => VisualExplorationPackStatus::Failed,
                $counts['ready'] > 0                           => VisualExplorationPackStatus::Ready,
                default                                        => VisualExplorationPackStatus::Planned,
            };

            $lockedPack->update(['status' => $finalStatus]);

            $firstError = $finalStatus === VisualExplorationPackStatus::Failed
                ? VisualExplorationVariant::query()
                    ->where('pack_id', $packId)
                    ->where('status', VisualExplorationVariantStatus::Failed->value)
                    ->whereNotNull('error_message')
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->value('error_message')
                : null;

            return [
                'status'      => $finalStatus,
                'counts'      => $counts,
                'first_error' => is_string($firstError) ? $firstError : null,
            ];
        });

        if ($summary === null) {
            return;
        }

        $taskRun = $this->findTaskRun($taskRunId);
        if ($taskRun === null || $taskRun->status === SystemTaskRun::STATUS_CANCELLED || $taskRun->isFinished()) {
            return;
        }

        $meta = [
            'pack_status'   => $summary['status']->value,
            'ready_count'   => $summary['counts']['ready'],
            'failed_count'  => $summary['counts']['failed'],
            'planned_count' => $summary['counts']['planned'],
        ];

        match ($summary['status']) {
            VisualExplorationPackStatus::Partial => $this->taskTracker->partial($taskRunId, $meta),
            VisualExplorationPackStatus::Failed  => $this->taskTracker->fail(
                $taskRunId,
                'visual_exploration_failed',
                $summary['first_error'] ?: 'Tất cả phương án đều tạo ảnh thất bại.',
            ),
            default => $this->taskTracker->complete($taskRunId, $meta),
        };
    }

    /** Đếm số biến thể theo từng trạng thái của pack (hoặc tập ID chỉ định). */
    private function countStatuses(int $packId, array $variantIds = []): array
    {
        $query = VisualExplorationVariant::query()->toBase()->where('pack_id', $packId);
        if ($variantIds !== []) {
            $query->whereIn('id', $variantIds);
        }

        $rows = $query->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'planned'    => (int) ($rows[VisualExplorationVariantStatus::Planned->value] ?? 0),
            'queued'     => (int) ($rows[VisualExplorationVariantStatus::Queued->value] ?? 0),
            'generating' => (int) ($rows[VisualExplorationVariantStatus::Generating->value] ?? 0),
            'ready'      => (int) ($rows[VisualExplorationVariantStatus::Ready->value] ?? 0),
            'failed'     => (int) ($rows[VisualExplorationVariantStatus::Failed->value] ?? 0),
        ];
    }
}
