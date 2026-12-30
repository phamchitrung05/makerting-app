<?php

namespace Modules\VisualStyle\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Queue Job đồng bộ lại vector ngữ nghĩa cho 1 chất liệu
 * (`VisualReference`) chạy tách khỏi HTTP request sau khi sửa metadata.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nhận ID chất liệu và gán queue `visualstyle.analysis.queue`.
 * - handle(): nạp lại bản ghi mới nhất và gọi `VisualStyleEmbeddingService::syncReference()`.
 * =====================================================================
 */
class SyncVisualReferenceVectorJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 120;

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo job đồng bộ vector cho chất liệu theo ID.
     * =====================================================================
     * INPUT : int $visualReferenceId.
     * OUTPUT: void.
     * SIDE EFFECT: cấu hình tên queue từ `config('visualstyle.analysis.queue')`.
     * =====================================================================
     */
    public function __construct(
        public readonly int $visualReferenceId,
    ) {
        $this->onQueue((string) config('visualstyle.analysis.queue', 'ai-agent'));
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nạp bản ghi `VisualReference` mới nhất và đồng bộ lại vector.
     * =====================================================================
     * INPUT : VisualStyleEmbeddingService $embeddingService.
     * OUTPUT: void (thoát êm nếu không tìm thấy bản ghi).
     * SIDE EFFECT: gọi API embedding và cập nhật `visual_style_embeddings` / `indexed_at`.
     * =====================================================================
     */
    public function handle(VisualStyleEmbeddingService $embeddingService): void
    {
        $reference = VisualReference::query()
            ->with(['latestAnalysis', 'styleLinks.style'])
            ->find($this->visualReferenceId);

        if ($reference === null) {
            return;
        }

        $embeddingService->syncReference($reference);
    }
}
