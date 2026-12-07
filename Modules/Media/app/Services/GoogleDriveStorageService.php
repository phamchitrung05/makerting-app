<?php

namespace Modules\Media\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Settings\MediaStorageSettings;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\Support\PathGenerator\PathGeneratorFactory;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Xác thực, kiểm tra kết nối & đồng bộ Media lên
 * Google Drive API v3 (hỗ trợ Service Account JSON & OAuth 2.0).
 * =====================================================================
 */
class GoogleDriveStorageService
{
    private const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';
    private const DRIVE_API_BASE = 'https://www.googleapis.com/drive/v3';
    private const DRIVE_UPLOAD_BASE = 'https://www.googleapis.com/upload/drive/v3';
    private const DRIVE_SCOPE = 'https://www.googleapis.com/auth/drive';
    private const MULTIPART_THRESHOLD_BYTES = 5 * 1024 * 1024;
    private const RESUMABLE_CHUNK_BYTES = 4 * 1024 * 1024;

    /** @var array<string, string> */
    private array $folderCache = [];

    /**
     * Kiểm tra kết nối Google Drive & thông tin tài khoản / thư mục gốc.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public function testConnection(array $overrides = []): array
    {
        $config = $this->resolveConfig($overrides);
        $tokenResult = $this->getAccessToken($config);
        if (! ($tokenResult['ok'] ?? false)) {
            return $tokenResult;
        }

        $accessToken = (string) $tokenResult['access_token'];

        $aboutRes = Http::timeout(15)
            ->withToken($accessToken)
            ->get(self::DRIVE_API_BASE . '/about', [
                'fields' => 'user(displayName,emailAddress),storageQuota(limit,usage)',
            ]);

        if (! $aboutRes->successful()) {
            $err = data_get($aboutRes->json(), 'error.message') ?? ('HTTP ' . $aboutRes->status());

            return [
                'ok'      => false,
                'message' => "Không đọc được thông tin tài khoản Google Drive: {$err}",
            ];
        }

        $about = $aboutRes->json();
        $folderInfo = null;
        $folderId = trim((string) ($config['google_drive_folder_id'] ?? ''));

        if ($folderId !== '') {
            $folderRes = Http::timeout(15)
                ->withToken($accessToken)
                ->get(self::DRIVE_API_BASE . '/files/' . rawurlencode($folderId), [
                    'fields'            => 'id,name,mimeType',
                    'supportsAllDrives' => 'true',
                ]);

            if (! $folderRes->successful()) {
                $err = data_get($folderRes->json(), 'error.message') ?? ('HTTP ' . $folderRes->status());

                return [
                    'ok'      => false,
                    'message' => "Xác thực Google thành công nhưng không truy cập được Root Folder ID [{$folderId}]: {$err}",
                ];
            }

            $folderJson = $folderRes->json();
            if (($folderJson['mimeType'] ?? '') !== 'application/vnd.google-apps.folder') {
                return [
                    'ok'      => false,
                    'message' => "ID [{$folderId}] không phải là thư mục Google Drive hợp lệ.",
                ];
            }

            $folderInfo = [
                'id'   => (string) ($folderJson['id'] ?? $folderId),
                'name' => (string) ($folderJson['name'] ?? ''),
            ];
        }

        $email = (string) data_get($about, 'user.emailAddress', $tokenResult['service_email'] ?? '');
        $name = (string) data_get($about, 'user.displayName', 'Google Drive');

        return [
            'ok'      => true,
            'message' => $folderInfo !== null
                ? "Kết nối Google Drive thành công ({$email} — Thư mục: {$folderInfo['name']})."
                : "Kết nối Google Drive thành công ({$email}).",
            'account' => [
                'name'  => $name,
                'email' => $email,
            ],
            'quota'   => [
                'usage' => data_get($about, 'storageQuota.usage'),
                'limit' => data_get($about, 'storageQuota.limit'),
            ],
            'folder'  => $folderInfo,
        ];
    }

    /**
     * Đồng bộ một MediaAsset lên Google Drive (lưu metadata vào custom_properties['google_drive']).
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public function syncMediaAsset(
        MediaAsset $asset,
        bool $force = false,
        array $overrides = [],
        bool $deleteLocal = true,
    ): array {
        $config = $this->resolveConfig($overrides);

        if (! ($config['google_drive_enabled'] ?? false)) {
            return [
                'ok'            => false,
                'status'        => 'disabled',
                'asset_id'      => $asset->id,
                'local_deleted' => false,
                'message'       => 'Google Drive chưa được kích hoạt trong Cài đặt Lưu trữ.',
            ];
        }

        $media = $asset->mediaFile();
        if (! $media instanceof Media) {
            return [
                'ok'            => false,
                'status'        => 'failed',
                'asset_id'      => $asset->id,
                'local_deleted' => false,
                'message'       => "MediaAsset #{$asset->id} chưa gắn file Spatie.",
            ];
        }

        $rootFolderId = trim((string) ($config['google_drive_folder_id'] ?? ''));
        $sharedDriveId = trim((string) ($config['google_drive_shared_drive_id'] ?? ''));
        $relativeFolder = trim((string) ($asset->folder ?? 'root'), '/');
        if ($relativeFolder === '' || $relativeFolder === 'root') {
            $relativeFolder = 'root';
        }

        $existingSync = $media->getCustomProperty('google_drive');
        if (
            ! $force
            && is_array($existingSync)
            && ! empty($existingSync['file_id'])
            && ($existingSync['checksum_sha256'] ?? null) === $asset->checksum_sha256
            && ($existingSync['folder'] ?? null) === $relativeFolder
            && ($existingSync['root_folder_id'] ?? '') === $rootFolderId
        ) {
            $deletedNow = false;
            if ($deleteLocal && $this->hasLocalMediaFiles($media)) {
                $deletedNow = $this->deleteLocalMediaFiles($media);
                if ($deletedNow) {
                    $existingSync['local_deleted'] = true;
                    $existingSync['local_deleted_at'] = now()->toIso8601String();
                    $media->setCustomProperty('google_drive', $existingSync);
                    $media->save();
                    $asset->unsetRelation('media');
                }
            }

            return [
                'ok'            => true,
                'status'        => 'skipped',
                'asset_id'      => $asset->id,
                'title'         => $asset->title,
                'local_deleted' => $deletedNow,
                'drive'         => $existingSync,
                'message'       => $deletedNow
                    ? 'Đã có trên Google Drive — đã xóa file local trong storage.'
                    : 'Đã đồng bộ trước đó (bỏ qua).',
            ];
        }

        $localPath = $media->getPath();
        if (! is_file($localPath)) {
            return [
                'ok'            => false,
                'status'        => 'failed',
                'asset_id'      => $asset->id,
                'local_deleted' => false,
                'message'       => "Không tìm thấy file vật lý trên disk cho MediaAsset #{$asset->id}.",
            ];
        }

        $tokenResult = $this->getAccessToken($config);
        if (! ($tokenResult['ok'] ?? false)) {
            return [
                'ok'            => false,
                'status'        => 'failed',
                'asset_id'      => $asset->id,
                'local_deleted' => false,
                'message'       => (string) ($tokenResult['message'] ?? 'Không lấy được Access Token Google Drive.'),
            ];
        }

        $accessToken = (string) $tokenResult['access_token'];

        try {
            $targetFolderId = $this->resolveTargetFolderId(
                $accessToken,
                $rootFolderId !== '' ? $rootFolderId : null,
                $relativeFolder,
                $sharedDriveId !== '' ? $sharedDriveId : null,
            );

            $existingDriveFileId = is_array($existingSync) && ! empty($existingSync['file_id'])
                ? (string) $existingSync['file_id']
                : $this->findExistingAssetFileId($accessToken, $asset->id, $targetFolderId, $sharedDriveId !== '' ? $sharedDriveId : null);

            $uploaded = $this->uploadOrUpdateFile(
                $accessToken,
                $localPath,
                $media->file_name,
                (string) ($media->mime_type ?: 'application/octet-stream'),
                $targetFolderId,
                $asset,
                $existingDriveFileId,
            );

            $makePublic = (bool) ($config['google_drive_make_public_link'] ?? false);
            if ($makePublic && ! empty($uploaded['id'])) {
                $this->ensurePublicReaderPermission($accessToken, (string) $uploaded['id']);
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

            $deletedLocal = false;
            if ($deleteLocal) {
                $deletedLocal = $this->deleteLocalMediaFiles($media);
                if ($deletedLocal) {
                    $driveMeta['local_deleted'] = true;
                    $driveMeta['local_deleted_at'] = now()->toIso8601String();
                    $media->setCustomProperty('google_drive', $driveMeta);
                    $media->save();
                }
            }

            $asset->unsetRelation('media');

            return [
                'ok'            => true,
                'status'        => $existingDriveFileId !== null ? 'updated' : 'uploaded',
                'asset_id'      => $asset->id,
                'title'         => $asset->title,
                'local_deleted' => $deletedLocal,
                'drive'         => $driveMeta,
                'message'       => $deletedLocal
                    ? 'Đã đẩy lên Google Drive và xóa tệp khỏi storage.'
                    : 'Đồng bộ lên Google Drive thành công.',
            ];
        } catch (Throwable $e) {
            Log::warning("Google Drive sync failed for MediaAsset #{$asset->id}: {$e->getMessage()}");

            return [
                'ok'            => false,
                'status'        => 'failed',
                'asset_id'      => $asset->id,
                'title'         => $asset->title,
                'local_deleted' => false,
                'message'       => $e->getMessage(),
            ];
        }
    }

    /**
     * Đồng bộ toàn bộ MediaAsset hiện có lên Google Drive.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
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
                'ok'            => false,
                'message'       => 'Google Drive chưa được kích hoạt trong Cài đặt Lưu trữ.',
                'total'         => 0,
                'uploaded'      => 0,
                'updated'       => 0,
                'skipped'       => 0,
                'failed'        => 0,
                'local_deleted' => 0,
                'errors'        => [],
                'items'         => [],
            ];
        }

        $query = MediaAsset::query()->with('media')->orderBy('id');
        if ($limit !== null && $limit > 0) {
            $query->limit($limit);
        }

        $assets = $query->get();
        $uploaded = 0;
        $updated = 0;
        $skipped = 0;
        $failed = 0;
        $localDeletedCount = 0;
        $errors = [];
        $items = [];

        foreach ($assets as $asset) {
            $res = $this->syncMediaAsset($asset, $force, $overrides, $deleteLocal);
            $status = (string) ($res['status'] ?? 'failed');

            if (! empty($res['local_deleted'])) {
                $localDeletedCount++;
            }

            if ($status === 'uploaded') {
                $uploaded++;
            } elseif ($status === 'updated') {
                $updated++;
            } elseif ($status === 'skipped') {
                $skipped++;
            } else {
                $failed++;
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
        $ok = $failed === 0;

        return [
            'ok'            => $ok,
            'message'       => $ok
                ? "Đồng bộ hoàn tất {$total} tệp media (tải mới: {$uploaded}, cập nhật: {$updated}, bỏ qua: {$skipped}, đã xóa local: {$localDeletedCount})."
                : "Đồng bộ {$total} tệp media: thành công " . ($uploaded + $updated + $skipped) . ", lỗi {$failed}, đã xóa local: {$localDeletedCount}.",
            'total'         => $total,
            'uploaded'      => $uploaded,
            'updated'       => $updated,
            'skipped'       => $skipped,
            'failed'        => $failed,
            'local_deleted' => $localDeletedCount,
            'errors'        => $errors,
            'items'         => $items,
        ];
    }

    /**
     * Tải nội dung nhị phân của tệp đã đẩy lên Google Drive (hỗ trợ proxy stream).
     *
     * @return array{ok: bool, status: int, body?: string, content_type?: string, content_range?: string, message?: string}
     */
    public function downloadFile(string $fileId, ?string $rangeHeader = null): array
    {
        $config = $this->resolveConfig();
        $tokenResult = $this->getAccessToken($config);
        if (! ($tokenResult['ok'] ?? false)) {
            return [
                'ok'      => false,
                'status'  => 502,
                'message' => (string) ($tokenResult['message'] ?? 'Không lấy được Access Token Google Drive.'),
            ];
        }

        $request = Http::timeout(60)->withToken((string) $tokenResult['access_token']);
        if ($rangeHeader !== null && $rangeHeader !== '') {
            $request = $request->withHeaders(['Range' => $rangeHeader]);
        }

        $res = $request->get(self::DRIVE_API_BASE . '/files/' . rawurlencode($fileId), [
            'alt'               => 'media',
            'supportsAllDrives' => 'true',
        ]);

        if (! $res->successful()) {
            $err = data_get($res->json(), 'error.message') ?? ('HTTP ' . $res->status());

            return [
                'ok'      => false,
                'status'  => $res->status() === 404 ? 404 : ($res->status() === 416 ? 416 : 502),
                'message' => "Không tải được tệp từ Google Drive: {$err}",
            ];
        }

        return [
            'ok'            => true,
            'status'        => $res->status(),
            'body'          => $res->body(),
            'content_type'  => $res->header('Content-Type') ?: 'application/octet-stream',
            'content_range' => $res->header('Content-Range') ?: null,
        ];
    }

    /**
     * Mở PHP stream đọc từ tệp đã lưu trên Google Drive (dùng cho FFmpeg / SocialPublisher).
     *
     * @return resource
     */
    public function openDriveReadStream(string $fileId)
    {
        $downloaded = $this->downloadFile($fileId);
        if (! ($downloaded['ok'] ?? false)) {
            throw new RuntimeException((string) ($downloaded['message'] ?? 'Không đọc được tệp từ Google Drive.'));
        }

        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('Không tạo được buffer stream tạm.');
        }

        fwrite($stream, (string) ($downloaded['body'] ?? ''));
        rewind($stream);

        return $stream;
    }

    /**
     * Xóa tệp vật lý trên Google Drive (dùng khi forceDestroy() dọn vĩnh viễn).
     */
    public function deleteFile(string $fileId): bool
    {
        $config = $this->resolveConfig();
        if (! ($config['google_drive_enabled'] ?? false)) {
            return false;
        }

        $tokenResult = $this->getAccessToken($config);
        if (! ($tokenResult['ok'] ?? false)) {
            return false;
        }

        $res = Http::timeout(20)
            ->withToken((string) $tokenResult['access_token'])
            ->delete(self::DRIVE_API_BASE . '/files/' . rawurlencode($fileId), [
                'supportsAllDrives' => 'true',
            ]);

        return $res->successful() || $res->status() === 404;
    }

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
     * Xóa toàn bộ tệp gốc & conversions trên local disk của một bản ghi Media
     * (chỉ áp dụng với local disk và giữ nguyên bản ghi metadata trong DB).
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
     * Đọc cấu hình Google Drive đã lưu + merge override (nếu có).
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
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

    public function shouldAutoSyncMedia(): bool
    {
        $config = $this->resolveConfig();

        return (bool) ($config['google_drive_enabled'] ?? false)
            && (bool) ($config['google_drive_sync_media'] ?? false);
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    protected function getAccessToken(array $config): array
    {
        $authMode = (string) ($config['google_drive_auth_mode'] ?? 'service_account');

        try {
            return $authMode === 'oauth2'
                ? $this->fetchOAuth2AccessToken($config)
                : $this->fetchServiceAccountAccessToken($config);
        } catch (Throwable $e) {
            return [
                'ok'      => false,
                'message' => 'Xác thực Google Drive thất bại: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Đảm bảo đường dẫn thư mục con (`visual-styles`, `dna-lab`, `a/b`) tồn tại dưới rootFolderId.
     */
    protected function resolveTargetFolderId(
        string $accessToken,
        ?string $rootFolderId,
        string $relativeFolder,
        ?string $sharedDriveId = null,
    ): ?string {
        if ($relativeFolder === '' || $relativeFolder === 'root') {
            return $rootFolderId;
        }

        $cacheKey = ($rootFolderId ?? 'my-drive-root') . '|' . $relativeFolder;
        if (isset($this->folderCache[$cacheKey])) {
            return $this->folderCache[$cacheKey];
        }

        $segments = array_values(array_filter(explode('/', $relativeFolder), static fn (string $s): bool => $s !== ''));
        $currentParent = $rootFolderId;

        foreach ($segments as $segment) {
            $currentParent = $this->findOrCreateFolder($accessToken, $segment, $currentParent, $sharedDriveId);
        }

        if ($currentParent !== null) {
            $this->folderCache[$cacheKey] = $currentParent;
        }

        return $currentParent;
    }

    protected function findOrCreateFolder(
        string $accessToken,
        string $folderName,
        ?string $parentId,
        ?string $sharedDriveId = null,
    ): string {
        $escapedName = $this->escapeDriveQueryValue($folderName);
        $parentClause = $parentId !== null ? "'" . $this->escapeDriveQueryValue($parentId) . "' in parents" : "'root' in parents";

        $query = "name = '{$escapedName}' and mimeType = 'application/vnd.google-apps.folder' and trashed = false and {$parentClause}";

        $params = [
            'q'                         => $query,
            'fields'                    => 'files(id,name)',
            'pageSize'                  => 1,
            'supportsAllDrives'         => 'true',
            'includeItemsFromAllDrives' => 'true',
        ];
        if ($sharedDriveId !== null) {
            $params['corpora'] = 'drive';
            $params['driveId'] = $sharedDriveId;
        }

        $searchRes = Http::timeout(15)
            ->withToken($accessToken)
            ->get(self::DRIVE_API_BASE . '/files', $params);

        if (! $searchRes->successful()) {
            $err = data_get($searchRes->json(), 'error.message') ?? ('HTTP ' . $searchRes->status());
            throw new \RuntimeException("Không tìm kiếm được thư mục [{$folderName}] trên Drive: {$err}");
        }

        $existingId = data_get($searchRes->json(), 'files.0.id');
        if (is_string($existingId) && $existingId !== '') {
            return $existingId;
        }

        $payload = [
            'name'     => $folderName,
            'mimeType' => 'application/vnd.google-apps.folder',
        ];
        if ($parentId !== null) {
            $payload['parents'] = [$parentId];
        }

        $createRes = Http::timeout(15)
            ->withToken($accessToken)
            ->post(self::DRIVE_API_BASE . '/files?supportsAllDrives=true&fields=id,name', $payload);

        if (! $createRes->successful() || ! $createRes->json('id')) {
            $err = data_get($createRes->json(), 'error.message') ?? ('HTTP ' . $createRes->status());
            throw new \RuntimeException("Không tạo được thư mục [{$folderName}] trên Drive: {$err}");
        }

        return (string) $createRes->json('id');
    }

    protected function findExistingAssetFileId(
        string $accessToken,
        int $assetId,
        ?string $parentId,
        ?string $sharedDriveId = null,
    ): ?string {
        $parentClause = $parentId !== null ? " and '" . $this->escapeDriveQueryValue($parentId) . "' in parents" : '';
        $query = "appProperties has { key='media_asset_id' and value='{$assetId}' } and trashed = false{$parentClause}";

        $params = [
            'q'                         => $query,
            'fields'                    => 'files(id,name)',
            'pageSize'                  => 1,
            'supportsAllDrives'         => 'true',
            'includeItemsFromAllDrives' => 'true',
        ];
        if ($sharedDriveId !== null) {
            $params['corpora'] = 'drive';
            $params['driveId'] = $sharedDriveId;
        }

        $res = Http::timeout(15)
            ->withToken($accessToken)
            ->get(self::DRIVE_API_BASE . '/files', $params);

        if (! $res->successful()) {
            return null;
        }

        $id = data_get($res->json(), 'files.0.id');

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * Upload file mới hoặc cập nhật nội dung file cũ trên Google Drive.
     *
     * @return array<string, mixed>
     */
    protected function uploadOrUpdateFile(
        string $accessToken,
        string $localPath,
        string $fileName,
        string $mimeType,
        ?string $parentFolderId,
        MediaAsset $asset,
        ?string $existingFileId = null,
    ): array {
        $size = filesize($localPath);
        if ($size === false) {
            throw new \RuntimeException("Không đọc được kích thước file [{$localPath}].");
        }

        $metadata = [
            'name'          => $fileName,
            'description'   => $asset->description ?: $asset->title,
            'appProperties' => [
                'media_asset_id'  => (string) $asset->id,
                'checksum_sha256' => (string) ($asset->checksum_sha256 ?? ''),
            ],
        ];
        if ($existingFileId === null && $parentFolderId !== null) {
            $metadata['parents'] = [$parentFolderId];
        }

        if ($size <= self::MULTIPART_THRESHOLD_BYTES) {
            return $this->uploadMultipart($accessToken, $localPath, $mimeType, $metadata, $existingFileId);
        }

        return $this->uploadResumable($accessToken, $localPath, $mimeType, $size, $metadata, $existingFileId);
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    protected function uploadMultipart(
        string $accessToken,
        string $localPath,
        string $mimeType,
        array $metadata,
        ?string $existingFileId = null,
    ): array {
        $content = file_get_contents($localPath);
        if ($content === false) {
            throw new \RuntimeException("Không đọc được nội dung file [{$localPath}].");
        }

        $boundary = 'makerting_' . bin2hex(random_bytes(8));
        $jsonMeta = json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        $body = "--{$boundary}\r\n"
            . "Content-Type: application/json; charset=UTF-8\r\n\r\n"
            . $jsonMeta . "\r\n"
            . "--{$boundary}\r\n"
            . "Content-Type: {$mimeType}\r\n\r\n"
            . $content . "\r\n"
            . "--{$boundary}--";

        $fields = 'id,name,size,mimeType,webViewLink,webContentLink,parents';
        $url = $existingFileId !== null
            ? self::DRIVE_UPLOAD_BASE . '/files/' . rawurlencode($existingFileId) . "?uploadType=multipart&supportsAllDrives=true&fields={$fields}"
            : self::DRIVE_UPLOAD_BASE . "/files?uploadType=multipart&supportsAllDrives=true&fields={$fields}";

        $request = Http::timeout(60)
            ->withToken($accessToken)
            ->withBody($body, "multipart/related; boundary={$boundary}");

        $res = $existingFileId !== null ? $request->patch($url) : $request->post($url);

        if (! $res->successful() || ! $res->json('id')) {
            $err = data_get($res->json(), 'error.message') ?? ('HTTP ' . $res->status());
            throw new \RuntimeException("Upload Google Drive thất bại: {$err}");
        }

        return (array) $res->json();
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    protected function uploadResumable(
        string $accessToken,
        string $localPath,
        string $mimeType,
        int $totalSize,
        array $metadata,
        ?string $existingFileId = null,
    ): array {
        $fields = 'id,name,size,mimeType,webViewLink,webContentLink,parents';
        $initUrl = $existingFileId !== null
            ? self::DRIVE_UPLOAD_BASE . '/files/' . rawurlencode($existingFileId) . "?uploadType=resumable&supportsAllDrives=true&fields={$fields}"
            : self::DRIVE_UPLOAD_BASE . "/files?uploadType=resumable&supportsAllDrives=true&fields={$fields}";

        $initReq = Http::timeout(30)
            ->withToken($accessToken)
            ->withHeaders([
                'X-Upload-Content-Type'   => $mimeType,
                'X-Upload-Content-Length' => (string) $totalSize,
            ]);

        $initRes = $existingFileId !== null
            ? $initReq->patch($initUrl, $metadata)
            : $initReq->post($initUrl, $metadata);

        $uploadSessionUrl = $initRes->header('Location');
        if (! $initRes->successful() || ! is_string($uploadSessionUrl) || $uploadSessionUrl === '') {
            $err = data_get($initRes->json(), 'error.message') ?? ('HTTP ' . $initRes->status());
            throw new \RuntimeException("Không khởi tạo được phiên resumable upload Google Drive: {$err}");
        }

        $handle = fopen($localPath, 'rb');
        if ($handle === false) {
            throw new \RuntimeException("Không mở được stream file [{$localPath}].");
        }

        try {
            $offset = 0;
            $lastResponse = null;

            while ($offset < $totalSize) {
                $chunk = fread($handle, self::RESUMABLE_CHUNK_BYTES);
                if ($chunk === false || $chunk === '') {
                    break;
                }

                $chunkLen = strlen($chunk);
                $end = $offset + $chunkLen - 1;

                $lastResponse = Http::timeout(120)
                    ->withHeaders([
                        'Content-Length' => (string) $chunkLen,
                        'Content-Range'  => "bytes {$offset}-{$end}/{$totalSize}",
                    ])
                    ->withBody($chunk, $mimeType)
                    ->put($uploadSessionUrl);

                if ($lastResponse->status() !== 308 && ! $lastResponse->successful()) {
                    $err = data_get($lastResponse->json(), 'error.message') ?? ('HTTP ' . $lastResponse->status());
                    throw new \RuntimeException("Upload chunk Google Drive thất bại ở byte {$offset}: {$err}");
                }

                $offset += $chunkLen;
            }

            if ($lastResponse === null || ! $lastResponse->successful() || ! $lastResponse->json('id')) {
                throw new \RuntimeException('Upload resumable Google Drive kết thúc nhưng không nhận được thông tin tệp.');
            }

            return (array) $lastResponse->json();
        } finally {
            fclose($handle);
        }
    }

    protected function ensurePublicReaderPermission(string $accessToken, string $fileId): void
    {
        $res = Http::timeout(15)
            ->withToken($accessToken)
            ->post(self::DRIVE_API_BASE . '/files/' . rawurlencode($fileId) . '/permissions?supportsAllDrives=true', [
                'role' => 'reader',
                'type' => 'anyone',
            ]);

        if (! $res->successful()) {
            $err = data_get($res->json(), 'error.message') ?? ('HTTP ' . $res->status());
            Log::warning("Could not grant public read permission for Drive file {$fileId}: {$err}");
        }
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    protected function fetchServiceAccountAccessToken(array $config): array
    {
        $rawJson = trim((string) ($config['google_drive_service_account_json'] ?? ''));
        if ($rawJson === '') {
            return [
                'ok'      => false,
                'message' => 'Chưa cấu hình Service Account JSON.',
            ];
        }

        $creds = json_decode($rawJson, true);
        if (! is_array($creds) || empty($creds['client_email']) || empty($creds['private_key'])) {
            return [
                'ok'      => false,
                'message' => 'Service Account JSON không hợp lệ (thiếu client_email hoặc private_key).',
            ];
        }

        $now = time();
        $header = $this->base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']) ?: '');
        $claim = $this->base64UrlEncode(json_encode([
            'iss'   => (string) $creds['client_email'],
            'scope' => self::DRIVE_SCOPE,
            'aud'   => self::TOKEN_ENDPOINT,
            'exp'   => $now + 3600,
            'iat'   => $now,
        ]) ?: '');

        $unsigned = "{$header}.{$claim}";
        $signature = '';
        if (! @openssl_sign($unsigned, $signature, (string) $creds['private_key'], OPENSSL_ALGO_SHA256)) {
            return [
                'ok'      => false,
                'message' => 'Không ký được JWT từ private_key trong Service Account JSON.',
            ];
        }

        $jwt = $unsigned . '.' . $this->base64UrlEncode($signature);

        $res = Http::asForm()->timeout(15)->post(self::TOKEN_ENDPOINT, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion'  => $jwt,
        ]);

        if (! $res->successful() || ! $res->json('access_token')) {
            $err = $res->json('error_description') ?? $res->json('error') ?? ('HTTP ' . $res->status());

            return [
                'ok'      => false,
                'message' => "Google OAuth từ chối Service Account: {$err}",
            ];
        }

        return [
            'ok'            => true,
            'access_token'  => (string) $res->json('access_token'),
            'service_email' => (string) $creds['client_email'],
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    protected function fetchOAuth2AccessToken(array $config): array
    {
        $clientId = trim((string) ($config['google_drive_client_id'] ?? ''));
        $clientSecret = trim((string) ($config['google_drive_client_secret'] ?? ''));
        $refreshToken = trim((string) ($config['google_drive_refresh_token'] ?? ''));

        if ($clientId === '' || $clientSecret === '' || $refreshToken === '') {
            return [
                'ok'      => false,
                'message' => 'Thiếu Client ID, Client Secret hoặc Refresh Token để xác thực OAuth 2.0.',
            ];
        }

        $res = Http::asForm()->timeout(15)->post(self::TOKEN_ENDPOINT, [
            'client_id'     => $clientId,
            'client_secret' => $clientSecret,
            'refresh_token' => $refreshToken,
            'grant_type'    => 'refresh_token',
        ]);

        if (! $res->successful() || ! $res->json('access_token')) {
            $err = $res->json('error_description') ?? $res->json('error') ?? ('HTTP ' . $res->status());

            return [
                'ok'      => false,
                'message' => "Không đổi được Access Token Google Drive: {$err}",
            ];
        }

        return [
            'ok'           => true,
            'access_token' => (string) $res->json('access_token'),
        ];
    }

    protected function escapeDriveQueryValue(string $value): string
    {
        return str_replace(['\\', "'"], ['\\\\', "\\'"], $value);
    }

    protected function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
