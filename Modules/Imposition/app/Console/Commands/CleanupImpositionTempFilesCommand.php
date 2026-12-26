<?php

namespace Modules\Imposition\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Modules\Imposition\Enums\ImpositionProjectStatus;
use Modules\Imposition\Models\ImpositionProject;
use Modules\Imposition\Services\ImpositionProjectService;
use Modules\Imposition\Settings\ImpositionSettings;
use Modules\Settings\Services\ModularSettingsService;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Artisan Command dọn file bình bài quá N ngày cho module
 * Imposition (`php artisan imposition:cleanup-temp`), chạy định kỳ hằng
 * ngày để giải phóng ổ đĩa cho các file xuất (PDF/PLT/SVG) quá hạn, phiên
 * bình nháp/lỗi chưa gắn đơn hàng và thư mục tạm mồ côi.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - handle(): đọc ngưỡng N ngày từ `--days` hoặc Cài đặt `ImpositionSettings`
 *   (`file_retention_days`), dọn phiên nháp/lỗi quá hạn, xóa file xuất PDF/PLT/SVG
 *   quá hạn (giữ nguyên bản ghi đơn hàng/lịch sử) và dọn thư mục mồ côi.
 * - resolveRetentionDays(): ưu tiên `--days` -> `ImpositionSettings` -> config fallback.
 * - cleanupExpiredExportFiles(): xóa thư mục `exports/{code}` quá N ngày và clear path trên DB.
 * - cleanupOrphanDirectories(): quét `uploads/project_*` & `exports/IMP-*` không còn bản ghi DB.
 * =====================================================================
 */
class CleanupImpositionTempFilesCommand extends Command
{
    protected $signature = 'imposition:cleanup-temp
        {--days= : Số ngày giữ file bình bài trước khi xóa (mặc định đọc từ Cài đặt Bình file, nhập 0 để tắt)}
        {--dry-run : Chỉ đếm và hiển thị báo cáo mà không xóa dữ liệu}';

    protected $description = 'Dọn file xuất (PDF/PLT/SVG) quá N ngày, phiên bình nháp/lỗi chưa gắn đơn hàng và thư mục tạm mồ côi.';

    /**
     * CHỨC NĂNG: Thực thi quy trình dọn file bình bài quá N ngày.
     * INPUT : ImpositionProjectService $projectService (DI).
     * OUTPUT: int (Command::SUCCESS). SIDE EFFECT: xóa file/bản ghi quá hạn (trừ khi `--dry-run`).
     */
    public function handle(ImpositionProjectService $projectService): int
    {
        $days = $this->resolveRetentionDays();
        $dryRun = (bool) $this->option('dry-run');

        if ($days <= 0) {
            $this->info('Imposition cleanup đang tạm tắt (file_retention_days = 0). Không có file nào bị xóa.');

            return self::SUCCESS;
        }

        $cutoff = now()->subDays($days);
        $unsavedCutoff = now()->subHours(24);

        // 1. Xóa các phiên làm việc tạm chưa bấm "Lưu" bỏ quên quá 24h (hoặc nháp/lỗi chưa gắn đơn quá N ngày)
        $staleProjects = ImpositionProject::query()
            ->whereNull('order_id')
            ->where(static function ($q) use ($cutoff, $unsavedCutoff): void {
                $q->where(static function ($u) use ($unsavedCutoff): void {
                    $u->where('is_saved', false)->where('updated_at', '<', $unsavedCutoff);
                })->orWhere(static function ($s) use ($cutoff): void {
                    $s->whereIn('status', [
                        ImpositionProjectStatus::Draft->value,
                        ImpositionProjectStatus::Failed->value,
                    ])->where('updated_at', '<', $cutoff);
                });
            })
            ->get();

        $deletedProjects = 0;
        foreach ($staleProjects as $project) {
            if (! $dryRun) {
                $projectService->deleteProject($project);
            }
            $deletedProjects++;
        }

        // 2. Xóa các file xuất nặng (PDF/PLT/SVG) quá N ngày trên các phiên còn lại (giữ nguyên bản ghi DB & đơn hàng)
        [$cleanedExportProjects, $freedBytes] = $this->cleanupExpiredExportFiles($cutoff, $dryRun);

        // 3. Xóa thư mục mồ côi không còn dự án trong DB
        $deletedOrphans = $this->cleanupOrphanDirectories($dryRun);

        $prefix = $dryRun ? '[DRY-RUN] ' : '';
        $freedMb = round($freedBytes / (1024 * 1024), 2);

        if (! $dryRun && ($deletedProjects > 0 || $cleanedExportProjects > 0 || $deletedOrphans > 0)) {
            Log::info('Imposition cleanup completed', [
                'retention_days'          => $days,
                'deleted_stale_projects'  => $deletedProjects,
                'cleaned_export_projects' => $cleanedExportProjects,
                'deleted_orphans'         => $deletedOrphans,
                'freed_bytes'             => $freedBytes,
            ]);
        }

        $this->info(
            "{$prefix}Imposition cleanup (>{$days} ngày): {$deletedProjects} phiên nháp/lỗi, {$cleanedExportProjects} bộ file xuất PDF/PLT/SVG ({$freedMb} MB), {$deletedOrphans} thư mục tạm mồ côi."
        );

        return self::SUCCESS;
    }

    /**
     * CHỨC NĂNG: Xác định số ngày giữ file N theo thứ tự: `--days` -> `ImpositionSettings` -> config.
     * INPUT : không. OUTPUT: int (>= 0; 0 nghĩa là tạm tắt). SIDE EFFECT: chỉ đọc settings/config.
     */
    private function resolveRetentionDays(): int
    {
        $daysOpt = $this->option('days');
        if ($daysOpt !== null && is_numeric($daysOpt)) {
            return max(0, (int) $daysOpt);
        }

        try {
            if (class_exists(ModularSettingsService::class) && app()->bound(ModularSettingsService::class)) {
                $data = app(ModularSettingsService::class)->get(ImpositionSettings::group());
                $val = $data['values']['file_retention_days'] ?? null;
                if (is_numeric($val)) {
                    return max(0, (int) $val);
                }
            }
        } catch (Throwable) {
            // Fallback về config nếu bảng settings chưa khởi tạo trong môi trường test/bootstrap.
        }

        return max(0, (int) config('imposition.storage.cleanup_days', 7));
    }

    /**
     * CHỨC NĂNG: Dọn file xuất PDF/PLT/SVG quá N ngày của các phiên đã xuất (giữ nguyên DB & thông số).
     * INPUT : \Illuminate\Support\Carbon $cutoff, bool $dryRun.
     * OUTPUT: array{0: int, 1: int} (số phiên đã dọn file xuất, tổng bytes giải phóng).
     * SIDE EFFECT: xóa thư mục `exports/{code}` và cập nhật các cột `export_*_path` = null.
     *
     * @return array{0: int, 1: int}
     */
    private function cleanupExpiredExportFiles(\Illuminate\Support\Carbon $cutoff, bool $dryRun): array
    {
        $root = rtrim((string) config('imposition.storage.root', storage_path('app/imposition')), '/\\');
        $exportsRoot = $root . DIRECTORY_SEPARATOR . trim((string) config('imposition.storage.exports_subdir', 'exports'), '/\\');

        $expiredExports = ImpositionProject::query()
            ->where('updated_at', '<', $cutoff)
            ->where(static function ($q): void {
                $q->whereNotNull('export_pdf_path')
                    ->orWhereNotNull('export_plt_path')
                    ->orWhereNotNull('export_svg_path');
            })
            ->get();

        $cleanedCount = 0;
        $freedBytes = 0;

        foreach ($expiredExports as $project) {
            $exportDir = $exportsRoot . DIRECTORY_SEPARATOR . $project->code;
            if (File::isDirectory($exportDir)) {
                foreach (File::allFiles($exportDir) as $file) {
                    $freedBytes += (int) $file->getSize();
                }
                if (! $dryRun) {
                    File::deleteDirectory($exportDir);
                }
            }

            if (! $dryRun) {
                $layoutJson = is_array($project->layout_result_json) ? $project->layout_result_json : [];
                unset($layoutJson['item_exports']);

                // Không làm nhảy `updated_at` để tránh lệch mốc thời gian của phiên cũ
                ImpositionProject::query()->whereKey($project->id)->update([
                    'export_pdf_path'    => null,
                    'export_plt_path'    => null,
                    'export_svg_path'    => null,
                    'layout_result_json' => $layoutJson !== [] ? json_encode($layoutJson, JSON_UNESCAPED_UNICODE) : null,
                ]);
            }

            $cleanedCount++;
        }

        return [$cleanedCount, $freedBytes];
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
