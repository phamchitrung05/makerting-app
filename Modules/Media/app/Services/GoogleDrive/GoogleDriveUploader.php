<?php

namespace Modules\Media\Services\GoogleDrive;

use Illuminate\Support\Facades\Http;
use Modules\Media\Models\MediaAsset;
use RuntimeException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Giao thức upload tệp lên Google Drive API v3.
 * =====================================================================
 * Tách riêng 2 chiến lược upload theo dung lượng:
 * - Multipart (<= 5MB): gửi JSON metadata + nội dung nhị phân trong 1 request.
 * - Resumable (> 5MB) : khởi tạo session rồi truyền tuần tự từng chunk 4MB.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - uploadOrUpdateFile() : Chọn multipart hoặc resumable dựa trên filesize().
 * - uploadMultipart()    : Gửi request multipart/related 1 lượt.
 * - uploadResumable()    : Khởi tạo upload session và đẩy từng chunk 4MB.
 * =====================================================================
 */
class GoogleDriveUploader
{
    private const DRIVE_UPLOAD_BASE = 'https://www.googleapis.com/upload/drive/v3';
    private const MULTIPART_THRESHOLD_BYTES = 5 * 1024 * 1024;
    private const RESUMABLE_CHUNK_BYTES = 4 * 1024 * 1024;
    private const RESPONSE_FIELDS = 'id,name,size,mimeType,webViewLink,webContentLink,parents';

    /**
     * CHỨC NĂNG: Upload tệp mới hoặc cập nhật tệp cũ (tự chọn multipart <= 5MB hoặc resumable > 5MB).
     * INPUT: $accessToken, $localPath, $fileName, $mimeType, $parentFolderId, MediaAsset $asset, ?string $existingFileId.
     * OUTPUT: array<string, mixed> metadata file trả về từ Google Drive API.
     * EXCEPTION: RuntimeException khi không đọc được file hoặc API trả lỗi.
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
        $size = filesize($localPath);
        if ($size === false) {
            throw new RuntimeException("Không đọc được kích thước file [{$localPath}].");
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
     * CHỨC NĂNG: Upload multipart/related 1 lượt cho tệp kích thước <= 5MB.
     * INPUT: $accessToken, $localPath, $mimeType, array<string, mixed> $metadata, ?string $existingFileId.
     * OUTPUT: array<string, mixed>. EXCEPTION: RuntimeException.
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
            throw new RuntimeException("Không đọc được nội dung file [{$localPath}].");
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

        $fields = self::RESPONSE_FIELDS;
        $url = $existingFileId !== null
            ? self::DRIVE_UPLOAD_BASE . '/files/' . rawurlencode($existingFileId) . "?uploadType=multipart&supportsAllDrives=true&fields={$fields}"
            : self::DRIVE_UPLOAD_BASE . "/files?uploadType=multipart&supportsAllDrives=true&fields={$fields}";

        $request = Http::timeout(60)
            ->withToken($accessToken)
            ->withBody($body, "multipart/related; boundary={$boundary}");

        $res = $existingFileId !== null ? $request->patch($url) : $request->post($url);

        if (! $res->successful() || ! $res->json('id')) {
            $err = data_get($res->json(), 'error.message') ?? ('HTTP ' . $res->status());
            throw new RuntimeException("Upload Google Drive thất bại: {$err}");
        }

        return (array) $res->json();
    }

    /**
     * CHỨC NĂNG: Upload resumable theo từng chunk 4MB cho tệp lớn hơn 5MB.
     * INPUT: $accessToken, $localPath, $mimeType, int $totalSize, array<string, mixed> $metadata, ?string $existingFileId.
     * OUTPUT: array<string, mixed>. EXCEPTION: RuntimeException.
     */
    protected function uploadResumable(
        string $accessToken,
        string $localPath,
        string $mimeType,
        int $totalSize,
        array $metadata,
        ?string $existingFileId = null,
    ): array {
        $fields = self::RESPONSE_FIELDS;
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
            throw new RuntimeException("Không khởi tạo được phiên resumable upload Google Drive: {$err}");
        }

        $handle = fopen($localPath, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Không mở được stream file [{$localPath}].");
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
                    throw new RuntimeException("Upload chunk Google Drive thất bại ở byte {$offset}: {$err}");
                }

                $offset += $chunkLen;
            }

            if ($lastResponse === null || ! $lastResponse->successful() || ! $lastResponse->json('id')) {
                throw new RuntimeException('Upload resumable Google Drive kết thúc nhưng không nhận được thông tin tệp.');
            }

            return (array) $lastResponse->json();
        } finally {
            fclose($handle);
        }
    }
}
