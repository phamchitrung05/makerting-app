<?php

namespace Modules\VisualStyle\Services\Mixing;

use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Services\VisualStyleDnaAdapter;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Giữ cách mượn minh họa từ ảnh họa tiết chỉ có 8 DNA chung.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - apply(): phục hồi nhóm minh họa cũ, giữ tạo hình nhân vật của Style.
 * - referenceId(): đọc mã nguồn minh họa theo các dạng của bộ phối.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Nguồn minh họa, DNA và thông tin nguồn sau khi ghép.
 * - OUTPUT: DNA, thông tin nguồn và tóm tắt tương thích với ảnh cũ.
 * =====================================================================
 */
final class VisualStyleMixLegacyIllustration
{
    /**
     * CHỨC NĂNG: Ảnh cũ thay nguyên nhóm trừ hai trường tạo hình nhân vật.
     * INPUT : Nguồn illustration, DNA đã ghép, nguồn gốc và tóm tắt.
     * OUTPUT: Ba mảng đã cập nhật nếu có minh họa cũ còn hiệu lực.
     * SIDE EFFECT: Đọc bản phân tích mới nhất, không dùng ảnh đã thu hồi.
     */
    public function apply(mixed $source, array $dna, array $provenance, array $summary): array
    {
        $id = $this->referenceId($source);
        if (! $id) {
            return [$dna, $provenance, $summary];
        }

        // Phải xét bản mới nhất trước khi kiểm tra DNA riêng, tránh lấy lại bản cũ khi đã giải mã lại.
        $analysis = VisualReferenceAnalysis::query()
            ->where('visual_reference_id', $id)
            ->where('is_stale', false)
            ->whereHas('reference', static fn ($query) => $query
                ->where('ingredient_category', VisualIngredientCategory::DecorationMotif->value)
                ->where('status', '!=', VisualReference::STATUS_REVOKED))
            ->latest('id')->first(['ingredient_category', 'ingredient_dna_json', 'raw_dna_json']);
        $traits = $analysis?->raw_dna_json['illustration'] ?? null;
        if (! is_array($traits) || $analysis->ingredient_dna_json !== null
            || ! in_array($analysis->ingredient_category, [null, VisualIngredientCategory::DecorationMotif->value], true)) {
            return [$dna, $provenance, $summary];
        }

        $character = array_flip(['stylization', 'head_body_ratio']);
        $traits = array_diff_key($traits, $character);
        if ($traits === []) {
            return [$dna, $provenance, $summary];
        }

        $dna['illustration'] = $traits + array_intersect_key($dna['illustration'], $character);
        $dna['section_states']['illustration'] = VisualStyleDnaAdapter::STATE_APPLICABLE;
        $provenance['illustration'] = "layer_3_dna_source:ref_{$id}";
        $summary[] = "Giữ nhóm illustration từ ảnh tham khảo #{$id}";

        return [$dna, $provenance, $summary];
    }

    /** CHỨC NĂNG: Đọc mã ảnh. INPUT: Số, mảng hoặc chuỗi tham chiếu. OUTPUT: ID hoặc null. */
    private function referenceId(mixed $source): ?int
    {
        if (is_array($source) && is_numeric($source['reference_id'] ?? null)) {
            return (int) $source['reference_id'];
        }
        if (is_string($source) && preg_match('/^ref[_:](\d+)$/i', trim($source), $match)) {
            return (int) $match[1];
        }

        return is_int($source) && $source > 0 ? $source : null;
    }
}
