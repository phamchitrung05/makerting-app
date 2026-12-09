<?php

namespace Modules\Media\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Media\Models\MediaAsset;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service phản hồi stream file vật lý Spatie (HTTP Range 206/416).
 * =====================================================================
 * Đảm nhận toàn bộ logic dựng security headers, chặn inline SVG/HTML,
 * phát stream từng phần (HTTP Range bytes=start-end) từ disk local và
 * fallback tải/stream từ Google Drive khi file local đã được giải phóng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - streamAsset()           : Kiểm tra mediaFile() của MediaAsset rồi gọi streamMediaFile().
 * - streamMediaFile()       : Điểm vào chính trả StreamedResponse / Response / JsonResponse lỗi.
 * - buildBaseHeaders()      : Dựng tập header bảo mật, Content-Type an toàn và Cache-Control.
 * - streamFromGoogleDrive() : Fallback đọc tệp từ Google Drive khi tệp local không còn.
 * - parseByteRange()        : Phân tích header `Range: bytes=start-end` đơn phần theo RFC 9110.
 * =====================================================================
 */
class MediaStreamResponder
{
    /**
     * Các MIME có thể chạy mã script inline — ép trả octet-stream khi stream.
     *
     * @var string[]
     */
    private const UNSAFE_INLINE_MIMES = [
        'image/svg+xml',
        'text/html',
        'application/xhtml+xml',
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra sự tồn tại file vật lý của MediaAsset rồi phát stream.
     * =====================================================================
     * INPUT: MediaAsset $asset, Request $request, bool $publicCache.
     * OUTPUT: Response (StreamedResponse 200/206, Response 416, hoặc BaseResponse::error 404/502).
     * =====================================================================
     */
    public function streamAsset(MediaAsset $asset, Request $request, bool $publicCache = false): Response
    {
        $media = $asset->mediaFile();
        if (! $media) {
            return BaseResponse::error('Asset chưa có file vật lý.', 404);
        }

        return $this->streamMediaFile($media, $request, $publicCache);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Stream file vật lý Spatie có hỗ trợ HTTP Range (206 / 416)
     * và fallback đọc từ Google Drive khi file local đã được giải phóng.
     * =====================================================================
     * INPUT: Media $media, Request $request (?download=1, header Range), bool $publicCache.
     * OUTPUT: Response (StreamedResponse 200/206, Response 416, hoặc BaseResponse::error 404/502).
     * SIDE EFFECT: Mở luồng đọc file từ disk local hoặc gọi GoogleDriveStorageService khi fallback.
     * =====================================================================
     */
    public function streamMediaFile(Media $media, Request $request, bool $publicCache = false): Response
    {
        $disk = $media->disk;
        $path = $media->getPathRelativeToRoot();
        $filesystem = Storage::disk($disk);
        $rangeHeader = $request->header('Range');
        $baseHeaders = $this->buildBaseHeaders($media, $request->boolean('download'), $publicCache);

        if (! $filesystem->exists($path)) {
            return $this->streamFromGoogleDrive($media, $disk, $rangeHeader, $baseHeaders);
        }

        $fileSize = (int) $filesystem->size($path);
        $start = 0;
        $end = max(0, $fileSize - 1);
        $status = 200;

        if (is_string($rangeHeader) && trim($rangeHeader) !== '') {
            $trimmedRange = trim($rangeHeader);

            // Chỉ xử lý đơn vị bytes=; các multi-range có dấu phẩy giữ nguyên 200 theo RFC 9110.
            if (str_starts_with(strtolower($trimmedRange), 'bytes=') && ! str_contains($trimmedRange, ',')) {
                $parsed = $this->parseByteRange($trimmedRange, $fileSize);
                if ($parsed === null) {
                    return response('', 416, array_merge($baseHeaders, [
                        'Content-Range' => "bytes */{$fileSize}",
                    ]));
                }

                [$start, $end] = $parsed;
                $status = 206;
            }
        }

        $stream = $filesystem->readStream($path);
        if ($stream === false || $stream === null || ! is_resource($stream)) {
            return BaseResponse::error(
                "File vật lý của asset này không còn trên disk ({$disk}).",
                404,
            );
        }

        $length = $fileSize === 0 ? 0 : ($end - $start + 1);
        $headers = array_merge($baseHeaders, [
            'Content-Length' => (string) $length,
        ]);

        if ($status === 206) {
            $headers['Content-Range'] = "bytes {$start}-{$end}/{$fileSize}";
        }

        return new StreamedResponse(function () use ($stream, $start, $length): void {
            $chunkSize = 65536;

            if ($start > 0) {
                $meta = stream_get_meta_data($stream);
                if (! empty($meta['seekable'])) {
                    fseek($stream, $start);
                } else {
                    $toSkip = $start;
                    while ($toSkip > 0 && ! feof($stream)) {
                        $skipped = fread($stream, min($chunkSize, $toSkip));
                        if ($skipped === false || $skipped === '') {
                            break;
                        }
                        $toSkip -= strlen($skipped);
                    }
                }
            }

            $remaining = $length;
            while ($remaining > 0 && ! feof($stream)) {
                $buffer = fread($stream, min($chunkSize, $remaining));
                if ($buffer === false || $buffer === '') {
                    break;
                }
                echo $buffer;
                $remaining -= strlen($buffer);
            }

            fclose($stream);
        }, $status, $headers);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Dựng bộ header cơ bản (MIME an toàn, Content-Disposition, Cache, CSP).
     * =====================================================================
     * INPUT: Media $media, bool $download, bool $publicCache.
     * OUTPUT: array<string, string>.
     * =====================================================================
     */
    private function buildBaseHeaders(Media $media, bool $download, bool $publicCache): array
    {
        // Content-Type: ép octet-stream cho SVG/HTML (chặn inline JS execute).
        $mime = $media->mime_type ?: 'application/octet-stream';
        $safeMime = in_array($mime, self::UNSAFE_INLINE_MIMES, true)
            ? 'application/octet-stream'
            : $mime;

        return [
            'Content-Type' => $safeMime,
            'Content-Disposition' => ($download ? 'attachment' : 'inline') .
                '; filename="' . addslashes($media->file_name) . '"',
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => $publicCache ? 'public, max-age=86400' : 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; media-src 'self'",
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Fallback tải nội dung tệp từ Google Drive khi tệp local đã giải phóng.
     * =====================================================================
     * INPUT: Media $media, string $disk, mixed $rangeHeader, array<string, string> $baseHeaders.
     * OUTPUT: Response (200/206 hoặc BaseResponse::error 404/502).
     * SIDE EFFECT: Gọi GoogleDriveStorageService::downloadFile() qua container.
     * =====================================================================
     */
    private function streamFromGoogleDrive(Media $media, string $disk, mixed $rangeHeader, array $baseHeaders): Response
    {
        $driveFileId = $media->getCustomProperty('google_drive.file_id');
        if (! is_string($driveFileId) || $driveFileId === '') {
            return BaseResponse::error(
                "File vật lý của asset này không còn trên disk ({$disk}).",
                404,
            );
        }

        $downloaded = app(GoogleDriveStorageService::class)->downloadFile(
            $driveFileId,
            is_string($rangeHeader) && trim($rangeHeader) !== '' ? trim($rangeHeader) : null,
        );

        if (! ($downloaded['ok'] ?? false)) {
            return BaseResponse::error(
                (string) ($downloaded['message'] ?? 'Không tải được tệp từ Google Drive.'),
                (int) ($downloaded['status'] ?? 502),
            );
        }

        $body = (string) ($downloaded['body'] ?? '');
        $headers = array_merge($baseHeaders, [
            'Content-Length' => (string) strlen($body),
        ]);
        if (! empty($downloaded['content_range'])) {
            $headers['Content-Range'] = $downloaded['content_range'];
        }

        return response($body, (int) ($downloaded['status'] ?? 200), $headers);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Parse header `Range: bytes=start-end` đơn phần; trả null khi không hợp lệ / ngoài tầm.
     * =====================================================================
     * INPUT: string $rangeHeader, int $fileSize.
     * OUTPUT: ?array{0: int, 1: int} cặp [start, end] hoặc null (caller trả HTTP 416).
     * =====================================================================
     */
    private function parseByteRange(string $rangeHeader, int $fileSize): ?array
    {
        if ($fileSize <= 0) {
            return null;
        }

        if (! preg_match('/^bytes=(\d*)-(\d*)$/i', $rangeHeader, $matches)) {
            return null;
        }

        $startRaw = $matches[1];
        $endRaw = $matches[2];

        if ($startRaw === '' && $endRaw === '') {
            return null;
        }

        if ($startRaw === '') {
            $suffixLength = (int) $endRaw;
            if ($suffixLength <= 0) {
                return null;
            }

            $start = max(0, $fileSize - $suffixLength);

            return [$start, $fileSize - 1];
        }

        $start = (int) $startRaw;
        if ($start >= $fileSize) {
            return null;
        }

        $end = $endRaw !== '' ? min((int) $endRaw, $fileSize - 1) : ($fileSize - 1);
        if ($end < $start) {
            return null;
        }

        return [$start, $end];
    }
}
