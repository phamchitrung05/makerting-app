<?php

namespace Modules\Imposition\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\Imposition\Services\ImpositionExportService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Queue Job chạy nền xuất file sản xuất PDF đa Layer +
 * `.PLT` + `.SVG` qua Python Graphics Engine và cập nhật `TaskCenter`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nhận `$projectId` và `$taskRunId` (nullable).
 * - handle(): ủy quyền cho `ImpositionExportService::executeExport()`.
 * =====================================================================
 */
class GenerateImpositionExportJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 240;

    /**
     * CHỨC NĂNG: Khởi tạo job xuất file bình bài cho `$projectId`.
     * INPUT : int $projectId, ?string $taskRunId. OUTPUT: void. SIDE EFFECT: gắn queue `default`.
     */
    public function __construct(
        public readonly int $projectId,
        public readonly ?string $taskRunId = null,
    ) {
        $this->onQueue('default');
    }

    /**
     * CHỨC NĂNG: Thực thi xuất PDF/PLT/SVG và đồng bộ trạng thái về DB + TaskCenter.
     * INPUT : ImpositionExportService $exportService. OUTPUT: void.
     * SIDE EFFECT: gọi Python Engine, ghi file sản xuất, cập nhật trạng thái phiên bình.
     */
    public function handle(ImpositionExportService $exportService): void
    {
        $exportService->executeExport($this->projectId, $this->taskRunId);
    }
}
