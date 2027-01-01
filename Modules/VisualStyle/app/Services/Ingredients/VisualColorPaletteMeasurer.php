<?php

namespace Modules\VisualStyle\Services\Ingredients;

use Modules\Media\Contracts\MediaUsageServiceContract;
use Modules\VisualStyle\Services\Imaging\VisualPaletteRoleAssigner;
use Modules\VisualStyle\Services\Imaging\VisualPaletteRoleDetector;
use Modules\VisualStyle\Services\Imaging\VisualReferenceImageProcessor;
use Modules\VisualStyle\Services\VisualStylePythonClient;
use RuntimeException;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đo bảng màu và nhận diện nền từ viền đúng vùng ảnh.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): Nhận dịch vụ Media, Python và xử lý ảnh.
 * - measure(): Đọc ảnh và đo tối đa tám màu.
 * - assignFromMetrics(): Dùng lại số đo khi nạp ảnh.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Mã ảnh và vùng cắt hoặc số đo kèm dữ liệu ảnh.
 * - OUTPUT: Danh sách màu có vai trò và số đo Python.
 * =====================================================================
 */
final class VisualColorPaletteMeasurer
{
    public const ERROR = 'Chưa đo được màu của ảnh, vui lòng thử lại.';

    /** CHỨC NĂNG: Nhận phụ thuộc. INPUT: Các dịch vụ xử lý ảnh. OUTPUT: Bộ đo màu. */
    public function __construct(
        private readonly MediaUsageServiceContract $media,
        private readonly VisualStylePythonClient $python,
        private readonly VisualReferenceImageProcessor $processor,
        private readonly VisualPaletteRoleDetector $detector,
        private readonly VisualPaletteRoleAssigner $assigner,
    ) {}

    /**
     * CHỨC NĂNG: Đo trên ảnh gốc và cắt riêng bản dùng để đọc viền.
     * INPUT: Mã Media và vùng cắt theo tỷ lệ.
     * OUTPUT: Màu có vai trò và số đo gốc.
     * SIDE EFFECT: Đọc luồng Media và gọi Python một lần.
     * EXCEPTION/TRANSACTION: RuntimeException khi không đọc hoặc đo được ảnh.
     *
     * @return array{colors: list<array{role:string,hex:string,ratio:?float}>, python_metrics: array}
     */
    public function measure(int $mediaAssetId, ?array $cropRect): array
    {
        try {
            $stream = $this->media->openReadStream($mediaAssetId);
            try {
                $binary = stream_get_contents($stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        } catch (Throwable $e) {
            throw new RuntimeException(self::ERROR, previous: $e);
        }
        if ($binary === false || $binary === '') {
            throw new RuntimeException(self::ERROR);
        }

        $metrics = $this->python->analyzeImageBase64(base64_encode($binary), $cropRect, 8);
        if (empty($metrics['palette']) || ! is_array($metrics['palette'])) {
            throw new RuntimeException(self::ERROR);
        }
        $metrics['sha256'] ??= hash('sha256', $binary);
        $image = $this->processor->hasEffectiveCrop($cropRect)
            ? $this->processor->toJpeg($binary, $cropRect)
            : $binary;

        return ['colors' => $this->assignFromMetrics($metrics, $image), 'python_metrics' => $metrics];
    }

    /** CHỨC NĂNG: Gán vai trò theo viền ảnh. INPUT: Số đo, ảnh đã cắt nếu có. OUTPUT: Các màu hoặc lỗi đo. */
    public function assignFromMetrics(array $metrics, ?string $binary): array
    {
        $palette = $metrics['palette'];
        $border = $binary === null ? null : $this->detector->dominantBorderHex($binary, array_column($palette, 'hex'));

        $colors = $this->assigner->assign($palette, $border);
        foreach ($colors as $color) {
            if ($color['ratio'] !== null && ($color['ratio'] < 0 || $color['ratio'] > 1 || ! is_finite($color['ratio']))) {
                throw new RuntimeException(self::ERROR);
            }
        }

        return $colors ?: throw new RuntimeException(self::ERROR);
    }
}
