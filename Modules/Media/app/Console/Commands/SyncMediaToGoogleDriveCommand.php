<?php

namespace Modules\Media\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Modules\Media\Jobs\SyncAllMediaToGoogleDriveJob;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Services\GoogleDriveStorageService;
use Modules\Media\Services\GoogleDriveSyncStore;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Lệnh Artisan/Cron đồng bộ MediaAsset lên Google Drive
 * và giải phóng file vật lý khỏi local storage sau khi tải lên thành công.
 * =====================================================================
 */
class SyncMediaToGoogleDriveCommand extends Command
{
    protected $signature = 'media:sync-google-drive
        {--force : Tải lại toàn bộ kể cả các tệp đã đồng bộ trước đó và bỏ qua cờ google_drive_sync_media}
        {--limit= : Giới hạn số lượng MediaAsset cần đồng bộ}
        {--keep-local : Giữ lại tệp vật lý trong storage sau khi đẩy lên Google Drive (mặc định là xóa)}
        {--queue : Đưa tiến trình vào Queue Worker nền thay vì chạy trực tiếp}';

    protected $description = 'Đồng bộ định kỳ tệp Media lên Google Drive và xóa tệp local khỏi storage sau khi tải lên thành công';

    public function handle(GoogleDriveStorageService $googleDrive, GoogleDriveSyncStore $syncStore): int
    {
        $force = (bool) $this->option('force');
        $deleteLocal = ! (bool) $this->option('keep-local');
        $limitOpt = $this->option('limit');
        $limit = is_numeric($limitOpt) && (int) $limitOpt > 0 ? (int) $limitOpt : null;

        $config = $googleDrive->resolveConfig();
        if (! ($config['google_drive_enabled'] ?? false)) {
            $this->info('Google Drive chưa được kích hoạt trong Cài đặt Lưu trữ (bỏ qua).');

            return self::SUCCESS;
        }

        if (! $force && ! ($config['google_drive_sync_media'] ?? false)) {
            $this->info('Tùy chọn đồng bộ Thư viện Media (google_drive_sync_media) đang tắt (bỏ qua).');

            return self::SUCCESS;
        }

        if ($this->option('queue')) {
            if ($syncStore->hasActiveJob()) {
                $this->warn('Đang có worker đồng bộ Google Drive hoạt động trong hàng đợi.');

                return self::SUCCESS;
            }

            $totalAssets = MediaAsset::query()->count();
            $targetTotal = $limit !== null ? min($totalAssets, $limit) : $totalAssets;
            $jobId = (string) Str::uuid();

            $syncStore->initJob($jobId, 0, $targetTotal, $force, $limit);
            SyncAllMediaToGoogleDriveJob::dispatch($jobId, $force, $limit);

            $this->info("Đã đẩy worker đồng bộ Google Drive vào hàng đợi (job_id: {$jobId}, tổng: {$targetTotal} tệp).");

            return self::SUCCESS;
        }

        $lock = Cache::lock('media:sync-google-drive-cron', 1800);
        if (! $lock->get()) {
            $this->info('Một phiên cron đồng bộ Google Drive khác đang chạy, bỏ qua lượt này.');

            return self::SUCCESS;
        }

        try {
            $summary = $googleDrive->syncAllMedia($force, $limit, [], $deleteLocal);

            if (! ($summary['ok'] ?? false) && ($summary['total'] ?? 0) === 0) {
                $this->error((string) ($summary['message'] ?? 'Đồng bộ Google Drive thất bại.'));

                return self::FAILURE;
            }

            $this->info((string) ($summary['message'] ?? 'Hoàn tất.'));
            $this->table(
                ['Tổng', 'Tải mới', 'Cập nhật', 'Bỏ qua', 'Đã xóa local', 'Lỗi'],
                [[
                    $summary['total'] ?? 0,
                    $summary['uploaded'] ?? 0,
                    $summary['updated'] ?? 0,
                    $summary['skipped'] ?? 0,
                    $summary['local_deleted'] ?? 0,
                    $summary['failed'] ?? 0,
                ]],
            );

            foreach ($summary['errors'] ?? [] as $err) {
                $this->warn(sprintf('Asset #%d (%s): %s', $err['asset_id'], $err['title'] ?? '', $err['message'] ?? ''));
            }

            return ($summary['failed'] ?? 0) > 0 ? self::FAILURE : self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
