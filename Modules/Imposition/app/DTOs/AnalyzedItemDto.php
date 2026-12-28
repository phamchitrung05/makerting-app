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
        public ?string $maskPath = null,
        public bool $usedCachedMask = false,
        public string $dimensionMode = 'cut_size',
        public string $cutShape = 'freeform',
        public string $cutMode = 'single_outer',
        public float $mmPerPx = 0.0,
        public int $pathCount = 0,
        public int $outerPathCount = 0,
        public int $holePathCount = 0,
        public array $validation = [],
        public ?string $clientPreviewPath = null,
        public ?string $techProofPath = null,
        public ?array $contourPolygonMm = null,
        public ?string $studioPreviewPath = null,
        public float $borderMm = 0.0,
        public string $borderColor = '#FFFFFF',
        public string $borderSizeMode = 'keep_size',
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
            maskPath: isset($response['mask_path']) && $response['mask_path'] !== ''
                ? (string) $response['mask_path']
                : null,
            usedCachedMask: (bool) ($response['used_cached_mask'] ?? false),
            dimensionMode: (string) ($response['dimension_mode'] ?? 'cut_size'),
            cutShape: (string) ($response['cut_shape'] ?? 'freeform'),
            cutMode: (string) ($response['cut_mode'] ?? 'single_outer'),
            mmPerPx: (float) ($response['mm_per_px'] ?? 0.0),
            pathCount: (int) ($response['path_count'] ?? count(is_array($response['bezier_paths'] ?? null) ? $response['bezier_paths'] : [])),
            outerPathCount: (int) ($response['outer_path_count'] ?? 0),
            holePathCount: (int) ($response['hole_path_count'] ?? 0),
            validation: is_array($response['validation'] ?? null) ? $response['validation'] : [],
            clientPreviewPath: isset($response['client_preview_path']) && $response['client_preview_path'] !== ''
                ? (string) $response['client_preview_path']
                : null,
            techProofPath: isset($response['tech_proof_path']) && $response['tech_proof_path'] !== ''
                ? (string) $response['tech_proof_path']
                : null,
            contourPolygonMm: is_array($response['contour_polygon_mm'] ?? null)
                ? array_values($response['contour_polygon_mm'])
                : null,
            studioPreviewPath: isset($response['studio_preview_path']) && $response['studio_preview_path'] !== ''
                ? (string) $response['studio_preview_path']
                : null,
            borderMm: (float) ($response['border_mm'] ?? 0.0),
            borderColor: strtoupper((string) ($response['border_color'] ?? '#FFFFFF')),
            borderSizeMode: (string) ($response['border_size_mode'] ?? 'keep_size'),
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
            'mask_path'          => $this->maskPath,
            'used_cached_mask'   => $this->usedCachedMask,
            'dimension_mode'     => $this->dimensionMode,
            'cut_shape'          => $this->cutShape,
            'cut_mode'           => $this->cutMode,
            'mm_per_px'          => $this->mmPerPx,
            'print_bleed_path'   => $this->printBleedPath,
            'bleed_pad_mm'       => $this->bleedPadMm,
            'border_mm'          => $this->borderMm,
            'border_color'       => $this->borderColor,
            'border_size_mode'   => $this->borderSizeMode,
            'contour_svg_path'   => $this->contourSvgPath,
            'contour_viewbox_mm' => $this->contourViewboxMm,
            'contour_origin_mm'  => $this->contourOriginMm,
            'bezier_paths'       => $this->bezierPaths,
            'path_count'         => $this->pathCount,
            'outer_path_count'   => $this->outerPathCount,
            'hole_path_count'    => $this->holePathCount,
            'anchor_count'        => $this->anchorCount,
            'validation'          => $this->validation,
            'client_preview_path' => $this->clientPreviewPath,
            'tech_proof_path'     => $this->techProofPath,
            'contour_polygon_mm'  => $this->contourPolygonMm,
            'studio_preview_path' => $this->studioPreviewPath,
        ];
    }
}
