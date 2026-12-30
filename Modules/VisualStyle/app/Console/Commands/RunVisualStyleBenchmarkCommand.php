<?php

namespace Modules\VisualStyle\Console\Commands;

use Illuminate\Console\Command;
use Modules\VisualStyle\Services\Benchmark\VisualStyleBenchmarkService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Lệnh Artisan `visual-style:benchmark` chạy đối chứng
 * A / B / C trên kho 30 mẫu chuẩn và 30 brief độc lập (Task 3.2).
 * =====================================================================
 *
 * Cách dùng:
 * - `php artisan visual-style:benchmark` (chạy đủ A, B, C, in bảng KPI)
 * - `php artisan visual-style:benchmark --modes=A,B,C --json` (xuất JSON)
 * - `php artisan visual-style:benchmark --no-seed` (dùng kho hiện có trong DB)
 * =====================================================================
 */
class RunVisualStyleBenchmarkCommand extends Command
{
    protected $signature = 'visual-style:benchmark
        {--modes=A,B,C : Danh sách chế độ cần chạy (A,B,C)}
        {--no-seed : Không tự nạp lại kho 30 mẫu chuẩn trước khi chạy}
        {--no-embed : Không đồng bộ lại embedding khi nạp kho}
        {--json : Xuất toàn bộ báo cáo dạng JSON}';

    protected $description = 'Chạy đánh giá so sánh A/B/C và chấm KPI Top-1/Top-3/0 vi phạm trên bộ 30 brief độc lập (VisualStyle V2 Task 3.2)';

    /** CHỨC NĂNG: Chạy bộ đo chất lượng tìm Style và in kết quả. */
    public function handle(VisualStyleBenchmarkService $benchmark): int
    {
        $modes = array_filter(array_map('trim', explode(',', (string) $this->option('modes'))));
        $report = $benchmark->runAbcBenchmark(
            modes: $modes !== [] ? array_values($modes) : ['A', 'B', 'C'],
            seedCorpusFirst: ! (bool) $this->option('no-seed'),
            syncEmbeddings: ! (bool) $this->option('no-embed'),
        );

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->info('=== ĐÁNH GIÁ ĐỐI CHỨNG VISUAL STYLE V2 (A / B / C — 30 BRIEF ĐỘC LẬP) ===');
        $rows = [];
        foreach ($report['modes'] as $mode => $stats) {
            $rows[] = [
                $mode,
                $stats['label'],
                sprintf('%d/%d (%.1f%%)', $stats['top1_hits'], $stats['matched_briefs_total'], $stats['top1_rate']),
                sprintf('%d/%d (%.1f%%)', $stats['top3_hits'], $stats['matched_briefs_total'], $stats['top3_rate']),
                sprintf('%d/%d (%.1f%%)', $stats['no_match_hits'], $stats['no_match_total'], $stats['no_match_rate']),
                sprintf('%d/%d (%.1f%%)', $stats['clarification_hits'], $stats['clarification_total'], $stats['clarification_rate']),
                (string) $stats['constraint_violations_count'],
                sprintf('%.1f ms', $stats['avg_elapsed_ms']),
                $stats['pilot_gate_passed'] ? 'ĐẠT' : 'CHƯA ĐẠT',
            ];
        }

        $this->table(
            ['Chế độ', 'Mô tả', 'Top-1', 'Top-3 (≥80%)', 'no_match', 'Clarify', 'Vi phạm', 'TB (ms)', 'Cổng Pilot'],
            $rows,
        );

        if (! empty($report['modes']['C']['constraint_violations'])) {
            $this->warn('Danh sách vi phạm ràng buộc cứng ở chế độ C:');
            foreach ($report['modes']['C']['constraint_violations'] as $v) {
                $this->line(' - ' . $v);
            }
        }

        return self::SUCCESS;
    }
}
