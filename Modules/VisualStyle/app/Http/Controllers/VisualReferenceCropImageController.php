<?php

namespace Modules\VisualStyle\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Response;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Services\Imaging\VisualReferenceCropImageService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller công khai (ký tạm thời) trả về ảnh JPEG
 * vùng đã cắt của chất liệu tham chiếu (`VisualReferenceCropImageController`).
 * =====================================================================
 *
 * Chỉ phục vụ cho Google Lens (Serper `/lens`) qua URL tạm có chữ ký
 * (`/api/v1/visual-style/reference-crops/{reference}/{revision}`).
 * Tuyệt đối không trả ảnh gốc khi không có vùng cắt thật, sai revision
 * hoặc chất liệu đã thu hồi.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - show() : xác thực trạng thái/revision/vùng cắt và trả về byte JPEG.
 * =====================================================================
 */
class VisualReferenceCropImageController extends Controller
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Trả về ảnh JPEG đúng vùng đã cắt của chất liệu theo `revision`.
     * =====================================================================
     * INPUT : VisualReference $reference, int $revision, VisualReferenceCropImageService $service.
     * OUTPUT: Response JPEG (200) hoặc 404 khi đã thu hồi, lệch revision,
     *         không có vùng cắt thật hoặc không dựng được ảnh.
     * SIDE EFFECT: đọc stream ảnh từ Media Library qua `VisualReferenceCropImageService`.
     * =====================================================================
     */
    public function show(
        VisualReference $reference,
        int $revision,
        VisualReferenceCropImageService $service,
    ): Response {
        if (
            $reference->status === VisualReference::STATUS_REVOKED
            || (int) $reference->revision !== $revision
            || ! $service->hasEffectiveCrop($reference)
        ) {
            abort(404);
        }

        $jpegBytes = $service->render($reference);
        if ($jpegBytes === null) {
            abort(404);
        }

        return response($jpegBytes, 200, [
            'Content-Type'           => 'image/jpeg',
            'Cache-Control'          => 'private, max-age=900',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
