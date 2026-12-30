<?php

namespace Modules\VisualStyle\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\VisualStyle\Models\VisualPinterestBoard;
use Modules\VisualStyle\Services\Ingredients\PinterestBoardSyncService;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Queue Job đồng bộ Pin mới từ 1 Board Pinterest cá nhân
 * vào ngăn chất liệu đã ánh xạ ở chế độ **0đ LLM** (`SyncPinterestBoardPinsJob`).
 * =====================================================================
 */
class SyncPinterestBoardPinsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 300;

    /** CHỨC NĂNG: Nhận tham số tác vụ và chọn hàng đợi. */
    public function __construct(
        public readonly int $pinterestBoardId,
        public readonly ?string $taskRunId = null,
        public readonly ?int $maxPins = null,
        public readonly ?int $initiatedBy = null,
    ) {
        $this->onQueue((string) config('visualstyle.analysis.queue', 'ai-agent'));
    }

    /** CHỨC NĂNG: Đồng bộ Pin của Board và cập nhật tiến trình. */
    public function handle(
        PinterestBoardSyncService $syncService,
        TaskTrackerContract $tracker,
    ): void {
        $board = VisualPinterestBoard::query()->with('connection')->find($this->pinterestBoardId);
        if ($board === null) {
            if ($this->taskRunId) {
                $tracker->fail($this->taskRunId, 'board_not_found', "Không tìm thấy Board Pinterest #{$this->pinterestBoardId}.");
            }

            return;
        }

        if ($this->taskRunId) {
            $tracker->start($this->taskRunId);
        }

        try {
            $summary = $syncService->syncBoardPins(
                board: $board,
                taskRunId: $this->taskRunId,
                maxPins: $this->maxPins,
                userId: $this->initiatedBy,
            );

            if ($this->taskRunId) {
                $tracker->complete($this->taskRunId, $summary);
            }
        } catch (Throwable $e) {
            if ($this->taskRunId) {
                try {
                    $tracker->fail($this->taskRunId, 'pinterest_sync_failed', $e->getMessage());
                } catch (Throwable) {
                    // Tránh nuốt ngoại lệ gốc
                }
            }

            throw $e;
        }
    }
}
