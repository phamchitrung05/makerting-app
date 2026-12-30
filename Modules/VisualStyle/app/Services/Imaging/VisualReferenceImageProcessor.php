<?php

namespace Modules\VisualStyle\Services\Imaging;

use GdImage;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ xử lý ảnh tham chiếu thuần GD dùng chung cho giải mã
 * DNA và tạo ảnh phương án (`VisualReferenceImageProcessor`).
 * =====================================================================
 *
 * Class thuần GD, không phụ thuộc DB/HTTP và không import module khác.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - isValidCropRect()   : kiểm tra mảng vùng cắt đủ 4 khóa số hữu hạn và width/height > 0.
 * - hasEffectiveCrop()  : kiểm tra vùng cắt hợp lệ và khác toàn ảnh (ngưỡng 0.001 / 0.999).
 * - toJpeg()            : cắt ảnh theo `crop_rect`, thu gọn cạnh dài, đặt nền trắng cho PNG
 *                         trong suốt và xuất JPEG sạch metadata.
 * - openUprightImage()  : mở ảnh và xoay theo EXIF cho khớp hình người dùng nhìn thấy.
 * =====================================================================
 */
class VisualReferenceImageProcessor
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra vùng cắt có đủ 4 khóa số hữu hạn hợp lệ và kích thước > 0.
     * =====================================================================
     * INPUT : ?array<string, mixed> $cropRect.
     * OUTPUT: bool.
     * SIDE EFFECT: không.
     * =====================================================================
     *
     * @param  array<string, mixed>|null  $cropRect
     */
    public function isValidCropRect(?array $cropRect): bool
    {
        if (! is_array($cropRect)) {
            return false;
        }

        foreach (['x', 'y', 'width', 'height'] as $key) {
            if (! array_key_exists($key, $cropRect) || ! $this->isFiniteNumber($cropRect[$key])) {
                return false;
            }
        }

        return (float) $cropRect['width'] > 0.0 && (float) $cropRect['height'] > 0.0;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra vùng cắt đủ 4 khóa số hợp lệ, width/height > 0
     *            và khác toàn ảnh (ngưỡng 0.001 / 0.999).
     * =====================================================================
     * INPUT : ?array<string, mixed> $cropRect.
     * OUTPUT: bool.
     * SIDE EFFECT: không.
     * =====================================================================
     *
     * @param  array<string, mixed>|null  $cropRect
     */
    public function hasEffectiveCrop(?array $cropRect): bool
    {
        if (! $this->isValidCropRect($cropRect)) {
            return false;
        }

        return (float) $cropRect['x'] > 0.001
            || (float) $cropRect['y'] > 0.001
            || (float) $cropRect['width'] < 0.999
            || (float) $cropRect['height'] < 0.999;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cắt ảnh theo `$cropRect` (null = giữ nguyên khung), thu cạnh dài
     *            <= `$maxDimension`, tô nền trắng cho PNG trong suốt và xuất JPEG.
     * =====================================================================
     * INPUT : string $binary, ?array<string, mixed> $cropRect, int $maxDimension, int $quality.
     * OUTPUT: ?string byte JPEG, hoặc null khi thiếu GD / ảnh lỗi / `$cropRect` khác null mà không hợp lệ.
     * SIDE EFFECT: cấp phát và giải phóng tài nguyên ảnh GD trong `finally`.
     * =====================================================================
     *
     * @param  array<string, mixed>|null  $cropRect
     */
    public function toJpeg(
        string $binary,
        ?array $cropRect = null,
        int $maxDimension = 1280,
        int $quality = 85,
    ): ?string {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagejpeg')) {
            return null;
        }

        if ($cropRect !== null && ! $this->isValidCropRect($cropRect)) {
            return null;
        }

        if ($binary === '') {
            return null;
        }

        $src = $this->openUprightImage($binary);
        if ($src === null) {
            return null;
        }

        try {
            $srcW = imagesx($src);
            $srcH = imagesy($src);
            if ($srcW < 1 || $srcH < 1) {
                return null;
            }

            $sx = 0;
            $sy = 0;
            $sw = $srcW;
            $sh = $srcH;
            if ($cropRect !== null && $this->hasEffectiveCrop($cropRect)) {
                $sx = max(0, min($srcW - 1, (int) round((float) $cropRect['x'] * $srcW)));
                $sy = max(0, min($srcH - 1, (int) round((float) $cropRect['y'] * $srcH)));
                $sw = max(1, min($srcW - $sx, (int) round((float) $cropRect['width'] * $srcW)));
                $sh = max(1, min($srcH - $sy, (int) round((float) $cropRect['height'] * $srcH)));
            }

            $maxDim = max(1, $maxDimension);
            $scale = min(1.0, $maxDim / (float) max($sw, $sh));
            $dstW = max(1, (int) round($sw * $scale));
            $dstH = max(1, (int) round($sh * $scale));

            $dst = imagecreatetruecolor($dstW, $dstH);
            if ($dst === false) {
                return null;
            }

            try {
                imagealphablending($dst, true);
                $white = imagecolorallocate($dst, 255, 255, 255);
                imagefilledrectangle($dst, 0, 0, $dstW, $dstH, $white);
                imagecopyresampled($dst, $src, 0, 0, $sx, $sy, $dstW, $dstH, $sw, $sh);

                $jpegQuality = max(0, min(100, $quality));
                ob_start();
                $ok = imagejpeg($dst, null, $jpegQuality);
                $jpegBytes = (string) ob_get_clean();
            } finally {
                imagedestroy($dst);
            }

            return ($ok && $jpegBytes !== '') ? $jpegBytes : null;
        } finally {
            imagedestroy($src);
        }
    }

    /**
     * CHỨC NĂNG: Mở ảnh và xoay/lật theo EXIF. Trình duyệt và Python đều hiển thị ảnh đã xoay,
     *            nên vùng cắt chỉ đúng khi GD cũng dùng chiều ảnh đó (ảnh chụp điện thoại).
     * INPUT : string $binary. OUTPUT: ?GdImage, null khi không đọc được ảnh. SIDE EFFECT: không.
     */
    private function openUprightImage(string $binary): ?GdImage
    {
        $image = @imagecreatefromstring($binary);
        if ($image === false) {
            return null;
        }
        if (! function_exists('exif_read_data') || ! str_starts_with($binary, "\xFF\xD8")) {
            return $image;
        }

        $stream = fopen('php://temp', 'r+b');
        fwrite($stream, $binary);
        rewind($stream);
        $exif = @exif_read_data($stream);
        fclose($stream);

        $orientation = (int) ($exif['Orientation'] ?? 1);
        $angle = [3 => 180, 4 => 180, 5 => 270, 6 => 270, 7 => 90, 8 => 90][$orientation] ?? 0;
        if ($angle !== 0) {
            $image = imagerotate($image, $angle, 0) ?: $image;
        }
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }

        return $image;
    }

    /** CHỨC NĂNG: Kiểm tra giá trị là số hữu hạn hợp lệ (loại trừ boolean, chuỗi rỗng, NaN/INF). */
    private function isFiniteNumber(mixed $value): bool
    {
        if (! is_int($value) && ! is_float($value) && ! (is_string($value) && is_numeric($value))) {
            return false;
        }

        return is_finite((float) $value);
    }
}
