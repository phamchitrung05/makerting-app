<?php

namespace Modules\Imposition\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến (`readonly class`) đóng gói kết quả phân
 * tích 1 mẫu ảnh tem trả về từ Python `/items/analyze`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): khởi tạo thông số ảnh đã tách nền, DPI, đường bế và hình dạng.
 * - fromEngineResponse(): hydrate DTO từ mảng JSON của Python `/items/analyze`.
 * - toArray(): xuất mảng chuẩn hóa lưu vào metadata/response.
 * =====================================================================
 */
readonly class AnalyzedItemDto
{
    /**
     * CHỨC NĂNG: Khởi tạo DTO kết quả phân tích ảnh tem.
     * INPUT : Kích thước pixel, kích thước mm, DPI, hình dạng, đường dẫn ảnh và đường bế Bezier.
     * OUTPUT: Instance bất biến `AnalyzedItemDto`. SIDE EFFECT: không.
     *
     * @param  list<array<string, mixed>>  $bezierPaths
     * @param  array<string, float>  $contourViewboxMm
     * @param  array<string, float>  $contourOriginMm
     */
    public function __construct(
        public int $trimWidthPx,
        public int $trimHeightPx,
        public float $artworkWidthMm,
        public float $artworkHeightMm,
        public float $cutWidthMm,
        public float $cutHeightMm,
        public float $effectiveDpi,
        public string $dpiStatus,
        public ?string $dpiWarning,
        public string $detectedShape,
        public string $processedPath,
        public ?string $printBleedPath,
        public float $bleedPadMm,
        public string $contourSvgPath,
        public array $contourViewboxMm,
        public array $bezierPaths,
        public int $anchorCount,
        public array $contourOriginMm = ['x' => 0.0, 'y' => 0.0],
    ) {}

    /**
     * CHỨC NĂNG: Hydrate `AnalyzedItemDto` từ JSON response của Python `/items/analyze`.
     * INPUT : array<string, mixed> $response. OUTPUT: AnalyzedItemDto. SIDE EFFECT: không.
     *
     * @param  array<string, mixed>  $response
     */
    public static function fromEngineResponse(array $response): self
    {
        $viewbox = is_array($response['contour_viewbox_mm'] ?? null) ? $response['contour_viewbox_mm'] : [];
        $origin = is_array($response['contour_origin_mm'] ?? null) ? $response['contour_origin_mm'] : [];

        return new self(
            trimWidthPx: (int) ($response['trim_width_px'] ?? 0),
            trimHeightPx: (int) ($response['trim_height_px'] ?? 0),
            artworkWidthMm: (float) ($response['artwork_width_mm'] ?? 0.0),
            artworkHeightMm: (float) ($response['artwork_height_mm'] ?? 0.0),
            cutWidthMm: (float) ($response['cut_width_mm'] ?? 0.0),
            cutHeightMm: (float) ($response['cut_height_mm'] ?? 0.0),
            effectiveDpi: (float) ($response['effective_dpi'] ?? 0.0),
            dpiStatus: (string) ($response['dpi_status'] ?? 'good'),
            dpiWarning: isset($response['dpi_warning']) ? (string) $response['dpi_warning'] : null,
            detectedShape: (string) ($response['detected_shape'] ?? 'rectangle'),
            processedPath: (string) ($response['processed_path'] ?? ''),
            printBleedPath: isset($response['print_bleed_path']) && $response['print_bleed_path'] !== ''
                ? (string) $response['print_bleed_path']
                : null,
            bleedPadMm: (float) ($response['bleed_pad_mm'] ?? 0.0),
            contourSvgPath: (string) ($response['contour_svg_path'] ?? ''),
            contourViewboxMm: [
                'width'  => (float) ($viewbox['width'] ?? 0.0),
                'height' => (float) ($viewbox['height'] ?? 0.0),
            ],
            bezierPaths: is_array($response['bezier_paths'] ?? null) ? array_values($response['bezier_paths']) : [],
            anchorCount: (int) ($response['anchor_count'] ?? 0),
            contourOriginMm: [
                'x' => (float) ($origin['x'] ?? 0.0),
                'y' => (float) ($origin['y'] ?? 0.0),
            ],
        );
    }

    /**
     * CHỨC NĂNG: Xuất DTO sang mảng khóa snake_case lưu trong metadata dự án.
     * INPUT : không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'trim_width_px'      => $this->trimWidthPx,
            'trim_height_px'     => $this->trimHeightPx,
            'artwork_width_mm'   => $this->artworkWidthMm,
            'artwork_height_mm'  => $this->artworkHeightMm,
            'cut_width_mm'       => $this->cutWidthMm,
            'cut_height_mm'      => $this->cutHeightMm,
            'effective_dpi'      => $this->effectiveDpi,
            'dpi_status'         => $this->dpiStatus,
            'dpi_warning'        => $this->dpiWarning,
            'detected_shape'     => $this->detectedShape,
            'processed_path'     => $this->processedPath,
            'print_bleed_path'   => $this->printBleedPath,
            'bleed_pad_mm'       => $this->bleedPadMm,
            'contour_svg_path'   => $this->contourSvgPath,
            'contour_viewbox_mm' => $this->contourViewboxMm,
            'contour_origin_mm'  => $this->contourOriginMm,
            'bezier_paths'       => $this->bezierPaths,
            'anchor_count'       => $this->anchorCount,
        ];
    }
}
