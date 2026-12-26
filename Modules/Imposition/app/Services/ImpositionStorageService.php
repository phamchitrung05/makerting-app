<?php

namespace Modules\Imposition\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service quản lý lưu trữ & path-jail cục bộ cho module
 * Imposition (`storage/app/imposition`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - storageRoot(): trả đường dẫn gốc đã chuẩn hóa của kho lưu trữ.
 * - storeProjectUpload(): lưu ảnh gốc khách tải lên vào `uploads/project_{id}/`.
 * - deleteProjectDirectories(): dọn toàn bộ thư mục upload/export của 1 dự án.
 * - resolveStoredFilePath(): xác minh & trả đường dẫn thật nằm nghiêm ngặt trong path-jail.
 * =====================================================================
 */
class ImpositionStorageService
{
    /**
     * CHỨC NĂNG: Trả đường dẫn tuyệt đối thư mục gốc `storage/app/imposition`.
     * INPUT : không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function storageRoot(): string
    {
        return rtrim((string) config('imposition.storage.root', storage_path('app/imposition')), '/\\');
    }

    /**
     * CHỨC NĂNG: Lưu file ảnh gốc upload vào thư mục path-jail `uploads/project_{id}/`.
     * INPUT : int $projectId, UploadedFile $imageFile.
     * OUTPUT: string (đường dẫn tương đối). SIDE EFFECT: ghi đĩa cục bộ.
     */
    public function storeProjectUpload(int $projectId, UploadedFile $imageFile): string
    {
        $subdir = trim((string) config('imposition.storage.uploads_subdir', 'uploads'), '/\\');
        $relDir = $subdir . '/project_' . $projectId;
        $targetDir = $this->storageRoot() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relDir);
        File::ensureDirectoryExists($targetDir);

        $ext = strtolower($imageFile->getClientOriginalExtension() ?: 'png');
        if (! in_array($ext, ['png', 'jpg', 'jpeg', 'webp'], true)) {
            $ext = 'png';
        }
        $filename = 'item_' . now()->format('YmdHis') . '_' . Str::lower(Str::random(6)) . '.' . $ext;
        $imageFile->move($targetDir, $filename);

        return $relDir . '/' . $filename;
    }

    /**
     * CHỨC NĂNG: Sao chép an toàn 1 ảnh nội bộ (trong `storage/` hoặc `public/storage/`)
     *            vào path-jail `uploads/project_{id}/` để Agent phân tích mà không đọc ra ngoài app.
     * INPUT : int $projectId, string $sourcePath.
     * OUTPUT: string (đường dẫn tương đối tính từ `storage.root`). SIDE EFFECT: sao chép file.
     * EXCEPTION: RuntimeException nếu file không tồn tại hoặc nằm ngoài phạm vi lưu trữ cho phép.
     */
    public function importLocalImageToProject(int $projectId, string $sourcePath): string
    {
        $raw = trim(str_replace('\\', '/', $sourcePath));
        if ($raw === '' || str_contains($raw, '..') || str_contains($raw, "\0")) {
            throw new RuntimeException('Đường dẫn ảnh mẫu không hợp lệ.');
        }

        // Hỗ trợ đường dẫn tuyệt đối trong storage/, đường dẫn tương đối trong storage/app/public hoặc storage/app/imposition
        $candidates = [];
        if (is_file($raw)) {
            $candidates[] = $raw;
        }
        $trimmed = ltrim($raw, '/');
        if (str_starts_with($trimmed, 'storage/')) {
            $candidates[] = storage_path('app/public/' . substr($trimmed, strlen('storage/')));
        }
        $candidates[] = storage_path('app/public/' . $trimmed);
        $candidates[] = storage_path('app/' . $trimmed);
        $candidates[] = $this->storageRoot() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $trimmed);

        $resolved = null;
        foreach ($candidates as $cand) {
            $real = realpath($cand);
            if ($real !== false && is_file($real)) {
                $resolved = $real;
                break;
            }
        }
        if ($resolved === null) {
            throw new RuntimeException('Không tìm thấy ảnh mẫu để phân tích đường bế.');
        }

        $allowedRoots = array_filter([
            realpath(storage_path('app')),
            realpath($this->storageRoot()),
            realpath(public_path('storage')),
        ]);
        $normResolved = strtolower($resolved);
        $insideAllowed = false;
        foreach ($allowedRoots as $root) {
            $normRoot = strtolower(rtrim($root, DIRECTORY_SEPARATOR)) . DIRECTORY_SEPARATOR;
            if (str_starts_with($normResolved, $normRoot)) {
                $insideAllowed = true;
                break;
            }
        }
        if (! $insideAllowed) {
            throw new RuntimeException('Từ chối đọc ảnh ngoài thư mục lưu trữ được phép của hệ thống.');
        }

        $ext = strtolower(pathinfo($resolved, PATHINFO_EXTENSION) ?: 'png');
        if (! in_array($ext, ['png', 'jpg', 'jpeg', 'webp'], true)) {
            throw new RuntimeException('Chỉ hỗ trợ ảnh định dạng PNG, JPG, JPEG hoặc WEBP.');
        }

        $subdir = trim((string) config('imposition.storage.uploads_subdir', 'uploads'), '/\\');
        $relDir = $subdir . '/project_' . $projectId;
        $targetDir = $this->storageRoot() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relDir);
        File::ensureDirectoryExists($targetDir);

        $filename = 'item_' . now()->format('YmdHis') . '_' . Str::lower(Str::random(6)) . '.' . $ext;
        File::copy($resolved, $targetDir . DIRECTORY_SEPARATOR . $filename);

        return $relDir . '/' . $filename;
    }

    /**
     * CHỨC NĂNG: Xóa thư mục `uploads/project_{id}` và `exports/{code}` của 1 phiên bình.
     * INPUT : int $projectId, string $code. OUTPUT: void. SIDE EFFECT: xóa thư mục đĩa cục bộ.
     */
    public function deleteProjectDirectories(int $projectId, string $code): void
    {
        $root = $this->storageRoot();
        $uploadDir = $root . DIRECTORY_SEPARATOR . trim((string) config('imposition.storage.uploads_subdir', 'uploads'), '/\\') . DIRECTORY_SEPARATOR . 'project_' . $projectId;
        $exportDir = $root . DIRECTORY_SEPARATOR . trim((string) config('imposition.storage.exports_subdir', 'exports'), '/\\') . DIRECTORY_SEPARATOR . $code;

        if (File::isDirectory($uploadDir)) {
            File::deleteDirectory($uploadDir);
        }
        if (File::isDirectory($exportDir)) {
            File::deleteDirectory($exportDir);
        }
    }

    /**
     * CHỨC NĂNG: Xác minh và trả đường dẫn tuyệt đối nằm nghiêm ngặt bên trong `storage.root`.
     * INPUT : string $relativePath. OUTPUT: string (đường dẫn thật).
     * EXCEPTION: RuntimeException nếu vượt path-jail hoặc tệp không tồn tại.
     */
    public function resolveStoredFilePath(string $relativePath): string
    {
        $clean = ltrim(str_replace('\\', '/', trim($relativePath)), '/');
        if ($clean === '' || str_contains($clean, '..') || str_contains($clean, "\0")) {
            throw new RuntimeException('Đường dẫn tệp không hợp lệ.');
        }

        $rootReal = realpath($this->storageRoot());
        if ($rootReal === false) {
            throw new RuntimeException('Thư mục lưu trữ Imposition chưa được khởi tạo.');
        }

        $candidateReal = realpath($rootReal . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $clean));
        if ($candidateReal === false || ! is_file($candidateReal)) {
            throw new RuntimeException('Không tìm thấy tệp trên hệ thống lưu trữ.');
        }

        $normRoot = strtolower(rtrim($rootReal, DIRECTORY_SEPARATOR)) . DIRECTORY_SEPARATOR;
        if (! str_starts_with(strtolower($candidateReal), $normRoot)) {
            throw new RuntimeException('Từ chối truy cập tệp ngoài thư mục lưu trữ được cấp phép.');
        }

        return $candidateReal;
    }
}
