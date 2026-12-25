<?php

namespace Modules\Imposition\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Modules\Imposition\Enums\ImpositionProjectStatus;
use Modules\Imposition\Models\ImpositionProject;
use Modules\Imposition\Services\ImpositionProjectService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Artisan Command dọn rác tự động cho module Imposition
 * (`php artisan imposition:cleanup-temp`), chạy định kỳ hằng ngày để
 * giải phóng đĩa cho các phiên bình nháp/lỗi chưa gắn đơn hàng quá hạn.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - handle(): tìm và xóa các phiên bình nháp/lỗi (`order_id IS NULL`)
 *   quá N ngày cùng các thư mục upload/export mồ côi trên đĩa.
 * - cleanupOrphanDirectories(): quét thư mục `uploads/project_*` & `exports/IMP-*`
 *   không còn bản ghi DB tương ứng và xóa an toàn.
 * =====================================================================
 */
class CleanupImpositionTempFilesCommand extends Command
{
    protected $signature = 'imposition:cleanup-temp
        {--days= : Số ngày giữ lại phiên bình nháp chưa gắn đơn hàng (mặc định đọc từ config)}
        {--dry-run : Chỉ đếm và hiển thị báo cáo mà không xóa dữ liệu}';

    protected $description = 'Dọn các phiên bình file nháp/lỗi chưa gắn đơn hàng quá hạn và thư mục tạm mồ côi.';

    /**
     * CHỨC NĂNG: Thực thi quy trình dọn phiên bình nháp quá hạn và thư mục mồ côi.
     * INPUT : ImpositionProjectService $projectService (DI).
     * OUTPUT: int (Command::SUCCESS). SIDE EFFECT: xóa bản ghi DB quá hạn & thư mục tạm (trừ khi `--dry-run`).
     */
    public function handle(ImpositionProjectService $projectService): int
    {
        $daysOpt = $this->option('days');
        $days = ($daysOpt !== null && is_numeric($daysOpt))
            ? max(1, (int) $daysOpt)
            : max(1, (int) config('imposition.storage.cleanup_days', 7));
        $dryRun = (bool) $this->option('dry-run');
        $cutoff = now()->subDays($days);

        $staleProjects = ImpositionProject::query()
            ->whereNull('order_id')
            ->whereIn('status', [
                ImpositionProjectStatus::Draft->value,
                ImpositionProjectStatus::Failed->value,
            ])
            ->where('updated_at', '<', $cutoff)
            ->get();

        $deletedProjects = 0;
        foreach ($staleProjects as $project) {
            if (! $dryRun) {
                $projectService->deleteProject($project);
            }
            $deletedProjects++;
        }

        $deletedOrphans = $this->cleanupOrphanDirectories($dryRun);
        $prefix = $dryRun ? '[DRY-RUN] ' : '';

        $this->info("{$prefix}Imposition cleanup (>{$days} ngày): {$deletedProjects} phiên nháp/lỗi, {$deletedOrphans} thư mục tạm mồ côi.");

        return self::SUCCESS;
    }

    /**
     * CHỨC NĂNG: Quét và dọn thư mục `uploads/project_*` và `exports/*` không còn dự án trong DB.
     * INPUT : bool $dryRun. OUTPUT: int (số thư mục mồ côi tìm thấy/đã xóa). SIDE EFFECT: xóa thư mục đĩa cục bộ.
     */
    private function cleanupOrphanDirectories(bool $dryRun): int
    {
        $root = rtrim((string) config('imposition.storage.root', storage_path('app/imposition')), '/\\');
        $removed = 0;

        $uploadsDir = $root . DIRECTORY_SEPARATOR . trim((string) config('imposition.storage.uploads_subdir', 'uploads'), '/\\');
        if (File::isDirectory($uploadsDir)) {
            $validIds = ImpositionProject::query()->pluck('id')->map(static fn ($id): int => (int) $id)->flip()->all();
            foreach (File::directories($uploadsDir) as $dir) {
                $base = basename($dir);
                if (preg_match('/^project_(\d+)$/', $base, $m) === 1 && ! isset($validIds[(int) $m[1]])) {
                    if (! $dryRun) {
                        File::deleteDirectory($dir);
                    }
                    $removed++;
                }
            }
        }

        $exportsDir = $root . DIRECTORY_SEPARATOR . trim((string) config('imposition.storage.exports_subdir', 'exports'), '/\\');
        if (File::isDirectory($exportsDir)) {
            $validCodes = ImpositionProject::query()->pluck('code')->flip()->all();
            foreach (File::directories($exportsDir) as $dir) {
                $base = basename($dir);
                if (str_starts_with($base, 'IMP-') && ! isset($validCodes[$base])) {
                    if (! $dryRun) {
                        File::deleteDirectory($dir);
                    }
                    $removed++;
                }
            }
        }

        return $removed;
    }
}
