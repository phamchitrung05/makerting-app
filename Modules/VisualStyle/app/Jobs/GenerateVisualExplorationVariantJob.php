<?php

namespace Modules\VisualStyle\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\VisualStyle\Services\Exploration\VisualExplorationGenerationService;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Queue Job sinh đúng 1 ảnh cho 1 biến thể trong bộ
 * phương án phối DNA (`GenerateVisualExplorationVariantJob`).
 * =====================================================================
 *
 * Mỗi job chỉ chạy đúng 1 lần (`$tries = 1`, không tự thử lại để tránh
 * gọi AI sinh ảnh tốn phí trùng lặp). Khi job xong hoặc chết vì timeout,
 * `VisualExplorationGenerationService` chịu trách nhiệm đi tiếp làn kế.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nhận variantId, taskRunId và cấu hình queue + timeout.
 * - handle()     : gọi `VisualExplorationGenerationService::generateVariant()`.
 * - failed()     : gọi `VisualExplorationGenerationService::handleJobFailure()`.
 * =====================================================================
 */
class GenerateVisualExplorationVariantJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Không tự thử lại vì mỗi lần gọi AI tạo ảnh đều tốn chi phí. */
    public int $tries = 1;

    /** Thời gian chạy tối đa (giây), ghi đè theo config trong constructor. */
    public int $timeout = 300;

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo job sinh ảnh cho 1 biến thể và gắn queue + timeout.
     * =====================================================================
     * INPUT : int $variantId, string $taskRunId.
     * OUTPUT: void.
     * SIDE EFFECT: đặt tên queue và timeout theo `visualstyle.exploration`.
     * =====================================================================
     */
    public function __construct(
        public readonly int $variantId,
        public readonly string $taskRunId,
    ) {
        $this->timeout = max(1, (int) config('visualstyle.exploration.job_timeout', 300));
        $this->onQueue((string) config('visualstyle.exploration.queue', 'ai-media'));
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thực thi tạo ảnh cho biến thể qua GenerationService.
     * =====================================================================
     * INPUT : VisualExplorationGenerationService $service.
     * OUTPUT: void.
     * SIDE EFFECT: gọi AI, lưu MediaAsset, cập nhật variant/pack và đi tiếp làn.
     * =====================================================================
     */
    public function handle(VisualExplorationGenerationService $service): void
    {
        $service->generateVariant($this->variantId, $this->taskRunId);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xử lý khi worker chấm dứt job do timeout hoặc lỗi ngoài ý muốn.
     * =====================================================================
     * INPUT : ?Throwable $e.
     * OUTPUT: void.
     * SIDE EFFECT: đánh dấu biến thể `failed` (nếu còn `generating`) và đi tiếp làn.
     * =====================================================================
     */
    public function failed(?Throwable $e): void
    {
        app(VisualExplorationGenerationService::class)->handleJobFailure(
            $this->variantId,
            $this->taskRunId,
            $e,
        );
    }
}
