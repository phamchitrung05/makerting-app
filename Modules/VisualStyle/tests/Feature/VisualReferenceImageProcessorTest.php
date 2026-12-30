<?php

namespace Modules\VisualStyle\Tests\Feature;

use Modules\VisualStyle\Services\Imaging\VisualPaletteRoleDetector;
use Modules\VisualStyle\Services\Imaging\VisualReferenceImageProcessor;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử `VisualReferenceImageProcessor` — cắt ảnh theo
 * `crop_rect` sang JPEG, xử lý PNG trong suốt, kiểm tra vùng cắt hợp lệ
 * (`hasEffectiveCrop`) và nhận diện màu nền chủ đạo ở dải viền ngoài
 * (`dominantBorderHex`).
 * =====================================================================
 */
class VisualReferenceImageProcessorTest extends TestCase
{
    /**
     * CHỨC NĂNG: `toJpeg` cắt đúng nửa phải màu xanh từ ảnh nửa trái đỏ / nửa phải xanh,
     *            trả ảnh JPEG đúng kích thước và màu xanh, đồng thời kẹp an toàn khi vượt mép.
     */
    public function test_to_jpeg_crops_right_half_to_expected_dimensions_and_blue_color(): void
    {
        $processor = new VisualReferenceImageProcessor();
        $pngBinary = $this->makeSplitRedBluePng(100, 60);

        $jpegBinary = $processor->toJpeg($pngBinary, [
            'x'      => 0.5,
            'y'      => 0.0,
            'width'  => 0.5,
            'height' => 1.0,
        ]);

        $this->assertNotNull($jpegBinary);

        $cropped = imagecreatefromstring($jpegBinary);
        $this->assertNotFalse($cropped);

        try {
            $this->assertSame(50, imagesx($cropped));
            $this->assertSame(60, imagesy($cropped));

            foreach ([[2, 30], [25, 30], [47, 30]] as [$px, $py]) {
                $rgb = imagecolorat($cropped, $px, $py);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;

                $this->assertLessThan(60, $r, "Điểm ({$px}, {$py}) không được lẫn nửa trái màu đỏ.");
                $this->assertGreaterThan(50, $g);
                $this->assertGreaterThan(180, $b, "Điểm ({$px}, {$py}) phải mang màu xanh của nửa phải.");
            }
        } finally {
            imagedestroy($cropped);
        }

        // Vượt mép ảnh phải được kẹp lại trong khung ảnh gốc
        $clampedJpeg = $processor->toJpeg($pngBinary, [
            'x'      => 0.5,
            'y'      => 0.0,
            'width'  => 0.9,
            'height' => 1.4,
        ]);
        $this->assertNotNull($clampedJpeg);
        $clampedImg = imagecreatefromstring($clampedJpeg);
        $this->assertNotFalse($clampedImg);
        try {
            $this->assertSame(50, imagesx($clampedImg));
            $this->assertSame(60, imagesy($clampedImg));
        } finally {
            imagedestroy($clampedImg);
        }
    }

    /**
     * CHỨC NĂNG: Vùng cắt thiếu khóa (`w`, `h`), kích thước <= 0 hoặc dữ liệu không phải ảnh
     *            trả `null`; `hasEffectiveCrop` phân biệt đúng null, toàn ảnh và vùng cắt thật.
     */
    public function test_invalid_crop_or_non_image_returns_null_and_has_effective_crop_cases(): void
    {
        $processor = new VisualReferenceImageProcessor();
        $pngBinary = $this->makeSplitRedBluePng(40, 40);

        $this->assertNull($processor->toJpeg($pngBinary, ['x' => 0.1, 'y' => 0.1, 'w' => 0.5, 'h' => 0.5]));
        $this->assertNull($processor->toJpeg($pngBinary, ['x' => 0.1, 'y' => 0.1, 'width' => 0, 'height' => 0.5]));
        $this->assertNull($processor->toJpeg('not-an-image-payload', null));
        $this->assertNull($processor->toJpeg('', null));

        $this->assertFalse($processor->hasEffectiveCrop(null));
        $this->assertFalse($processor->hasEffectiveCrop([]));
        $this->assertFalse($processor->hasEffectiveCrop(['x' => 0.1, 'y' => 0.1, 'w' => 0.5, 'h' => 0.5]));
        $this->assertFalse($processor->hasEffectiveCrop(['x' => 0.0, 'y' => 0.0, 'width' => 1.0, 'height' => 1.0]));
        $this->assertFalse($processor->hasEffectiveCrop(['x' => 0.0005, 'y' => 0.0005, 'width' => 0.9995, 'height' => 0.9995]));
        $this->assertTrue($processor->hasEffectiveCrop(['x' => 0.2, 'y' => 0.1, 'width' => 0.6, 'height' => 0.8]));
    }

    /**
     * CHỨC NĂNG: `dominantBorderHex` trả màu đỏ ở viền dù vùng kem ở giữa chiếm > 70% diện tích.
     */
    public function test_dominant_border_hex_returns_red_border_when_cream_center_covers_seventy_percent(): void
    {
        $processor = new VisualPaletteRoleDetector();

        // Ảnh 100x100: nền đỏ #C62828, vùng giữa 84x84 (= 70.56% diện tích) màu kem #F5E6D3
        $img = imagecreatetruecolor(100, 100);
        try {
            $red = imagecolorallocate($img, 198, 40, 40);
            $cream = imagecolorallocate($img, 245, 230, 211);
            imagefilledrectangle($img, 0, 0, 99, 99, $red);
            imagefilledrectangle($img, 8, 8, 91, 91, $cream);

            ob_start();
            imagepng($img);
            $pngBinary = (string) ob_get_clean();
        } finally {
            imagedestroy($img);
        }

        $dominant = $processor->dominantBorderHex($pngBinary, ['#f5e6d3', '#c62828', 'invalid-hex']);

        $this->assertSame('#C62828', $dominant);
        $this->assertNull($processor->dominantBorderHex($pngBinary, []));
        $this->assertNull($processor->dominantBorderHex($pngBinary, ['not-hex', '#12345']));
        $this->assertNull($processor->dominantBorderHex('corrupted-bytes', ['#C62828']));
    }

    /**
     * CHỨC NĂNG: Ảnh JPEG có EXIF xoay 90° phải được xoay trước khi cắt, để vùng cắt khớp
     *            hình người dùng nhìn thấy trên trình duyệt.
     */
    public function test_to_jpeg_applies_exif_orientation_before_cropping(): void
    {
        if (! function_exists('exif_read_data')) {
            $this->markTestSkipped('Thiếu extension exif.');
        }

        // Điểm ảnh lưu 100x60: trái đỏ, phải xanh. Orientation 6 = hiển thị xoay 90° theo chiều kim
        // đồng hồ, tức 60x100 với nửa trên đỏ, nửa dưới xanh.
        $image = imagecreatefromstring($this->makeSplitRedBluePng(100, 60));
        ob_start();
        imagejpeg($image, null, 95);
        $jpeg = (string) ob_get_clean();
        $tiff = "MM\x00\x2A\x00\x00\x00\x08\x00\x01\x01\x12\x00\x03\x00\x00\x00\x01\x00\x06\x00\x00\x00\x00\x00\x00";
        $segment = "Exif\x00\x00" . $tiff;
        $rotated = "\xFF\xD8\xFF\xE1" . pack('n', strlen($segment) + 2) . $segment . substr($jpeg, 2);

        $cropped = (new VisualReferenceImageProcessor())->toJpeg(
            $rotated,
            ['x' => 0.0, 'y' => 0.5, 'width' => 1.0, 'height' => 0.5],
        );

        $this->assertNotNull($cropped);
        $result = imagecreatefromstring($cropped);
        $this->assertSame([60, 50], [imagesx($result), imagesy($result)]);
        foreach ([[5, 10], [55, 45]] as [$x, $y]) {
            $rgb = imagecolorat($result, $x, $y);
            $this->assertGreaterThan(180, $rgb & 0xFF);
            $this->assertLessThan(60, ($rgb >> 16) & 0xFF);
        }
    }

    /**
     * CHỨC NĂNG: Tạo ảnh PNG có nửa trái màu đỏ `(220, 30, 30)` và nửa phải màu xanh `(20, 80, 220)`.
     */
    private function makeSplitRedBluePng(int $width, int $height): string
    {
        $img = imagecreatetruecolor($width, $height);
        try {
            $red = imagecolorallocate($img, 220, 30, 30);
            $blue = imagecolorallocate($img, 20, 80, 220);
            $half = intdiv($width, 2);

            imagefilledrectangle($img, 0, 0, $half - 1, $height - 1, $red);
            imagefilledrectangle($img, $half, 0, $width - 1, $height - 1, $blue);

            ob_start();
            imagepng($img);

            return (string) ob_get_clean();
        } finally {
            imagedestroy($img);
        }
    }
}
