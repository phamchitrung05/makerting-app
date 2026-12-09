<?php

namespace Modules\Media\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Media\Support\MediaMetadataHelper;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate payload chuyển thư mục hàng loạt MediaAsset.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize()        : Cho phép request đi qua (quyền kiểm tra ở middleware).
 * - rules()            : Khai báo luật validate danh sách ids[] và folder đích.
 * - assetIds()         : Trả mảng ID số nguyên đã loại trùng từ payload hợp lệ.
 * - normalizedFolder() : Trả tên folder đích đã chuẩn hóa theo MediaMetadataHelper.
 * =====================================================================
 */
class MediaAssetBulkMoveRequest extends FormRequest
{
    /**
     * CHỨC NĂNG: Cho phép request đi qua lớp FormRequest (middleware permission:media.manage đã kiểm tra).
     * INPUT: không.
     * OUTPUT: bool.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Khai báo quy tắc validate danh sách ID asset (chưa bị soft-delete) và thư mục đích.
     * INPUT: không.
     * OUTPUT: array<string, mixed>.
     */
    public function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer', 'distinct', Rule::exists('media_assets', 'id')->whereNull('deleted_at')],
            'folder' => MediaMetadataHelper::folderRules(['required']),
        ];
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa danh sách ID thành mảng số nguyên duy nhất.
     * INPUT: không.
     * OUTPUT: int[].
     */
    public function assetIds(): array
    {
        /** @var array<int, int|string> $rawIds */
        $rawIds = $this->validated('ids', []);

        return array_values(array_unique(array_map('intval', $rawIds)));
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa tên thư mục đích trước khi cập nhật DB.
     * INPUT: không.
     * OUTPUT: string.
     */
    public function normalizedFolder(): string
    {
        return MediaMetadataHelper::normalizeFolder((string) $this->validated('folder'));
    }
}
