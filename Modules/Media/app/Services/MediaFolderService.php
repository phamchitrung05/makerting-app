<?php

namespace Modules\Media\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Media\Jobs\SyncMediaAssetToGoogleDriveJob;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Models\MediaFolder;
use Modules\Media\Support\MediaMetadataHelper;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service quản lý tạo, cấu hình Google Drive Folder ID,
 * xóa thư mục Media và phân giải đích đồng bộ Google Drive cho từng tệp.
 * =====================================================================
 *
 * Quy tắc đồng bộ:
 * - Tạo thư mục KHÔNG nhập `google_drive_folder_id`: nếu Google Drive đang bật,
 *   tự tạo thư mục cùng tên bên trong thư mục mặc định (hoặc cha đã gắn Drive ID)
 *   và lưu lại ID vừa tạo (`is_custom_drive_folder = false`).
 * - Tạo / cập nhật thư mục CÓ nhập `google_drive_folder_id`: xác minh quyền truy cập
 *   qua Drive API (nếu Drive đang bật) và lưu `is_custom_drive_folder = true`.
 * - Xóa thư mục: hỗ trợ 2 chế độ an toàn `move_to_parent` (mặc định) và `trash_assets`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - normalizeFolderPath()            : Chuẩn hóa & validate đường dẫn thư mục (chặn root, '..').
 * - createFolder()                   : Tạo thư mục mới + tự tạo/xác minh trên Google Drive.
 * - updateFolderDriveConfig()        : Gắn/sửa/gỡ Google Drive Folder ID cho thư mục hiện có.
 * - deleteFolder()                   : Xóa thư mục theo chế độ an toàn (`move_to_parent`|`trash_assets`).
 * - resolveDriveDestinationForPath() : Tra ngược từ thư mục tệp lên cha để xác định đích Drive.
 * =====================================================================
 */
class MediaFolderService
{
    public function __construct(
        protected readonly GoogleDriveStorageService $googleDrive,
    ) {}

    /**
     * CHỨC NĂNG: Chuẩn hóa đường dẫn thư mục phân cấp và chặn giá trị không hợp lệ (`root`, `..`).
     * INPUT: string $rawPath. OUTPUT: string. EXCEPTION: InvalidArgumentException.
     */
    public function normalizeFolderPath(string $rawPath): string
    {
        if (preg_match('#(^|[/\\\\])\.\.?([/\\\\]|$)#', $rawPath) === 1) {
            throw new InvalidArgumentException('Đường dẫn thư mục không được chứa "." hoặc "..".');
        }

        $normalized = MediaMetadataHelper::normalizeFolder($rawPath);
        if ($normalized === '' || $normalized === 'root') {
            throw new InvalidArgumentException('Tên thư mục không hợp lệ hoặc trùng với thư mục gốc "root".');
        }

        if (mb_strlen($normalized, 'UTF-8') > 120) {
            throw new InvalidArgumentException('Đường dẫn thư mục vượt quá 120 ký tự.');
        }

        return $normalized;
    }

    /**
     * CHỨC NĂNG: Tạo thư mục mới trong `media_folders`; nếu không nhập Drive ID riêng và
     * Google Drive đang bật thì tự tạo thư mục cùng tên bên trong folder mặc định trên Drive.
     *
     * INPUT: string $rawPath, ?string $rawDriveInput, ?int $userId.
     * OUTPUT: array{folder: MediaFolder, drive_warning: ?string}.
     *
     * @return array{folder: MediaFolder, drive_warning: ?string}
     */
    public function createFolder(string $rawPath, ?string $rawDriveInput = null, ?int $userId = null): array
    {
        $path = $this->normalizeFolderPath($rawPath);

        if (MediaFolder::query()->where('path', $path)->exists()) {
            throw new InvalidArgumentException("Thư mục \"{$path}\" đã tồn tại.");
        }

        $segments = explode('/', $path);
        $leafName = (string) end($segments);

        $rawDriveTrimmed = trim((string) ($rawDriveInput ?? ''));
        $driveWarning = null;
        $driveFolderId = null;
        $driveFolderName = null;
        $isCustomDrive = false;

        $config = $this->googleDrive->resolveConfig();
        $driveEnabled = (bool) ($config['google_drive_enabled'] ?? false);

        if ($rawDriveTrimmed !== '') {
            $parsedId = MediaFolder::extractGoogleDriveFolderId($rawDriveTrimmed);
            if ($parsedId === null) {
                throw new InvalidArgumentException('Google Drive Folder ID hoặc đường dẫn thư mục không hợp lệ.');
            }

            $driveFolderId = $parsedId;
            $isCustomDrive = true;

            if ($driveEnabled) {
                $check = $this->googleDrive->inspectFolder($parsedId);
                if (! ($check['ok'] ?? false)) {
                    throw new InvalidArgumentException((string) ($check['message'] ?? 'Không truy cập được thư mục Google Drive này.'));
                }
                $driveFolderName = (string) ($check['folder']['name'] ?? $leafName);
            } else {
                $driveWarning = 'Google Drive hiện đang tắt; Folder ID riêng đã được lưu và sẽ áp dụng khi bật đồng bộ.';
            }
        } elseif ($driveEnabled) {
            // Không nhập ID riêng -> tự tạo thư mục cùng tên trong folder cha / folder mặc định trên Drive.
            $created = $this->googleDrive->ensureFolderOnDrive($path);
            if ($created['ok'] ?? false) {
                $driveFolderId = $created['folder_id'] ?? null;
                $driveFolderName = $created['folder_name'] ?? $leafName;
            } else {
                $driveWarning = (string) ($created['message'] ?? 'Chưa tạo được thư mục trên Google Drive ngay lúc này; sẽ tự tạo khi đồng bộ.');
            }
        }

        // Đảm bảo các thư mục cha tồn tại trong `media_folders` (không ghi đè bản ghi cũ).
        $prefix = '';
        for ($i = 0; $i < count($segments) - 1; $i++) {
            $prefix = $prefix === '' ? $segments[$i] : "{$prefix}/{$segments[$i]}";
            MediaFolder::query()->firstOrCreate(
                ['path' => $prefix],
                [
                    'name'                   => $segments[$i],
                    'is_custom_drive_folder' => false,
                    'created_by'             => $userId,
                ],
            );
        }

        /** @var MediaFolder $folder */
        $folder = MediaFolder::query()->create([
            'path'                     => $path,
            'name'                     => $leafName,
            'google_drive_folder_id'   => $driveFolderId,
            'google_drive_folder_name' => $driveFolderName,
            'is_custom_drive_folder'   => $isCustomDrive,
            'created_by'               => $userId,
        ]);

        return [
            'folder'        => $folder,
            'drive_warning' => $driveWarning,
        ];
    }

    /**
     * CHỨC NĂNG: Gắn, đổi hoặc gỡ `google_drive_folder_id` riêng cho một thư mục đã tồn tại
     * (hỗ trợ cả các thư mục ảo sinh từ `media_assets` như `omni-inbox`, `visual-styles`).
     *
     * @return array{folder: MediaFolder, drive_warning: ?string, queued_sync_count: int}
     */
    public function updateFolderDriveConfig(string $rawPath, ?string $rawDriveInput, ?int $userId = null): array
    {
        $path = $this->normalizeFolderPath($rawPath);
        $segments = explode('/', $path);
        $leafName = (string) end($segments);

        $rawDriveTrimmed = trim((string) ($rawDriveInput ?? ''));
        $driveWarning = null;
        $driveFolderId = null;
        $driveFolderName = null;
        $isCustomDrive = false;

        $config = $this->googleDrive->resolveConfig();
        $driveEnabled = (bool) ($config['google_drive_enabled'] ?? false);

        if ($rawDriveTrimmed !== '') {
            $parsedId = MediaFolder::extractGoogleDriveFolderId($rawDriveTrimmed);
            if ($parsedId === null) {
                throw new InvalidArgumentException('Google Drive Folder ID hoặc đường dẫn thư mục không hợp lệ.');
            }

            $driveFolderId = $parsedId;
            $isCustomDrive = true;

            if ($driveEnabled) {
                $check = $this->googleDrive->inspectFolder($parsedId);
                if (! ($check['ok'] ?? false)) {
                    throw new InvalidArgumentException((string) ($check['message'] ?? 'Không truy cập được thư mục Google Drive này.'));
                }
                $driveFolderName = (string) ($check['folder']['name'] ?? $leafName);
            } else {
                $driveWarning = 'Google Drive hiện đang tắt; Folder ID riêng đã được lưu và sẽ áp dụng khi bật đồng bộ.';
            }
        }

        /** @var MediaFolder $folder */
        $folder = MediaFolder::query()->firstOrNew(['path' => $path]);
        $previousDriveId = $folder->google_drive_folder_id;

        if (! $folder->exists) {
            $folder->name = $leafName;
            $folder->created_by = $userId;
        }

        $folder->google_drive_folder_id = $driveFolderId;
        $folder->google_drive_folder_name = $driveFolderName;
        $folder->is_custom_drive_folder = $isCustomDrive;
        $folder->save();

        // Nếu cấu hình Drive ID thay đổi và đang bật auto-sync -> đẩy đồng bộ lại các tệp thuộc folder này.
        $queuedSyncCount = 0;
        if ($previousDriveId !== $driveFolderId && $this->googleDrive->shouldAutoSyncMedia()) {
            $assetIds = $this->folderAssetIds($path);
            foreach ($assetIds as $assetId) {
                SyncMediaAssetToGoogleDriveJob::dispatch($assetId)->afterCommit();
                $queuedSyncCount++;
            }
        }

        return [
            'folder'            => $folder,
            'drive_warning'     => $driveWarning,
            'queued_sync_count' => $queuedSyncCount,
        ];
    }

    /**
     * CHỨC NĂNG: Xóa thư mục khỏi `media_folders` (kèm thư mục con) theo 1 trong 2 chế độ an toàn:
     * - `move_to_parent`: chuyển toàn bộ tệp bên trong về thư mục cha (hoặc `root`).
     * - `trash_assets`: đưa toàn bộ tệp bên trong vào Thùng rác (chặn nếu có tệp đang được sử dụng).
     *
     * @return array{deleted_folders: int, moved_assets: int, trashed_assets: int, destination_folder: string}
     */
    public function deleteFolder(string $rawPath, string $mode = 'move_to_parent'): array
    {
        $path = $this->normalizeFolderPath($rawPath);
        if (! in_array($mode, ['move_to_parent', 'trash_assets'], true)) {
            throw new InvalidArgumentException('Chế độ xóa thư mục không hợp lệ.');
        }

        $slashPos = strrpos($path, '/');
        $parentPath = $slashPos !== false ? substr($path, 0, $slashPos) : 'root';

        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $path);
        $assetsQuery = MediaAsset::query()->where(function ($q) use ($path, $escaped): void {
            $q->where('folder', $path)
                ->orWhere('folder', 'like', "{$escaped}/%");
        });

        $movedAssets = 0;
        $trashedAssets = 0;
        $deletedFolders = 0;

        if ($mode === 'trash_assets') {
            $inUseCount = (clone $assetsQuery)->has('usages')->count();
            if ($inUseCount > 0) {
                throw new InvalidArgumentException(
                    "Không thể xóa kèm tệp vì có {$inUseCount} tệp trong thư mục \"{$path}\" đang được bài viết/hội thoại sử dụng. Hãy chọn chế độ chuyển tệp về \"{$parentPath}\"."
                );
            }
        }

        $affectedAssetIds = [];

        DB::transaction(function () use (
            $path,
            $escaped,
            $mode,
            $parentPath,
            $assetsQuery,
            &$movedAssets,
            &$trashedAssets,
            &$deletedFolders,
            &$affectedAssetIds,
        ): void {
            if ($mode === 'trash_assets') {
                $assets = (clone $assetsQuery)->get();
                foreach ($assets as $asset) {
                    $asset->delete();
                    $trashedAssets++;
                }
            } else {
                $affectedAssetIds = (clone $assetsQuery)->pluck('id')->map(static fn ($id): int => (int) $id)->all();
                if ($affectedAssetIds !== []) {
                    $movedAssets = MediaAsset::query()
                        ->whereIn('id', $affectedAssetIds)
                        ->update(['folder' => $parentPath]);
                }
            }

            $deletedFolders = MediaFolder::query()
                ->where(function ($q) use ($path, $escaped): void {
                    $q->where('path', $path)
                        ->orWhere('path', 'like', "{$escaped}/%");
                })
                ->delete();
        });

        if ($movedAssets > 0 && $this->googleDrive->shouldAutoSyncMedia()) {
            foreach ($affectedAssetIds as $assetId) {
                SyncMediaAssetToGoogleDriveJob::dispatch($assetId)->afterCommit();
            }
        }

        return [
            'deleted_folders'    => $deletedFolders,
            'moved_assets'       => $movedAssets,
            'trashed_assets'     => $trashedAssets,
            'destination_folder' => $parentPath,
        ];
    }

    /**
     * CHỨC NĂNG: Tra ngược từ đường dẫn thư mục của tệp lên các cấp cha trong `media_folders`
     * để xác định `root_folder_id` và `relative_sub_path` thực tế trên Google Drive.
     *
     * INPUT: string $assetFolder, string $defaultGlobalRootId.
     * OUTPUT: array{root_folder_id: string, relative_sub_path: string, is_custom: bool, matched_folder_path: ?string}.
     *
     * @return array{root_folder_id: string, relative_sub_path: string, is_custom: bool, matched_folder_path: ?string}
     */
    public function resolveDriveDestinationForPath(string $assetFolder, string $defaultGlobalRootId): array
    {
        $normalized = MediaMetadataHelper::normalizeFolder($assetFolder);
        if ($normalized === '' || $normalized === 'root') {
            return [
                'root_folder_id'      => $defaultGlobalRootId,
                'relative_sub_path'   => 'root',
                'is_custom'           => false,
                'matched_folder_path' => null,
            ];
        }

        // Dựng danh sách ứng viên từ sâu nhất lên gốc: vd ['a/b/c', 'a/b', 'a'].
        $segments = explode('/', $normalized);
        $candidates = [];
        for ($i = count($segments); $i >= 1; $i--) {
            $candidates[] = implode('/', array_slice($segments, 0, $i));
        }

        $records = MediaFolder::query()
            ->whereIn('path', $candidates)
            ->whereNotNull('google_drive_folder_id')
            ->where('google_drive_folder_id', '!=', '')
            ->get()
            ->keyBy('path');

        foreach ($candidates as $candidatePath) {
            /** @var MediaFolder|null $match */
            $match = $records->get($candidatePath);
            if ($match !== null && trim((string) $match->google_drive_folder_id) !== '') {
                $subPath = $candidatePath === $normalized
                    ? 'root'
                    : ltrim(substr($normalized, strlen($candidatePath)), '/');

                return [
                    'root_folder_id'      => trim((string) $match->google_drive_folder_id),
                    'relative_sub_path'   => $subPath !== '' ? $subPath : 'root',
                    'is_custom'           => (bool) $match->is_custom_drive_folder,
                    'matched_folder_path' => $match->path,
                ];
            }
        }

        return [
            'root_folder_id'      => $defaultGlobalRootId,
            'relative_sub_path'   => $normalized,
            'is_custom'           => false,
            'matched_folder_path' => null,
        ];
    }

    /**
     * CHỨC NĂNG: Lấy danh sách ID các asset đang hoạt động nằm trong thư mục `$path` hoặc thư mục con.
     *
     * @return list<int>
     */
    public function folderAssetIds(string $path): array
    {
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $path);

        return MediaAsset::query()
            ->where(function ($q) use ($path, $escaped): void {
                $q->where('folder', $path)
                    ->orWhere('folder', 'like', "{$escaped}/%");
            })
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }
}
