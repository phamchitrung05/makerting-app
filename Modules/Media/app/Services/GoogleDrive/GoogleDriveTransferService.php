<?php

namespace Modules\Media\Services\GoogleDrive;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\Media\Models\MediaAsset;
use RuntimeException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Giao tiếp Google Drive API v3 (thư mục, upload, tải, xóa).
 * =====================================================================
 * Gói gọn toàn bộ thao tác HTTP với Google Drive v3: kiểm tra tài khoản &
 * thư mục gốc, tạo cây thư mục con có cache, tìm asset theo appProperties,
 * upload multipart/resumable, cấp quyền public, tải nhị phân và xóa file.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - inspectAccountAndFolder()      : Đọc /about + xác minh Root Folder ID (nếu cấu hình).
 * - resolveTargetFolderId()        : Bảo đảm đường dẫn thư mục con tồn tại dưới rootFolderId.
 * - findOrCreateFolder()           : Tìm hoặc tạo 1 thư mục con trên Drive/Shared Drive.
 * - findExistingAssetFileId()      : Tìm file đã đồng bộ theo appProperties.media_asset_id.
 * - uploadOrUpdateFile()           : Ủy quyền upload multipart/resumable cho GoogleDriveUploader.
 * - ensurePublicReaderPermission() : Cấp quyền reader công khai cho file vừa upload.
 * - downloadFile()                 : Tải nhị phân từ Drive (hỗ trợ header HTTP Range).
 * - createReadStreamFromDownload() : Đưa kết quả downloadFile() vào PHP temp stream để đọc tuần tự.
 * - deleteFile()                   : Xóa tệp vật lý trên Drive theo fileId.
 * - escapeDriveQueryValue()        : Escape ký tự đặc biệt trong chuỗi truy vấn q của Drive API.
 * =====================================================================
 */
class GoogleDriveTransferService
{
    private const DRIVE_API_BASE = 'https://www.googleapis.com/drive/v3';

    /** @var array<string, string> */
    private array $folderCache = [];

    private readonly GoogleDriveUploader $uploader;

    public function __construct(?GoogleDriveUploader $uploader = null)
    {
        $this->uploader = $uploader ?? new GoogleDriveUploader();
    }

    /**
     * CHỨC NĂNG: Đọc thông tin tài khoản (/about) và kiểm tra Root Folder ID (nếu có).
     * INPUT: string $accessToken, string $folderId, string $fallbackEmail.
     * OUTPUT: array<string, mixed> {ok, message, account?, quota?, folder?}.
     * SIDE EFFECT: Gọi HTTP GET /about và (tùy chọn) /files/{folderId}.
     */
    public function inspectAccountAndFolder(string $accessToken, string $folderId, string $fallbackEmail = ''): array
    {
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

        $email = (string) data_get($about, 'user.emailAddress', $fallbackEmail);
        $name = (string) data_get($about, 'user.displayName', 'Google Drive');

        return [
            'ok'      => true,
            'message' => $folderInfo !== null
                ? "Kết nối Google Drive thành công ({$email} — Thư mục: {$folderInfo['name']})."
                : "Kết nối Google Drive thành công ({$email}).",
            'account' => ['name' => $name, 'email' => $email],
            'quota'   => [
                'usage' => data_get($about, 'storageQuota.usage'),
                'limit' => data_get($about, 'storageQuota.limit'),
            ],
            'folder'  => $folderInfo,
        ];
    }

    /**
     * CHỨC NĂNG: Xác minh 1 Folder ID Google Drive có tồn tại, đúng là thư mục và tài khoản có quyền truy cập.
     * INPUT: string $accessToken, string $folderId.
     * OUTPUT: array{ok: bool, message: string, folder?: array{id: string, name: string}}.
     */
    public function inspectFolderOnly(string $accessToken, string $folderId): array
    {
        $folderRes = Http::timeout(15)
            ->withToken($accessToken)
            ->get(self::DRIVE_API_BASE . '/files/' . rawurlencode($folderId), [
                'fields'            => 'id,name,mimeType,trashed',
                'supportsAllDrives' => 'true',
            ]);

        if (! $folderRes->successful()) {
            $err = data_get($folderRes->json(), 'error.message') ?? ('HTTP ' . $folderRes->status());

            return [
                'ok'      => false,
                'message' => "Không truy cập được thư mục Google Drive [{$folderId}]: {$err}",
            ];
        }

        $folderJson = $folderRes->json();
        if (($folderJson['mimeType'] ?? '') !== 'application/vnd.google-apps.folder') {
            return [
                'ok'      => false,
                'message' => "ID [{$folderId}] không phải là thư mục Google Drive hợp lệ.",
            ];
        }

        if (! empty($folderJson['trashed'])) {
            return [
                'ok'      => false,
                'message' => "Thư mục Google Drive [{$folderId}] đang nằm trong thùng rác.",
            ];
        }

        return [
            'ok'      => true,
            'message' => 'Xác minh thư mục Google Drive thành công.',
            'folder'  => [
                'id'   => (string) ($folderJson['id'] ?? $folderId),
                'name' => (string) ($folderJson['name'] ?? ''),
            ],
        ];
    }

    /**
     * CHỨC NĂNG: Di chuyển trực tiếp tệp đã có sẵn trên Google Drive sang thư mục đích mới
     * (dùng khi tệp đã xóa bản local nhưng người dùng đổi thư mục hoặc đổi Google Drive Folder ID).
     * INPUT: string $accessToken, string $fileId, ?string $newParentId, ?string $oldParentId.
     * OUTPUT: array<string, mixed> metadata tệp sau khi di chuyển. EXCEPTION: RuntimeException.
     */
    public function moveFileToFolder(
        string $accessToken,
        string $fileId,
        ?string $newParentId,
        ?string $oldParentId = null,
    ): array {
        $query = [
            'supportsAllDrives' => 'true',
            'fields'            => 'id,name,parents,webViewLink,webContentLink',
        ];
        if ($newParentId !== null && $newParentId !== '') {
            $query['addParents'] = $newParentId;
        }
        if ($oldParentId !== null && $oldParentId !== '' && $oldParentId !== $newParentId) {
            $query['removeParents'] = $oldParentId;
        }

        $url = self::DRIVE_API_BASE . '/files/' . rawurlencode($fileId) . '?' . http_build_query($query);
        $res = Http::timeout(20)->withToken($accessToken)->patch($url, new \stdClass());

        if (! $res->successful() || ! $res->json('id')) {
            $err = data_get($res->json(), 'error.message') ?? ('HTTP ' . $res->status());
            throw new RuntimeException("Không thể di chuyển tệp [{$fileId}] trên Google Drive: {$err}");
        }

        return $res->json();
    }

    /**
     * CHỨC NĂNG: Bảo đảm cây thư mục con (`visual-styles`, `a/b`) tồn tại dưới rootFolderId.
     * INPUT: string $accessToken, ?string $rootFolderId, string $relativeFolder, ?string $sharedDriveId.
     * OUTPUT: ?string ID thư mục đích trên Drive.
     */
    public function resolveTargetFolderId(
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

    /**
     * CHỨC NĂNG: Tìm hoặc tạo mới một thư mục con trên Google Drive / Shared Drive.
     * INPUT: string $accessToken, string $folderName, ?string $parentId, ?string $sharedDriveId.
     * OUTPUT: string ID thư mục trên Drive. EXCEPTION: RuntimeException khi API lỗi.
     */
    public function findOrCreateFolder(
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

        $searchRes = Http::timeout(15)->withToken($accessToken)->get(self::DRIVE_API_BASE . '/files', $params);
        if (! $searchRes->successful()) {
            $err = data_get($searchRes->json(), 'error.message') ?? ('HTTP ' . $searchRes->status());
            throw new RuntimeException("Không tìm kiếm được thư mục [{$folderName}] trên Drive: {$err}");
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
            throw new RuntimeException("Không tạo được thư mục [{$folderName}] trên Drive: {$err}");
        }

        return (string) $createRes->json('id');
    }

    /**
     * CHỨC NĂNG: Tìm file đã đồng bộ trước đó trên Drive dựa theo appProperties.media_asset_id.
     * INPUT: string $accessToken, int $assetId, ?string $parentId, ?string $sharedDriveId.
     * OUTPUT: ?string file_id trên Drive hoặc null nếu chưa có.
     */
    public function findExistingAssetFileId(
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

        $res = Http::timeout(15)->withToken($accessToken)->get(self::DRIVE_API_BASE . '/files', $params);
        if (! $res->successful()) {
            return null;
        }

        $id = data_get($res->json(), 'files.0.id');

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * CHỨC NĂNG: Ủy quyền upload tệp mới hoặc cập nhật tệp cũ cho GoogleDriveUploader.
     * INPUT: $accessToken, $localPath, $fileName, $mimeType, $parentFolderId, MediaAsset $asset, ?string $existingFileId.
     * OUTPUT: array<string, mixed> metadata trả về từ Google Drive API. EXCEPTION: RuntimeException.
     */
    public function uploadOrUpdateFile(
        string $accessToken,
        string $localPath,
        string $fileName,
        string $mimeType,
        ?string $parentFolderId,
        MediaAsset $asset,
        ?string $existingFileId = null,
    ): array {
        return $this->uploader->uploadOrUpdateFile(
            $accessToken,
            $localPath,
            $fileName,
            $mimeType,
            $parentFolderId,
            $asset,
            $existingFileId,
        );
    }

    /**
     * CHỨC NĂNG: Cấp quyền đọc công khai (anyone/reader) cho tệp vừa đẩy lên Drive.
     * INPUT: string $accessToken, string $fileId. OUTPUT: void (ghi Log::warning nếu thất bại).
     */
    public function ensurePublicReaderPermission(string $accessToken, string $fileId): void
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
     * CHỨC NĂNG: Tải nội dung nhị phân của tệp trên Drive (hỗ trợ header HTTP Range cho stream).
     * INPUT: string $accessToken, string $fileId, ?string $rangeHeader.
     * OUTPUT: array{ok: bool, status: int, body?: string, content_type?: string, content_range?: ?string, message?: string}.
     */
    public function downloadFile(string $accessToken, string $fileId, ?string $rangeHeader = null): array
    {
        $request = Http::timeout(60)->withToken($accessToken);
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
     * CHỨC NĂNG: Chuyển mảng kết quả downloadFile() sang PHP stream `php://temp` để đọc tuần tự.
     * INPUT: array<string, mixed> $downloaded. OUTPUT: resource. EXCEPTION: RuntimeException.
     *
     * @return resource
     */
    public function createReadStreamFromDownload(array $downloaded)
    {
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
     * CHỨC NĂNG: Xóa tệp vật lý trên Google Drive theo fileId (coi 404 như đã xóa thành công).
     * INPUT: string $accessToken, string $fileId. OUTPUT: bool.
     */
    public function deleteFile(string $accessToken, string $fileId): bool
    {
        $res = Http::timeout(20)
            ->withToken($accessToken)
            ->delete(self::DRIVE_API_BASE . '/files/' . rawurlencode($fileId), [
                'supportsAllDrives' => 'true',
            ]);

        return $res->successful() || $res->status() === 404;
    }

    /**
     * CHỨC NĂNG: Escape dấu gạch chéo ngược và nháy đơn trong câu truy vấn `q` của Drive API.
     * INPUT: string $value. OUTPUT: string.
     */
    protected function escapeDriveQueryValue(string $value): string
    {
        return str_replace(['\\', "'"], ['\\\\', "\\'"], $value);
    }
}
