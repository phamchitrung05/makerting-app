<?php

namespace Modules\Media\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Services\GoogleDriveStorageService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Job nền tự động đồng bộ MediaAsset lên Google Drive
 * khi cấu hình `google_drive_enabled` & `google_drive_sync_media` được bật.
 * =====================================================================
 */
class SyncMediaAssetToGoogleDriveJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 180;

    public function __construct(
        public readonly int $mediaAssetId,
        public readonly bool $force = false,
    ) {}

    public function handle(GoogleDriveStorageService $googleDrive): void
    {
        if (! $googleDrive->shouldAutoSyncMedia()) {
            return;
        }

        $asset = MediaAsset::query()->with('media')->find($this->mediaAssetId);
        if (! $asset) {
            return;
        }

        $googleDrive->syncMediaAsset($asset, $this->force);
    }
}
