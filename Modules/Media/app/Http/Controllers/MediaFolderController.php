<?php

namespace Modules\Media\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Media\Services\GoogleDriveStorageService;
use Modules\Media\Services\MediaAssetQueryService;
use Modules\Media\Services\MediaFolderService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller quản lý thư mục Media (`media_folders`) —
 * tạo thư mục mới, gắn/sửa Google Drive Folder ID, đồng bộ thư mục và xóa thư mục.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - store()     : Tạo thư mục mới (tự tạo trên Google Drive nếu không nhập ID riêng).
 * - update()    : Gắn, đổi hoặc gỡ Google Drive Folder ID riêng cho 1 thư mục.
 * - destroy()   : Xóa thư mục theo chế độ an toàn (`move_to_parent` | `trash_assets`).
 * - syncDrive() : Đồng bộ ngay toàn bộ tệp thuộc 1 thư mục lên Google Drive.
 * =====================================================================
 */
class MediaFolderController extends Controller
{
    public function __construct(
        protected readonly MediaFolderService $folders,
        protected readonly MediaAssetQueryService $queries,
        protected readonly GoogleDriveStorageService $googleDrive,
    ) {}

    /**
     * CHỨC NĂNG: Tạo thư mục Media mới (hỗ trợ tạo con theo `parent_path` + `name` hoặc `path`).
     * INPUT: Request (`name` hoặc `path`, `parent_path` nullable, `google_drive_folder_id` nullable).
     * OUTPUT: JsonResponse (201) gồm `folder`, `folders` mới nhất và `drive_warning` nếu có.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name'                   => ['nullable', 'string', 'max:60'],
            'parent_path'            => ['nullable', 'string', 'max:100'],
            'path'                   => ['nullable', 'string', 'max:120'],
            'google_drive_folder_id' => ['nullable', 'string', 'max:255'],
        ]);

        $rawPath = trim((string) ($validated['path'] ?? ''));
        if ($rawPath === '') {
            $name = trim((string) ($validated['name'] ?? ''), '/ ');
            $parent = trim((string) ($validated['parent_path'] ?? ''), '/ ');
            $rawPath = ($parent !== '' && $parent !== 'root') ? "{$parent}/{$name}" : $name;
        }

        try {
            $result = $this->folders->createFolder(
                rawPath: $rawPath,
                rawDriveInput: $validated['google_drive_folder_id'] ?? null,
                userId: $request->user()?->id,
            );
        } catch (InvalidArgumentException $e) {
            return BaseResponse::error($e->getMessage(), 422);
        }

        $folder = $result['folder'];
        $message = $result['drive_warning']
            ? "Đã tạo thư mục \"{$folder->path}\". ({$result['drive_warning']})"
            : "Đã tạo thư mục \"{$folder->path}\" thành công.";

        return BaseResponse::created([
            'folder'        => $folder,
            'folders'       => $this->queries->folderTreeCounts(),
            'drive_warning' => $result['drive_warning'],
        ], $message);
    }

    /**
     * CHỨC NĂNG: Gắn, đổi hoặc gỡ `google_drive_folder_id` riêng cho 1 thư mục.
     * INPUT: Request (`path`, `google_drive_folder_id` nullable).
     * OUTPUT: JsonResponse gồm `folder`, `folders`, `drive_warning`, `queued_sync_count`.
     */
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'path'                   => ['required', 'string', 'max:120'],
            'google_drive_folder_id' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $result = $this->folders->updateFolderDriveConfig(
                rawPath: (string) $validated['path'],
                rawDriveInput: $validated['google_drive_folder_id'] ?? null,
                userId: $request->user()?->id,
            );
        } catch (InvalidArgumentException $e) {
            return BaseResponse::error($e->getMessage(), 422);
        }

        $folder = $result['folder'];
        $message = $folder->google_drive_folder_id
            ? "Đã gắn Google Drive Folder ID cho thư mục \"{$folder->path}\"."
            : "Đã gỡ Google Drive Folder ID riêng của thư mục \"{$folder->path}\" (dùng thư mục mặc định).";

        return BaseResponse::success([
            'folder'            => $folder,
            'folders'           => $this->queries->folderTreeCounts(),
            'drive_warning'     => $result['drive_warning'],
            'queued_sync_count' => $result['queued_sync_count'],
        ], $message);
    }

    /**
     * CHỨC NĂNG: Xóa thư mục Media theo chế độ an toàn (`move_to_parent` | `trash_assets`).
     * INPUT: Request (`path`, `mode` default `'move_to_parent'`).
     * OUTPUT: JsonResponse gồm thống kê xóa và cây `folders` mới nhất.
     */
    public function destroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'path' => ['required', 'string', 'max:120'],
            'mode' => ['nullable', 'string', 'in:move_to_parent,trash_assets'],
        ]);

        $mode = (string) ($validated['mode'] ?? 'move_to_parent');

        try {
            $summary = $this->folders->deleteFolder((string) $validated['path'], $mode);
        } catch (InvalidArgumentException $e) {
            return BaseResponse::error($e->getMessage(), 422);
        }

        return BaseResponse::success([
            'summary' => $summary,
            'folders' => $this->queries->folderTreeCounts(),
            'stats'   => $this->queries->libraryStats(),
        ], "Đã xóa thư mục \"{$validated['path']}\".");
    }

    /**
     * CHỨC NĂNG: Đồng bộ ngay các tệp trong 1 thư mục cụ thể lên Google Drive.
     * INPUT: Request (`path`, `force` nullable boolean).
     * OUTPUT: JsonResponse báo cáo kết quả đồng bộ thư mục.
     */
    public function syncDrive(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'path'  => ['required', 'string', 'max:120'],
            'force' => ['nullable', 'boolean'],
        ]);

        try {
            $normalizedPath = $this->folders->normalizeFolderPath((string) $validated['path']);
        } catch (InvalidArgumentException $e) {
            return BaseResponse::error($e->getMessage(), 422);
        }

        $summary = $this->googleDrive->syncFolderMedia(
            folderPath: $normalizedPath,
            force: (bool) ($validated['force'] ?? false),
        );

        if (! ($summary['ok'] ?? false) && ($summary['total'] ?? 0) === 0) {
            return BaseResponse::error((string) ($summary['message'] ?? 'Không thể đồng bộ thư mục lên Google Drive.'), 422);
        }

        return BaseResponse::success($summary, (string) ($summary['message'] ?? 'Đã đồng bộ thư mục lên Google Drive.'));
    }
}
