<?php

namespace Modules\VisualStyle\Services\Exploration;

use InvalidArgumentException;
use Modules\VisualStyle\DTOs\VisualExplorationPackRequestDto;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Services\Embedding\VisualContentScrubber;
use Modules\VisualStyle\Services\Matching\VisualPaletteAvoidRule;
use Modules\VisualStyle\Services\Mixing\VisualColorRoleResolver;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Áp dụng lựa chọn bảng màu cho cả phương án mới và gu cũ.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nhận bộ so màu, lọc nội dung và khởi tạo quy tắc tránh màu.
 * - selected(): kiểm tra bảng màu nhân viên chọn trước khi tìm Style.
 * - resolve(): giới hạn nguồn màu theo yêu cầu của khách và nhân viên.
 * - find(): đọc đúng ngăn và bản phân tích còn hiệu lực.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Yêu cầu, ý màu, danh sách ứng viên và gu cũ.
 * - OUTPUT: Ứng viên bảng màu và công thức lịch sử được phép dùng.
 * =====================================================================
 */
final class VisualExplorationPaletteService
{
    private readonly VisualPaletteAvoidRule $avoidRule;

    /** INPUT: Bộ so màu và lọc chữ. OUTPUT: Dịch vụ chọn bảng màu dùng chung bộ so màu với bản phối. */
    public function __construct(
        private readonly VisualColorRoleResolver $colors,
        private readonly VisualContentScrubber $scrubber,
    ) {
        $this->avoidRule = new VisualPaletteAvoidRule($colors);
    }

    /**
     * INPUT: ID tùy chọn. OUTPUT: Ứng viên cố định hoặc null. SIDE EFFECT: Đọc kho.
     * EXCEPTION: InvalidArgumentException nếu không thể dùng bảng đã chọn.
     */
    public function selected(?int $id): ?array
    {
        if ($id === null) {
            return null;
        }

        $ref = $this->find($id);
        if (! $ref) {
            throw new InvalidArgumentException('Hãy chọn bảng màu dùng chung trong kho, chưa bị thu hồi và có bản phân tích còn hiệu lực.');
        }
        $analysis = $ref->latestAnalysis;
        $terms = $this->scrubber->collectTerms($analysis->raw_dna_json['content_exclusions'] ?? null, $analysis->content_exclusions_json);

        return [
            'reference_id' => $id, 'dna_source_token' => "ref:{$id}", 'fixed' => true,
            'title' => $this->scrubber->scrub((string) $ref->title, $terms),
        ];
    }

    /**
     * INPUT: Bảng chỉ định, yêu cầu đã phân tích, ứng viên và lịch sử.
     * OUTPUT: Ứng viên và công thức cũ, giữ nguồn hợp lệ kể cả khi trùng một phần.
     * SIDE EFFECT: Kiểm tra lại nguồn cũ nếu có.
     */
    public function resolve(?array $selected, VisualExplorationPackRequestDto $dto, array $intent, array $candidates, ?array $history): array
    {
        if ($selected !== null) {
            if ($history !== null) {
                $history['dna_sources']['color_mood'] = $selected['dna_source_token'];
            }

            return [[$selected], $history];
        }

        if (! empty($intent['roles']) || $this->colors->hexes((array) ($dto->overrides['color_mood'] ?? []))) {
            unset($history['dna_sources']['color_mood']);

            return [[], $history];
        }

        if (isset($history['dna_sources']['color_mood'])) {
            $id = (int) substr($history['dna_sources']['color_mood'], 4);
            $ref = $this->find($id);
            if (! $ref || $this->avoidRule->evaluate($ref->latestAnalysis, $intent['avoid'] ?? []) === VisualPaletteAvoidRule::REJECT) {
                unset($history['dna_sources']['color_mood']);
            }
        }

        return [$candidates, $history];
    }

    /** INPUT: ID nguồn. OUTPUT: Bảng có màu để phối hoặc null. SIDE EFFECT: Đọc kho và DNA chung. */
    private function find(int $id): ?VisualReference
    {
        $ref = VisualReference::query()->with('latestAnalysis')
            ->where('ingredient_category', VisualIngredientCategory::ColorPalette->value)
            ->where('usage_scope', VisualReferenceUsageScope::LibraryShared->value)
            ->where('status', '!=', VisualReference::STATUS_REVOKED)->find($id);
        $analysis = $ref?->latestAnalysis;
        if (! $analysis || ($analysis->ingredient_category ?: $ref->ingredient_category) !== $ref->ingredient_category) {
            return null;
        }

        return $this->colors->hexes((array) ($analysis->raw_dna_json['color_mood'] ?? [])) ? $ref : null;
    }
}
