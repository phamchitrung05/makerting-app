<?php

namespace Modules\VisualStyle\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\DTOs\TaskProgressUpdateDto;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Services\VisualStyleAnalyzerService;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Queue Job giải mã 8 DNA V2 cho 1 `VisualReference`
 * (`AnalyzeVisualReferenceJob`) chạy tách khỏi HTTP request.
 * =====================================================================
 */
class AnalyzeVisualReferenceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 300;

    /** CHỨC NĂNG: Nhận tham số tác vụ và chọn hàng đợi. */
    public function __construct(
        public readonly int $visualReferenceId,
        public readonly ?string $designType = null,
        public readonly ?string $taskRunId = null,
        public readonly ?int $initiatedBy = null,
    ) {
        $this->onQueue((string) config('visualstyle.analysis.queue', 'ai-agent'));
    }

    /** CHỨC NĂNG: Phân tích DNA của ảnh và cập nhật tiến trình. */
    public function handle(
        VisualStyleAnalyzerService $analyzer,
        TaskTrackerContract $tracker,
    ): void {
        $ref = VisualReference::query()->find($this->visualReferenceId);
        if ($ref === null) {
            if ($this->taskRunId) {
                $tracker->fail($this->taskRunId, 'reference_not_found', "Không tìm thấy VisualReference #{$this->visualReferenceId}.");
            }

            return;
        }

        if ($this->taskRunId) {
            $tracker->start($this->taskRunId);
            $tracker->progress($this->taskRunId, new TaskProgressUpdateDto(20, 'Đang đo màu & hash bằng Python Engine...'));
        }

        try {
            $ref->update(['status' => VisualReference::STATUS_ANALYZING]);
            $analysis = $analyzer->analyzeReferenceV2(
                reference: $ref,
                designType: $this->designType,
                userId: $this->initiatedBy,
            );

            if ($this->taskRunId) {
                $tracker->complete($this->taskRunId, [
                    'visual_reference_id' => $ref->id,
                    'analysis_id'         => $analysis->id,
                    'is_stale'            => (bool) $analysis->is_stale,
                    'confidence'          => $analysis->confidence,
                ]);
            }
        } catch (Throwable $e) {
            $ref->update(['status' => VisualReference::STATUS_FAILED]);
            if ($this->taskRunId) {
                try {
                    $tracker->fail($this->taskRunId, 'analyze_v2_failed', $e->getMessage());
                } catch (Throwable) {
                    // Tránh nuốt ngoại lệ gốc nếu tracker gặp sự cố ghi DB
                }
            }

            throw $e;
        }
    }
}
