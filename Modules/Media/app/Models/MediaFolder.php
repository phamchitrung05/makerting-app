<?php

namespace Modules\Media\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model `MediaFolder` lưu danh mục thư mục Media và
 * liên kết Google Drive Folder ID tương ứng.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - casts(): ép kiểu `is_custom_drive_folder` (boolean) và `created_by` (integer).
 * - extractGoogleDriveFolderId(?string $raw): trích xuất Folder ID từ chuỗi ID thuần hoặc URL Drive.
 * =====================================================================
 */
class MediaFolder extends Model
{
    protected $table = 'media_folders';

    protected $fillable = [
        'path',
        'name',
        'google_drive_folder_id',
        'google_drive_folder_name',
        'is_custom_drive_folder',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'is_custom_drive_folder' => 'boolean',
            'created_by'             => 'integer',
        ];
    }

    /**
     * CHỨC NĂNG: Trích xuất Google Drive Folder ID từ ID thuần hoặc link URL Drive.
     * Ví dụ: `https://drive.google.com/drive/folders/1AbC_xYz?usp=sharing` -> `1AbC_xYz`.
     * INPUT: ?string $raw. OUTPUT: ?string.
     */
    public static function extractGoogleDriveFolderId(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('#/folders/([a-zA-Z0-9_-]+)#', $trimmed, $m) === 1) {
            return $m[1];
        }

        if (preg_match('#[?&]id=([a-zA-Z0-9_-]+)#', $trimmed, $m) === 1) {
            return $m[1];
        }

        if (preg_match('/^[a-zA-Z0-9_-]{6,191}$/', $trimmed) === 1) {
            return $trimmed;
        }

        return null;
    }
}
