<?php

namespace Modules\Imposition\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Imposition\Models\ImpositionItem;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: API Resource chuyển đổi Model `ImpositionItem` sang
 * JSON chuẩn hóa (kèm thông số DPI, đường bế SVG và URL xem ảnh preview).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - toArray(): ánh xạ toàn bộ thông số mẫu tem và hợp nhất metadata phân tích.
 * - resolveMeta(): lấy cache `AnalyzedItemDto` gắn trên item hoặc từ `project.layout_result_json`.
 *
 * @mixin ImpositionItem
 * =====================================================================
 */
class ImpositionItemResource extends JsonResource
{
    /**
     * CHỨC NĂNG: Định dạng bản ghi `ImpositionItem` sang payload JSON cho Studio UI.
     * INPUT : Request $request. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $meta = $this->resolveMeta();
        $hasBleed = ! empty($meta['print_bleed_path']);
        $hasClientPreview = ! empty($meta['client_preview_path']);
        $hasTechProof = ! empty($meta['tech_proof_path']);
        $previewBase = "/api/v1/admin/imposition/projects/{$this->project_id}/items/{$this->id}/preview";

        return [
            'id'                    => (int) $this->id,
            'project_id'            => (int) $this->project_id,
            'sort_order'            => (int) $this->sort_order,
            'label'                 => (string) $this->label,
            'quantity'              => (int) $this->quantity,
            'bg_removal_mode'       => $this->bg_removal_mode?->value ?? 'none',
            'bg_removal_mode_label' => $this->bg_removal_mode?->label() ?? '',
            'bg_tolerance'          => (int) $this->bg_tolerance,
            'remove_inner_holes'    => (bool) $this->remove_inner_holes,
            'border_mm'             => (float) ($this->border_mm ?? 0.0),
            'border_color'          => strtoupper((string) ($this->border_color ?: '#FFFFFF')),
            'border_size_mode'      => (string) ($this->border_size_mode ?: 'keep_size'),
            'dimension_mode'        => (string) ($meta['dimension_mode'] ?? 'artwork_size'),
            'cut_shape'             => (string) ($meta['cut_shape'] ?? 'freeform'),
            'cut_mode'              => (string) ($this->cut_mode ?: ($meta['cut_mode'] ?? 'single_outer')),
            'close_gap_mm'          => (float) ($this->close_gap_mm ?? 0.0),
            'bezier_error_mm'       => (float) ($this->bezier_error_mm ?? 0.18),
            'trim_width_px'         => $this->trim_width_px !== null ? (int) $this->trim_width_px : null,
            'trim_height_px'        => $this->trim_height_px !== null ? (int) $this->trim_height_px : null,
            'effective_dpi'         => $this->effective_dpi !== null ? (float) $this->effective_dpi : null,
            'mm_per_px'             => isset($meta['mm_per_px']) ? (float) $meta['mm_per_px'] : null,
            'dpi_status'            => $meta['dpi_status'] ?? null,
            'dpi_warning'           => $meta['dpi_warning'] ?? null,
            'detected_shape'        => $this->detected_shape,
            'contour_svg_path'      => $this->contour_svg_path,
            'contour_viewbox_mm'    => $meta['contour_viewbox_mm'] ?? null,
            'contour_origin_mm'     => $meta['contour_origin_mm'] ?? ['x' => 0.0, 'y' => 0.0],
            'artwork_width_mm'      => isset($meta['artwork_width_mm']) ? (float) $meta['artwork_width_mm'] : null,
            'artwork_height_mm'     => isset($meta['artwork_height_mm']) ? (float) $meta['artwork_height_mm'] : null,
            'cut_width_mm'          => isset($meta['cut_width_mm']) ? (float) $meta['cut_width_mm'] : null,
            'cut_height_mm'         => isset($meta['cut_height_mm']) ? (float) $meta['cut_height_mm'] : null,
            'bleed_pad_mm'          => isset($meta['bleed_pad_mm']) ? (float) $meta['bleed_pad_mm'] : 0.0,
            'path_count'            => isset($meta['path_count']) ? (int) $meta['path_count'] : null,
            'outer_path_count'      => isset($meta['outer_path_count']) ? (int) $meta['outer_path_count'] : null,
            'hole_path_count'       => isset($meta['hole_path_count']) ? (int) $meta['hole_path_count'] : null,
            'anchor_count'          => isset($meta['anchor_count']) ? (int) $meta['anchor_count'] : null,
            'used_cached_mask'      => (bool) ($meta['used_cached_mask'] ?? false),
            'validation'            => $this->cutline_validation_json ?? ($meta['validation'] ?? null),
            'has_processed_image'   => ! empty($this->processed_path),
            'has_studio_preview'    => ! empty($meta['studio_preview_path']),
            'has_mask_image'        => ! empty($this->mask_path),
            'has_bleed_image'       => $hasBleed,
            'has_client_preview'    => $hasClientPreview,
            'has_tech_proof'        => $hasTechProof,
            'preview_version'       => md5((string) ($this->processed_path ?: $this->original_path)),
            'studio_preview_url'    => "{$previewBase}?variant=preview",
            'preview_url'           => $previewBase,
            'mask_preview_url'      => ! empty($this->mask_path) ? "{$previewBase}?variant=mask" : null,
            'bleed_preview_url'     => $hasBleed ? "{$previewBase}?variant=bleed" : null,
            'client_preview_url'    => $hasClientPreview ? "{$previewBase}?variant=client_preview" : null,
            'tech_proof_url'        => $hasTechProof ? "{$previewBase}?variant=tech_proof" : null,
            'original_preview_url'  => ! empty($this->original_path) ? "{$previewBase}?variant=original" : null,
            'created_at'            => $this->created_at?->toIso8601String(),
            'updated_at'            => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * CHỨC NĂNG: Trích xuất metadata phân tích (`AnalyzedItemDto`) gắn kèm cho item mà không gây N+1 query.
     * INPUT : không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    private function resolveMeta(): array
    {
        $attached = $this->resource->getAttribute('_meta');
        if (is_array($attached)) {
            return $attached;
        }

        if ($this->resource->relationLoaded('project') && $this->project !== null) {
            $meta = data_get($this->project->layout_result_json, 'items_meta.' . $this->id);

            return is_array($meta) ? $meta : [];
        }

        return [];
    }
}
