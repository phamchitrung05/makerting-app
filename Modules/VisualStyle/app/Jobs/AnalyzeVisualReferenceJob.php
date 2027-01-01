<?php

namespace Modules\VisualStyle\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\DTOs\TaskProgressUpdateDto;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Services\VisualStyleAnalyzerService;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đo bảng màu hoặc giải mã DNA V2 cho một chất liệu
 * (`AnalyzeVisualReferenceJob`) chạy tách khỏi HTTP request.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): Chọn hàng đợi và số lần thử tối đa.
 * - handle(): Phân tích và cập nhật tiến trình.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Mã chất liệu, tùy chọn thiết kế, mã tác vụ, người tạo và giới hạn số lần thử.
 * - OUTPUT: Trạng thái tác vụ và kết quả phân tích trong kho.
 * =====================================================================
 */
class AnalyzeVisualReferenceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 300;

    /**
     * CHỨC NĂNG: Chọn hàng đợi và giới hạn số lần thử cho từng job.
     * INPUT: Thông tin ảnh, tác vụ và số lần thử tùy chọn.
     * OUTPUT: Job mặc định thử tối đa hai lần, kể cả khi giải tuần tự job cũ.
     */
    public function __construct(
        public readonly int $visualReferenceId,
        public readonly ?string $designType = null,
        public readonly ?string $taskRunId = null,
        public readonly ?int $initiatedBy = null,
        ?int $maxAttempts = null,
    ) {
        if ($maxAttempts !== null) {
            $this->tries = $maxAttempts;
        }

        $this->onQueue((string) config('visualstyle.analysis.queue', 'ai-agent'));
    }

    /**
     * CHỨC NĂNG: Đo màu hoặc giải mã DNA và cập nhật tiến trình.
     * INPUT: Bộ phân tích và dịch vụ tiến trình. OUTPUT: Không trả về.
     * SIDE EFFECT: Cập nhật trạng thái và kết quả, giữ nguyên bảng màu đã thu hồi.
     * EXCEPTION/TRANSACTION: Dịch vụ phân tích ghi trong giao dịch, lỗi ném lại cho hàng đợi.
     */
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

        $isPalette = $ref->ingredient_category === VisualIngredientCategory::ColorPalette->value;
        if ($isPalette && $ref->status === VisualReference::STATUS_REVOKED) {
            if ($this->taskRunId) {
                $tracker->fail($this->taskRunId, 'reference_revoked', 'Bảng màu đã bị thu hồi.');
            }

            return;
        }
        if ($this->taskRunId) {
            $tracker->start($this->taskRunId);
            $tracker->progress($this->taskRunId, new TaskProgressUpdateDto(20, $isPalette
                ? 'Đo bảng màu' : 'Đang đo màu & hash bằng Python Engine...'));
        }

        try {
            if (! $isPalette) {
                $ref->update(['status' => VisualReference::STATUS_ANALYZING]);
            }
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
            VisualReference::query()->whereKey($ref->id)->where('revision', $ref->revision)
                ->where('status', '!=', VisualReference::STATUS_REVOKED)
                ->update(['status' => VisualReference::STATUS_FAILED]);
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
