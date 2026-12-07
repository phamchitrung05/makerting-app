<?php

namespace Modules\Media\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Services\GoogleDriveStorageService;
use Modules\Media\Services\GoogleDriveSyncStore;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Worker nền đồng bộ toàn bộ thư viện MediaAsset
 * lên Google Drive và cập nhật tiến độ realtime vào GoogleDriveSyncStore.
 * =====================================================================
 */
class SyncAllMediaToGoogleDriveJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(
        public readonly string $jobId,
        public readonly bool $force = false,
        public readonly ?int $limit = null,
    ) {
        $this->onQueue('default');
    }

    public function handle(GoogleDriveStorageService $googleDrive, GoogleDriveSyncStore $syncStore): void
    {
        $config = $googleDrive->resolveConfig();
        if (! ($config['google_drive_enabled'] ?? false)) {
            $syncStore->markFailed($this->jobId, 'Google Drive chưa được kích hoạt trong Cài đặt Lưu trữ.');

            return;
        }

        $query = MediaAsset::query()->with('media')->orderBy('id');
        if ($this->limit !== null && $this->limit > 0) {
            $query->limit($this->limit);
        }

        $assets = $query->get();
        $syncStore->markRunning($this->jobId, $assets->count());

        foreach ($assets as $asset) {
            $syncStore->markAssetProcessing($this->jobId, $asset);
            $result = $googleDrive->syncMediaAsset($asset, $this->force);
            $syncStore->recordAssetResult($this->jobId, $asset, $result);
        }

        $syncStore->markCompleted($this->jobId);
    }

    public function failed(Throwable $exception): void
    {
        try {
            $message = Str::limit($exception->getMessage() ?: get_class($exception), 500);
            app(GoogleDriveSyncStore::class)->markFailed(
                $this->jobId,
                'Worker đồng bộ Google Drive gặp sự cố: ' . $message,
            );
        } catch (Throwable) {
            // Tránh throw lại trong hook failed().
        }
    }
}
