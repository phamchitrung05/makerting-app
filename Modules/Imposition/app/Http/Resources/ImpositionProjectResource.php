<?php

namespace Modules\Imposition\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Imposition\Models\ImpositionItem;
use Modules\Imposition\Models\ImpositionProject;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: API Resource chuyển đổi Model `ImpositionProject` sang
 * payload JSON đầy đủ cho màn hình danh sách & Studio bình file.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - toArray(): ánh xạ thông số phiên bình, phôi giấy, danh sách mẫu tem,
 *   kết quả bố cục/báo giá gần nhất và liên kết tải file PDF/PLT/SVG.
 *
 * @mixin ImpositionProject
 * =====================================================================
 */
class ImpositionProjectResource extends JsonResource
{
    /**
     * CHỨC NĂNG: Định dạng bản ghi `ImpositionProject` sang mảng JSON nhất quán.
     * INPUT : Request $request. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $layoutJson = is_array($this->layout_result_json) ? $this->layout_result_json : [];
        $itemsMeta = is_array($layoutJson['items_meta'] ?? null) ? $layoutJson['items_meta'] : [];

        $itemsResource = $this->whenLoaded('items', function () use ($itemsMeta, $request) {
            return $this->items->map(static function (ImpositionItem $item) use ($itemsMeta, $request): array {
                $item->setAttribute('_meta', is_array($itemsMeta[(string) $item->id] ?? null) ? $itemsMeta[(string) $item->id] : []);

                return (new ImpositionItemResource($item))->resolve($request);
            })->values()->all();
        });

        $downloadBase = "/api/v1/admin/imposition/projects/{$this->id}/download";
        $hasPdf = ! empty($this->export_pdf_path);
        $hasPlt = ! empty($this->export_plt_path);
        $hasSvg = ! empty($this->export_svg_path);
        $rawItemExports = is_array($layoutJson['item_exports'] ?? null) ? $layoutJson['item_exports'] : [];
        $itemPdfs = array_values(array_map(static function (array $row) use ($downloadBase): array {
            $itemId = isset($row['item_id']) && is_numeric($row['item_id']) ? (int) $row['item_id'] : null;

            return [
                'item_id'      => $itemId,
                'label'        => (string) ($row['label'] ?? 'Mẫu'),
                'copies'       => max(1, (int) ($row['copies'] ?? 1)),
                'filename'     => (string) ($row['filename'] ?? 'export.pdf'),
                'size_bytes'   => (int) ($row['size_bytes'] ?? 0),
                'download_url' => $itemId !== null ? "{$downloadBase}/pdf?item_id={$itemId}" : "{$downloadBase}/pdf",
            ];
        }, array_filter($rawItemExports, static fn ($r): bool => is_array($r) && ! empty($r['pdf_path']))));

        return [
            'id'                => (int) $this->id,
            'code'              => (string) $this->code,
            'title'             => (string) $this->title,
            'order_id'          => $this->order_id !== null ? (int) $this->order_id : null,
            'sheet_preset_id'   => (int) $this->sheet_preset_id,
            'sheet_preset'      => $this->whenLoaded('sheetPreset', fn () => (new SheetPresetResource($this->sheetPreset))->resolve($request)),
            'shape'             => $this->shape?->value ?? 'circle',
            'shape_label'       => $this->shape?->label() ?? '',
            'width_mm'          => (float) $this->width_mm,
            'height_mm'         => (float) $this->height_mm,
            'offset_mm'         => (float) $this->offset_mm,
            'bleed_mm'          => (float) $this->bleed_mm,
            'gap_x_mm'          => (float) $this->gap_x_mm,
            'gap_y_mm'          => (float) $this->gap_y_mm,
            'layout_mode'        => (string) $this->layout_mode,
            'multi_item_policy'  => (string) $this->multi_item_policy,
            'cutline_style'      => (string) ($this->cutline_style ?: 'per_item'),
            'cutline_overcut_mm' => (float) ($this->cutline_overcut_mm ?? 0.0),
            'status'             => $this->status?->value ?? 'draft',
            'status_label'      => $this->status?->label() ?? '',
            'is_saved'          => (bool) $this->is_saved,
            'saved_at'          => $this->saved_at?->toIso8601String(),
            'last_error'        => $this->last_error,
            'items_count'       => $this->items_count !== null
                ? (int) $this->items_count
                : ($this->relationLoaded('items') ? $this->items->count() : null),
            'items'             => $itemsResource,
            'last_layout'       => $layoutJson['last_layout'] ?? null,
            'last_pricing'      => $layoutJson['last_pricing'] ?? null,
            'exports'           => [
                'has_pdf'   => $hasPdf || $itemPdfs !== [],
                'has_plt'   => $hasPlt,
                'has_svg'   => $hasSvg,
                'pdf_url'   => $hasPdf ? "{$downloadBase}/pdf" : null,
                'plt_url'   => $hasPlt ? "{$downloadBase}/plt" : null,
                'svg_url'   => $hasSvg ? "{$downloadBase}/svg" : null,
                'item_pdfs' => $itemPdfs,
            ],
            'created_by'        => $this->created_by !== null ? (int) $this->created_by : null,
            'created_at'        => $this->created_at?->toIso8601String(),
            'updated_at'        => $this->updated_at?->toIso8601String(),
        ];
    }
}
