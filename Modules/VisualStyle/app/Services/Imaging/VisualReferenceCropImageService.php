<?php

namespace Modules\VisualStyle\Services\Imaging;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Modules\Media\Contracts\MediaUsageServiceContract;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Media\Models\MediaAsset;
use Modules\VisualStyle\Models\VisualReference;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ tạo URL ký tạm thời (15 phút) và dựng ảnh JPEG
 * đúng vùng đã cắt của `VisualReference` phục vụ Google Lens
 * (`VisualReferenceCropImageService`).
 * =====================================================================
 *
 * Chỉ phục vụ chất liệu có vùng cắt thật (`hasEffectiveCrop`), chưa thu hồi
 * và ảnh trong Media đang công khai; đọc file qua `MediaUsageServiceContract`,
 * giới hạn dung lượng đọc và tổng số điểm ảnh (25 triệu pixel) để bảo vệ
 * bộ nhớ cho route công khai.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - hasEffectiveCrop() : kiểm tra chất liệu có vùng cắt thật khác toàn ảnh.
 * - isShareable()      : điều kiện được đưa vùng cắt ra ngoài (ảnh công khai, chưa thu hồi).
 * - temporaryUrl()     : tạo URL tạm có chữ ký (15 phút) kèm `id` và `revision`.
 * - render()           : đọc stream media và dựng byte JPEG đúng vùng đã cắt.
 * =====================================================================
 */
class VisualReferenceCropImageService
{
    public const ROUTE_NAME = 'api.visual-style.reference-crops.show';

    public const URL_TTL_MINUTES = 15;

    private const MAX_IMAGE_PIXELS = 25_000_000;

    private const DEFAULT_MAX_BYTES = 8 * 1024 * 1024;

    private const OUTPUT_MAX_DIMENSION = 1280;

    private const OUTPUT_JPEG_QUALITY = 85;

    /** CHỨC NĂNG: Nhận các dịch vụ phụ thuộc qua DI. */
    public function __construct(
        private readonly MediaUsageServiceContract $mediaUsage,
        private readonly VisualReferenceImageProcessor $imageProcessor,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra chất liệu có vùng cắt thật khác toàn ảnh hay không.
     * =====================================================================
     * INPUT : VisualReference $reference.
     * OUTPUT: bool.
     * SIDE EFFECT: không.
     * =====================================================================
     */
    public function hasEffectiveCrop(VisualReference $reference): bool
    {
        $cropRect = $reference->crop_rect_json;

        return is_array($cropRect) && $this->imageProcessor->hasEffectiveCrop($cropRect);
    }

    /**
     * CHỨC NĂNG: Chỉ cho đưa vùng cắt ra ngoài khi ảnh gốc đang công khai và chưa thu hồi.
     *            Ảnh riêng tư (mẫu của khách) không bao giờ được gửi cho dịch vụ tìm ảnh.
     * INPUT : VisualReference $reference. OUTPUT: bool. SIDE EFFECT: có thể nạp quan hệ `mediaAsset`.
     */
    private function isShareable(VisualReference $reference): bool
    {
        $asset = $reference->mediaAsset;

        return $asset !== null
            && MediaItemDto::fromModel($asset)->visibility === MediaAsset::VISIBILITY_PUBLIC
            && $reference->status !== VisualReference::STATUS_REVOKED
            && $this->hasEffectiveCrop($reference);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo URL tạm (15 phút) có chữ ký tới ảnh đã cắt; trả null
     *            khi chất liệu không có vùng cắt thật, đã thu hồi hoặc thiếu media.
     * =====================================================================
     * INPUT : VisualReference $reference.
     * OUTPUT: ?string URL tạm có chữ ký kèm `id` và `revision`, hoặc null.
     * SIDE EFFECT: không.
     * =====================================================================
     */
    public function temporaryUrl(VisualReference $reference): ?string
    {
        if (! $this->isShareable($reference)) {
            return null;
        }

        // Ký theo đường dẫn và ghép tên miền từ cấu hình: không phụ thuộc proxy hay header Host của request.
        $signedPath = URL::temporarySignedRoute(
            self::ROUTE_NAME,
            now()->addMinutes(self::URL_TTL_MINUTES),
            [
                'reference' => (int) $reference->id,
                'revision'  => (int) $reference->revision,
            ],
            absolute: false,
        );

        return rtrim((string) config('app.url'), '/') . $signedPath;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Dựng nội dung JPEG của vùng đã cắt; trả null khi không dựng
     *            được (thu hồi, thiếu media, không có vùng cắt thật, vượt quá
     *            giới hạn dung lượng hoặc vượt 25 triệu điểm ảnh). Không ném lỗi ra ngoài.
     * =====================================================================
     * INPUT : VisualReference $reference.
     * OUTPUT: ?string byte JPEG vùng đã cắt, hoặc null.
     * SIDE EFFECT: đọc stream từ Media Library; ghi Log::warning khi đọc/xử lý lỗi bất ngờ.
     * =====================================================================
     */
    public function render(VisualReference $reference): ?string
    {
        if (! $this->isShareable($reference)) {
            return null;
        }

        $mediaAssetId = (int) $reference->media_asset_id;

        /** @var array<string, mixed> $cropRect */
        $cropRect = $reference->crop_rect_json;
        $maxBytes = max(1, (int) config('visualstyle.analysis.max_reference_bytes', self::DEFAULT_MAX_BYTES));

        try {
            $stream = $this->mediaUsage->openReadStream($mediaAssetId);
            if (! is_resource($stream)) {
                return null;
            }

            try {
                $binary = stream_get_contents($stream, $maxBytes + 1);
            } finally {
                fclose($stream);
            }

            if (! is_string($binary) || $binary === '' || strlen($binary) > $maxBytes) {
                return null;
            }

            $imageInfo = @getimagesizefromstring($binary);
            if (! is_array($imageInfo)) {
                return null;
            }

            $width = (int) ($imageInfo[0] ?? 0);
            $height = (int) ($imageInfo[1] ?? 0);
            if ($width < 1 || $height < 1 || ((float) $width * (float) $height) > (float) self::MAX_IMAGE_PIXELS) {
                return null;
            }

            return $this->imageProcessor->toJpeg(
                $binary,
                $cropRect,
                self::OUTPUT_MAX_DIMENSION,
                self::OUTPUT_JPEG_QUALITY,
            );
        } catch (Throwable $e) {
            Log::warning('VisualReferenceCropImageService failed to render cropped reference image', [
                'reference_id'   => $reference->id,
                'media_asset_id' => $mediaAssetId,
                'error'          => $e->getMessage(),
            ]);

            return null;
        }
    }
}
