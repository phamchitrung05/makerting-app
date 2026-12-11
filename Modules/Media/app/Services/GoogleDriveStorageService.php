<?php

namespace Modules\Media\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Services\GoogleDrive\GoogleDriveAuthService;
use Modules\Media\Services\GoogleDrive\GoogleDriveTransferService;
use Modules\Media\Settings\MediaStorageSettings;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\Support\PathGenerator\PathGeneratorFactory;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Facade điều phối đồng bộ Media lên Google Drive API v3.
 * =====================================================================
 * Giữ nguyên toàn bộ public API cho controller, command, job và stream
 * fallback; ủy quyền xác thực OAuth/JWT cho GoogleDriveAuthService và
 * giao tiếp HTTP Google Drive v3 cho GoogleDriveTransferService.
 * =====================================================================
 */
class GoogleDriveStorageService
{
    private readonly GoogleDriveAuthService $auth;
    private readonly GoogleDriveTransferService $transfer;

    public function __construct(
        ?GoogleDriveAuthService $auth = null,
        ?GoogleDriveTransferService $transfer = null,
    ) {
        $this->auth = $auth ?? new GoogleDriveAuthService();
        $this->transfer = $transfer ?? new GoogleDriveTransferService();
    }

    /**
     * CHỨC NĂNG: Kiểm tra kết nối Google Drive & thông tin tài khoản / thư mục gốc.
     * INPUT: array<string, mixed> $overrides.
     * OUTPUT: array<string, mixed> {ok, message, account?, quota?, folder?}.
     */
    public function testConnection(array $overrides = []): array
    {
        $config = $this->resolveConfig($overrides);
        $tokenResult = $this->auth->getAccessToken($config);
        if (! ($tokenResult['ok'] ?? false)) {
            return $tokenResult;
        }

        return $this->transfer->inspectAccountAndFolder(
            (string) $tokenResult['access_token'],
            trim((string) ($config['google_drive_folder_id'] ?? '')),
            (string) ($tokenResult['service_email'] ?? ''),
        );
    }

    /**
     * CHỨC NĂNG: Kiểm tra 1 Folder ID Google Drive riêng có truy cập được hay không.
     * INPUT: string $folderId, array<string, mixed> $overrides.
     * OUTPUT: array{ok: bool, message: string, folder?: array{id: string, name: string}}.
     */
    public function inspectFolder(string $folderId, array $overrides = []): array
    {
        $config = $this->resolveConfig($overrides);
        $tokenResult = $this->auth->getAccessToken($config);
        if (! ($tokenResult['ok'] ?? false)) {
            return $tokenResult;
        }

        return $this->transfer->inspectFolderOnly((string) $tokenResult['access_token'], trim($folderId));
    }

    /**
     * CHỨC NĂNG: Tìm hoặc tự tạo thư mục tương ứng `$folderPath` bên trong thư mục cha /
     * thư mục gốc mặc định trên Google Drive và trả về Folder ID vừa tạo.
     * INPUT: string $folderPath, array<string, mixed> $overrides.
     * OUTPUT: array{ok: bool, folder_id?: string, folder_name?: string, message: string}.
     */
    public function ensureFolderOnDrive(string $folderPath, array $overrides = []): array
    {
        $config = $this->resolveConfig($overrides);
        if (! ($config['google_drive_enabled'] ?? false)) {
            return ['ok' => false, 'message' => 'Google Drive chưa được kích hoạt.'];
        }

        $tokenResult = $this->auth->getAccessToken($config);
        if (! ($tokenResult['ok'] ?? false)) {
            return ['ok' => false, 'message' => (string) ($tokenResult['message'] ?? 'Không lấy được Access Token Google Drive.')];
        }

        $globalRootId = trim((string) ($config['google_drive_folder_id'] ?? ''));
        $sharedDriveId = trim((string) ($config['google_drive_shared_drive_id'] ?? ''));
        $destination = Schema::hasTable('media_folders')
            ? app(MediaFolderService::class)->resolveDriveDestinationForPath($folderPath, $globalRootId)
            : ['root_folder_id' => $globalRootId, 'relative_sub_path' => $folderPath];

        $rootOrNull = $destination['root_folder_id'] !== '' ? $destination['root_folder_id'] : null;
        $sharedDriveOrNull = $sharedDriveId !== '' ? $sharedDriveId : null;
        $subPath = (string) ($destination['relative_sub_path'] ?? $folderPath);

        try {
            $driveFolderId = $this->transfer->resolveTargetFolderId(
                (string) $tokenResult['access_token'],
                $rootOrNull,
                $subPath,
                $sharedDriveOrNull,
            );

            $segments = array_values(array_filter(explode('/', trim($folderPath, '/'))));
            $leafName = (string) (end($segments) ?: $folderPath);

            return [
                'ok'          => $driveFolderId !== null && $driveFolderId !== '',
                'folder_id'   => $driveFolderId ?: null,
                'folder_name' => $leafName,
                'message'     => "Đã tạo thư mục \"{$leafName}\" trên Google Drive.",
            ];
        } catch (Throwable $e) {
            Log::warning("Google Drive ensureFolderOnDrive failed for [{$folderPath}]: {$e->getMessage()}");

            return [
                'ok'      => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * CHỨC NĂNG: Đọc dung lượng Google Drive (đã dùng, tổng, còn lại, %) có cache 5 phút cho trang Media.
     * INPUT: bool $forceRefresh, array<string, mixed> $overrides.
     * OUTPUT: array<string, mixed>.
     */
    public function getQuotaSummary(bool $forceRefresh = false, array $overrides = []): array
    {
        $config = $this->resolveConfig($overrides);
        if (! ($config['google_drive_enabled'] ?? false)) {
            return [
                'enabled'         => false,
                'connected'       => false,
                'usage_bytes'     => 0,
                'limit_bytes'     => 0,
                'remaining_bytes' => 0,
                'percent_used'    => 0,
                'account_email'   => null,
                'cached_at'       => null,
                'message'         => 'Google Drive chưa được kích hoạt.',
            ];
        }

        $cacheKey = 'media:google_drive_quota:' . md5(
            (string) ($config['google_drive_auth_mode'] ?? '') . '|' . (string) ($config['google_drive_folder_id'] ?? '')
        );

        if ($forceRefresh) {
            Cache::forget($cacheKey);
        } else {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        }

        // Chỉ gọi /about (bỏ qua bước kiểm tra folder) để lấy quota nhanh và không bị chặn nếu folder gốc chưa gắn.
        $tokenResult = $this->auth->getAccessToken($config);
        $res = ($tokenResult['ok'] ?? false)
            ? $this->transfer->inspectAccountAndFolder(
                (string) $tokenResult['access_token'],
                '',
                (string) ($tokenResult['service_email'] ?? ''),
            )
            : $tokenResult;
        if (! ($res['ok'] ?? false)) {
            return [
                'enabled'         => true,
                'connected'       => false,
                'usage_bytes'     => 0,
                'limit_bytes'     => 0,
                'remaining_bytes' => 0,
                'percent_used'    => 0,
                'account_email'   => null,
                'cached_at'       => now()->toIso8601String(),
                'message'         => (string) ($res['message'] ?? 'Không thể đọc dung lượng Google Drive.'),
            ];
        }

        $usage = max(0, (int) data_get($res, 'quota.usage', 0));
        $limit = max(0, (int) data_get($res, 'quota.limit', 0));
        $remaining = $limit > 0 ? max(0, $limit - $usage) : null;
        $percentUsed = $limit > 0 ? round(min(100, ($usage / $limit) * 100), 1) : 0;

        $summary = [
            'enabled'         => true,
            'connected'       => true,
            'usage_bytes'     => $usage,
            'limit_bytes'     => $limit,
            'remaining_bytes' => $remaining,
            'percent_used'    => $percentUsed,
            'account_email'   => data_get($res, 'account.email'),
            'account_name'    => data_get($res, 'account.name'),
            'cached_at'       => now()->toIso8601String(),
            'message'         => (string) ($res['message'] ?? 'Đã kết nối Google Drive.'),
        ];

        Cache::put($cacheKey, $summary, now()->addMinutes(5));

        return $summary;
    }

    /**
     * CHỨC NĂNG: Đồng bộ một MediaAsset lên Google Drive (lưu metadata vào custom_properties['google_drive']).
     * INPUT: MediaAsset $asset, bool $force, array<string, mixed> $overrides, bool $deleteLocal.
     * OUTPUT: array<string, mixed> {ok, status, asset_id, local_deleted, message, drive?}.
     * SIDE EFFECT: Upload/cập nhật Drive, cập nhật Media::custom_properties, có thể xóa file local.
     */
    public function syncMediaAsset(
        MediaAsset $asset,
        bool $force = false,
        array $overrides = [],
        bool $deleteLocal = true,
    ): array {
        $config = $this->resolveConfig($overrides);

        if (! ($config['google_drive_enabled'] ?? false)) {
            return $this->syncFailure($asset, 'disabled', 'Google Drive chưa được kích hoạt trong Cài đặt Lưu trữ.');
        }

        $media = $asset->mediaFile();
        if (! $media instanceof Media) {
            return $this->syncFailure($asset, 'failed', "MediaAsset #{$asset->id} chưa gắn file Spatie.");
        }

        $globalRootFolderId = trim((string) ($config['google_drive_folder_id'] ?? ''));
        $sharedDriveId = trim((string) ($config['google_drive_shared_drive_id'] ?? ''));
        $relativeFolder = trim((string) ($asset->folder ?? 'root'), '/');
        if ($relativeFolder === '' || $relativeFolder === 'root') {
            $relativeFolder = 'root';
        }

        // Phân giải đích Drive theo thư mục của tệp (ưu tiên Folder ID riêng nếu có).
        $destination = Schema::hasTable('media_folders')
            ? app(MediaFolderService::class)->resolveDriveDestinationForPath($relativeFolder, $globalRootFolderId)
            : [
                'root_folder_id'      => $globalRootFolderId,
                'relative_sub_path'   => $relativeFolder,
                'is_custom'           => false,
                'matched_folder_path' => null,
            ];

        $rootFolderId = (string) ($destination['root_folder_id'] ?? $globalRootFolderId);
        $driveSubPath = (string) ($destination['relative_sub_path'] ?? $relativeFolder);

        $existingSync = $media->getCustomProperty('google_drive');
        if (
            ! $force
            && is_array($existingSync)
            && ! empty($existingSync['file_id'])
            && ($existingSync['checksum_sha256'] ?? null) === $asset->checksum_sha256
            && ($existingSync['folder'] ?? null) === $relativeFolder
            && ($existingSync['root_folder_id'] ?? '') === $rootFolderId
        ) {
            $deletedNow = $this->offloadLocalMediaIfRequested($asset, $media, $existingSync, $deleteLocal, true);

            return $this->syncSuccess(
                $asset,
                'skipped',
                $deletedNow,
                $existingSync,
                $deletedNow ? 'Đã có trên Google Drive — đã xóa file local trong storage.' : 'Đã đồng bộ trước đó (bỏ qua).',
            );
        }

        $localPath = $media->getPath();
        $hasLocalFile = is_file($localPath);
        $existingDriveFileIdForMove = is_array($existingSync) && ! empty($existingSync['file_id'])
            ? (string) $existingSync['file_id']
            : null;

        if (! $hasLocalFile && $existingDriveFileIdForMove === null) {
            return $this->syncFailure($asset, 'failed', "Không tìm thấy file vật lý trên disk cho MediaAsset #{$asset->id}.");
        }

        $tokenResult = $this->auth->getAccessToken($config);
        if (! ($tokenResult['ok'] ?? false)) {
            return $this->syncFailure($asset, 'failed', (string) ($tokenResult['message'] ?? 'Không lấy được Access Token Google Drive.'));
        }

        $accessToken = (string) $tokenResult['access_token'];
        $rootOrNull = $rootFolderId !== '' ? $rootFolderId : null;
        $sharedDriveOrNull = $sharedDriveId !== '' ? $sharedDriveId : null;

        try {
            $targetFolderId = $this->transfer->resolveTargetFolderId($accessToken, $rootOrNull, $driveSubPath, $sharedDriveOrNull);

            // Nếu file đã xóa bản local nhưng đổi thư mục / đổi Drive Folder ID -> di chuyển trực tiếp trên Drive.
            if (! $hasLocalFile && $existingDriveFileIdForMove !== null) {
                $moved = $this->transfer->moveFileToFolder(
                    $accessToken,
                    $existingDriveFileIdForMove,
                    $targetFolderId,
                    isset($existingSync['folder_id']) ? (string) $existingSync['folder_id'] : null,
                );

                $driveMeta = array_merge($existingSync, [
                    'file_id'          => (string) ($moved['id'] ?? $existingDriveFileIdForMove),
                    'name'             => (string) ($moved['name'] ?? $existingSync['name'] ?? $media->file_name),
                    'folder'           => $relativeFolder,
                    'folder_id'        => $targetFolderId,
                    'root_folder_id'   => $rootFolderId,
                    'web_view_link'    => $moved['webViewLink'] ?? ($existingSync['web_view_link'] ?? null),
                    'web_content_link' => $moved['webContentLink'] ?? ($existingSync['web_content_link'] ?? null),
                    'synced_at'        => now()->toIso8601String(),
                ]);

                $media->setCustomProperty('google_drive', $driveMeta);
                $media->save();
                $asset->unsetRelation('media');

                return $this->syncSuccess(
                    $asset,
                    'updated',
                    false,
                    $driveMeta,
                    'Đã di chuyển tệp sang thư mục Google Drive mới.',
                );
            }

            $existingDriveFileId = $existingDriveFileIdForMove
                ?? $this->transfer->findExistingAssetFileId($accessToken, $asset->id, $targetFolderId, $sharedDriveOrNull);

            $uploaded = $this->transfer->uploadOrUpdateFile(
                $accessToken,
                $localPath,
                $media->file_name,
                (string) ($media->mime_type ?: 'application/octet-stream'),
                $targetFolderId,
                $asset,
                $existingDriveFileId,
            );

            // Nếu cập nhật tệp cũ sang thư mục Drive mới -> chuyển parent trên Drive nếu cần.
            if ($existingDriveFileId !== null
                && $targetFolderId !== null
                && is_array($existingSync)
                && ! empty($existingSync['folder_id'])
                && (string) $existingSync['folder_id'] !== $targetFolderId
            ) {
                $this->transfer->moveFileToFolder(
                    $accessToken,
                    (string) ($uploaded['id'] ?? $existingDriveFileId),
                    $targetFolderId,
                    (string) $existingSync['folder_id'],
                );
            }

            $makePublic = (bool) ($config['google_drive_make_public_link'] ?? false);
            if ($makePublic && ! empty($uploaded['id'])) {
                $this->transfer->ensurePublicReaderPermission($accessToken, (string) $uploaded['id']);
            }

            $driveMeta = [
                'file_id'          => (string) $uploaded['id'],
                'name'             => (string) ($uploaded['name'] ?? $media->file_name),
                'folder'           => $relativeFolder,
                'folder_id'        => $targetFolderId,
                'root_folder_id'   => $rootFolderId,
                'web_view_link'    => $uploaded['webViewLink'] ?? null,
                'web_content_link' => $uploaded['webContentLink'] ?? null,
                'checksum_sha256'  => $asset->checksum_sha256,
                'public'           => $makePublic,
                'local_deleted'    => false,
                'local_deleted_at' => null,
                'synced_at'        => now()->toIso8601String(),
            ];

            $media->setCustomProperty('google_drive', $driveMeta);
            $media->save();

            $deletedLocal = $this->offloadLocalMediaIfRequested($asset, $media, $driveMeta, $deleteLocal);
            $asset->unsetRelation('media');

            return $this->syncSuccess(
                $asset,
                $existingDriveFileId !== null ? 'updated' : 'uploaded',
                $deletedLocal,
                $driveMeta,
                $deletedLocal ? 'Đã đẩy lên Google Drive và xóa tệp khỏi storage.' : 'Đồng bộ lên Google Drive thành công.',
            );
        } catch (Throwable $e) {
            Log::warning("Google Drive sync failed for MediaAsset #{$asset->id}: {$e->getMessage()}");

            return $this->syncFailure($asset, 'failed', $e->getMessage(), includeTitle: true);
        }
    }

    /**
     * CHỨC NĂNG: Đồng bộ toàn bộ MediaAsset hiện có lên Google Drive theo thứ tự ID.
     * INPUT: bool $force, ?int $limit, array<string, mixed> $overrides, bool $deleteLocal.
     * OUTPUT: array<string, mixed> báo cáo tổng hợp {ok, message, total, uploaded, updated, skipped, failed, local_deleted, errors, items}.
     */
    public function syncAllMedia(
        bool $force = false,
        ?int $limit = null,
        array $overrides = [],
        bool $deleteLocal = true,
    ): array {
        $config = $this->resolveConfig($overrides);
        if (! ($config['google_drive_enabled'] ?? false)) {
            return [
                'ok' => false, 'message' => 'Google Drive chưa được kích hoạt trong Cài đặt Lưu trữ.',
                'total' => 0, 'uploaded' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0,
                'local_deleted' => 0, 'errors' => [], 'items' => [],
            ];
        }

        $query = MediaAsset::query()->with('media')->orderBy('id');
        if ($limit !== null && $limit > 0) {
            $query->limit($limit);
        }

        $assets = $query->get();
        $counts = ['uploaded' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0, 'local_deleted' => 0];
        $errors = [];
        $items = [];

        foreach ($assets as $asset) {
            $res = $this->syncMediaAsset($asset, $force, $overrides, $deleteLocal);
            $status = (string) ($res['status'] ?? 'failed');

            if (! empty($res['local_deleted'])) {
                $counts['local_deleted']++;
            }

            if (isset($counts[$status]) && $status !== 'failed') {
                $counts[$status]++;
            } else {
                $counts['failed']++;
                $errors[] = [
                    'asset_id' => $asset->id,
                    'title'    => $asset->title,
                    'message'  => $res['message'] ?? 'Lỗi không xác định',
                ];
            }

            $items[] = [
                'asset_id'      => $asset->id,
                'title'         => $asset->title,
                'folder'        => $asset->folder,
                'status'        => $status,
                'local_deleted' => (bool) ($res['local_deleted'] ?? false),
                'file_id'       => $res['drive']['file_id'] ?? null,
                'link'          => $res['drive']['web_view_link'] ?? null,
            ];
        }

        $total = $assets->count();
        $ok = $counts['failed'] === 0;

        return [
            'ok' => $ok,
            'message' => $ok
                ? "Đồng bộ hoàn tất {$total} tệp media (tải mới: {$counts['uploaded']}, cập nhật: {$counts['updated']}, bỏ qua: {$counts['skipped']}, đã xóa local: {$counts['local_deleted']})."
                : "Đồng bộ {$total} tệp media: thành công " . ($counts['uploaded'] + $counts['updated'] + $counts['skipped']) . ", lỗi {$counts['failed']}, đã xóa local: {$counts['local_deleted']}.",
            'total' => $total,
            ...$counts,
            'errors' => $errors,
            'items' => $items,
        ];
    }

    /**
     * CHỨC NĂNG: Đồng bộ riêng toàn bộ tệp thuộc một thư mục (và thư mục con) lên Google Drive.
     * INPUT: string $folderPath, bool $force, bool $deleteLocal.
     * OUTPUT: array<string, mixed>.
     */
    public function syncFolderMedia(string $folderPath, bool $force = false, bool $deleteLocal = true): array
    {
        $config = $this->resolveConfig();
        if (! ($config['google_drive_enabled'] ?? false)) {
            return [
                'ok' => false, 'message' => 'Google Drive chưa được kích hoạt trong Cài đặt Lưu trữ.',
                'total' => 0, 'uploaded' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0,
                'local_deleted' => 0, 'errors' => [],
            ];
        }

        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $folderPath);
        $assets = MediaAsset::query()
            ->with('media')
            ->where(function ($q) use ($folderPath, $escaped): void {
                $q->where('folder', $folderPath)
                    ->orWhere('folder', 'like', "{$escaped}/%");
            })
            ->orderBy('id')
            ->get();

        $counts = ['uploaded' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0, 'local_deleted' => 0];
        $errors = [];

        foreach ($assets as $asset) {
            $res = $this->syncMediaAsset($asset, $force, [], $deleteLocal);
            $status = (string) ($res['status'] ?? 'failed');
            if (! empty($res['local_deleted'])) {
                $counts['local_deleted']++;
            }
            if (isset($counts[$status]) && $status !== 'failed') {
                $counts[$status]++;
            } else {
                $counts['failed']++;
                $errors[] = [
                    'asset_id' => $asset->id,
                    'title'    => $asset->title,
                    'message'  => $res['message'] ?? 'Lỗi không xác định',
                ];
            }
        }

        $total = $assets->count();
        $ok = $counts['failed'] === 0;

        return [
            'ok'      => $ok,
            'folder'  => $folderPath,
            'message' => $total === 0
                ? "Thư mục \"{$folderPath}\" hiện chưa có tệp nào để đồng bộ."
                : ($ok
                    ? "Đã đồng bộ {$total} tệp trong \"{$folderPath}\" (tải mới: {$counts['uploaded']}, cập nhật: {$counts['updated']}, bỏ qua: {$counts['skipped']})."
                    : "Đồng bộ \"{$folderPath}\": thành công " . ($counts['uploaded'] + $counts['updated'] + $counts['skipped']) . "/{$total}, lỗi {$counts['failed']}."),
            'total'   => $total,
            ...$counts,
            'errors'  => $errors,
        ];
    }

    /**
     * CHỨC NĂNG: Tải nội dung nhị phân của tệp đã đẩy lên Google Drive (hỗ trợ proxy stream).
     * INPUT: string $fileId, ?string $rangeHeader.
     * OUTPUT: array{ok: bool, status: int, body?: string, content_type?: string, content_range?: ?string, message?: string}.
     */
    public function downloadFile(string $fileId, ?string $rangeHeader = null): array
    {
        $tokenResult = $this->auth->getAccessToken($this->resolveConfig());
        if (! ($tokenResult['ok'] ?? false)) {
            return [
                'ok'      => false,
                'status'  => 502,
                'message' => (string) ($tokenResult['message'] ?? 'Không lấy được Access Token Google Drive.'),
            ];
        }

        return $this->transfer->downloadFile((string) $tokenResult['access_token'], $fileId, $rangeHeader);
    }

    /**
     * CHỨC NĂNG: Mở PHP stream đọc từ tệp đã lưu trên Google Drive (dùng cho FFmpeg / SocialPublisher).
     * INPUT: string $fileId. OUTPUT: resource. EXCEPTION: RuntimeException.
     *
     * @return resource
     */
    public function openDriveReadStream(string $fileId)
    {
        return $this->transfer->createReadStreamFromDownload($this->downloadFile($fileId));
    }

    /**
     * CHỨC NĂNG: Xóa tệp vật lý trên Google Drive (dùng khi forceDestroy() dọn vĩnh viễn).
     * INPUT: string $fileId. OUTPUT: bool.
     */
    public function deleteFile(string $fileId): bool
    {
        $config = $this->resolveConfig();
        if (! ($config['google_drive_enabled'] ?? false)) {
            return false;
        }

        $tokenResult = $this->auth->getAccessToken($config);
        if (! ($tokenResult['ok'] ?? false)) {
            return false;
        }

        return $this->transfer->deleteFile((string) $tokenResult['access_token'], $fileId);
    }

    /**
     * CHỨC NĂNG: Kiểm tra bản ghi Spatie Media còn tệp vật lý trên local disk hay không.
     * INPUT: Media $media. OUTPUT: bool.
     */
    public function hasLocalMediaFiles(Media $media): bool
    {
        foreach (array_unique(array_filter([$media->disk, $media->conversions_disk])) as $diskName) {
            if (config("filesystems.disks.{$diskName}.driver") !== 'local') {
                continue;
            }

            $rel = $media->getPathRelativeToRoot();
            if ($rel !== '' && Storage::disk($diskName)->exists($rel)) {
                return true;
            }
        }

        return false;
    }

    /**
     * CHỨC NĂNG: Xóa toàn bộ tệp gốc & conversions trên local disk của 1 bản ghi Media (giữ metadata DB).
     * INPUT: Media $media. OUTPUT: bool (true nếu có ít nhất 1 tệp/thư mục bị xóa).
     * SIDE EFFECT: Xóa thư mục hoặc tệp trên local filesystem.
     */
    public function deleteLocalMediaFiles(Media $media): bool
    {
        $deletedAny = false;
        $pathGenerator = app(PathGeneratorFactory::class)->create($media);

        foreach (array_unique(array_filter([$media->disk, $media->conversions_disk])) as $diskName) {
            if (config("filesystems.disks.{$diskName}.driver") !== 'local') {
                continue;
            }

            $fs = Storage::disk($diskName);
            $baseDir = trim($pathGenerator->getPath($media), '/');

            if ($baseDir !== '' && $baseDir !== '.' && $baseDir !== '/' && $fs->directoryExists($baseDir)) {
                if ($fs->deleteDirectory($baseDir)) {
                    $deletedAny = true;
                }
                continue;
            }

            $rel = $media->getPathRelativeToRoot();
            if ($rel !== '' && $fs->exists($rel) && $fs->delete($rel)) {
                $deletedAny = true;
            }
        }

        return $deletedAny;
    }

    /**
     * CHỨC NĂNG: Đọc cấu hình Google Drive đã lưu từ MediaStorageSettings và merge override (nếu có).
     * INPUT: array<string, mixed> $overrides. OUTPUT: array<string, mixed>.
     */
    public function resolveConfig(array $overrides = []): array
    {
        $saved = MediaStorageSettings::defaults();

        try {
            $registered = config('settings.settings', []);
            if (! in_array(MediaStorageSettings::class, $registered, true)) {
                config(['settings.settings' => array_merge($registered, [MediaStorageSettings::class])]);
            }
            $saved = array_merge($saved, app(MediaStorageSettings::class)->toArray());
        } catch (Throwable) {
            // Fallback về defaults khi chưa migrate.
        }

        foreach ($overrides as $key => $value) {
            if ($value !== null && $value !== '') {
                $saved[$key] = $value;
            }
        }

        return $saved;
    }

    /**
     * CHỨC NĂNG: Kiểm tra hệ thống có đang bật đồng bộ tự động media lên Google Drive hay không.
     * INPUT: không. OUTPUT: bool.
     */
    public function shouldAutoSyncMedia(): bool
    {
        $config = $this->resolveConfig();

        return (bool) ($config['google_drive_enabled'] ?? false)
            && (bool) ($config['google_drive_sync_media'] ?? false);
    }

    /**
     * CHỨC NĂNG: Xóa tệp local nếu bật $deleteLocal và cập nhật cờ local_deleted vào custom_properties.
     * INPUT: MediaAsset $asset, Media $media, array &$driveMeta, bool $deleteLocal, bool $requireExists.
     * OUTPUT: bool (true nếu đã xóa tệp local thành công).
     */
    private function offloadLocalMediaIfRequested(MediaAsset $asset, Media $media, array &$driveMeta, bool $deleteLocal, bool $requireExists = false): bool
    {
        if (! $deleteLocal || ($requireExists && ! $this->hasLocalMediaFiles($media)) || ! $this->deleteLocalMediaFiles($media)) {
            return false;
        }

        $driveMeta['local_deleted'] = true;
        $driveMeta['local_deleted_at'] = now()->toIso8601String();
        $media->setCustomProperty('google_drive', $driveMeta);
        $media->save();
        $asset->unsetRelation('media');

        return true;
    }

    /**
     * CHỨC NĂNG: Dựng mảng kết quả thành công thống nhất cho syncMediaAsset().
     * INPUT: MediaAsset $asset, string $status, bool $localDeleted, array<string, mixed> $drive, string $message.
     * OUTPUT: array<string, mixed>.
     */
    private function syncSuccess(MediaAsset $asset, string $status, bool $localDeleted, array $drive, string $message): array
    {
        return [
            'ok' => true, 'status' => $status, 'asset_id' => $asset->id, 'title' => $asset->title,
            'local_deleted' => $localDeleted, 'drive' => $drive, 'message' => $message,
        ];
    }

    /**
     * CHỨC NĂNG: Dựng mảng kết quả lỗi thống nhất cho syncMediaAsset().
     * INPUT: MediaAsset $asset, string $status, string $message, bool $includeTitle.
     * OUTPUT: array<string, mixed>.
     */
    private function syncFailure(MediaAsset $asset, string $status, string $message, bool $includeTitle = false): array
    {
        $payload = [
            'ok'            => false,
            'status'        => $status,
            'asset_id'      => $asset->id,
            'local_deleted' => false,
            'message'       => $message,
        ];

        if ($includeTitle) {
            $payload['title'] = $asset->title;
        }

        return $payload;
    }
}
