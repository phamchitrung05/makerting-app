<?php

namespace Modules\VisualStyle\Services\Ingredients;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Services\Embedding\VisualContentScrubber;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Điều phối tự sinh mô tả tìm kiếm tiếng Việt sạch và cập nhật
 * thẻ gợi ý cho chất liệu thiết kế sau khi giải mã 8 DNA V2
 * (`VisualIngredientAutoDescribeService`), ủy quyền phần dựng câu và lọc thẻ
 * sang `VisualIngredientDescriptionBuilder`; tự cập nhật bản máy từng viết khi
 * giải mã lại và tuyệt đối giữ nguyên nội dung nhân viên đã sửa.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nạp `VisualContentScrubber`, `VisualIngredientAutoMetadataResolver`
 *   và `VisualIngredientDescriptionBuilder`.
 * - buildDescription(): ủy quyền dựng mô tả tiếng Việt sạch sang
 *   `VisualIngredientDescriptionBuilder::build()`.
 * - fillMissing(): kiểm tra trên DB trong transaction có khóa dòng, điền
 *   cột trống hoặc thay bản máy từng viết qua resolver, đồng thời lưu
 *   `diagnostics_json['auto_metadata']` vào bản phân tích hiện tại.
 * - describeAnalysis(): thêm dáng khung vào riêng văn bản tìm kiếm.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Ảnh chất liệu và kết quả giải mã.
 * - OUTPUT: Mô tả, thẻ tự sinh, giữ nội dung do nhân viên sửa.
 * =====================================================================
 */
class VisualIngredientAutoDescribeService
{
    public const MAX_DESCRIPTION_CHARS = VisualIngredientDescriptionBuilder::MAX_DESCRIPTION_CHARS;

    private readonly VisualIngredientAutoMetadataResolver $metadataResolver;
    private readonly VisualIngredientDescriptionBuilder $descriptionBuilder;

    /**
     * CHỨC NĂNG: Khởi tạo dịch vụ tự sinh mô tả chất liệu với resolver và bộ dựng mô tả.
     * INPUT : ?VisualContentScrubber $scrubber, ?VisualIngredientAutoMetadataResolver $metadataResolver,
     *         ?VisualIngredientDescriptionBuilder $descriptionBuilder.
     * OUTPUT: void.
     */
    public function __construct(
        ?VisualContentScrubber $scrubber = null,
        ?VisualIngredientAutoMetadataResolver $metadataResolver = null,
        ?VisualIngredientDescriptionBuilder $descriptionBuilder = null,
    ) {
        $this->metadataResolver = $metadataResolver ?? new VisualIngredientAutoMetadataResolver();
        $this->descriptionBuilder = $descriptionBuilder ?? new VisualIngredientDescriptionBuilder($scrubber);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Dựng mô tả tiếng Việt sạch (<= 600 ký tự) từ kết quả 8 DNA
     *            theo đúng ngăn chất liệu bằng `VisualIngredientDescriptionBuilder`.
     * =====================================================================
     * INPUT : string $ingredientCategory, array<string, mixed> $rawDna, array<int|string, mixed> $excludedSources.
     * OUTPUT: string (rỗng nếu dữ liệu đầu vào trống sau khi lọc, không ném lỗi).
     * SIDE EFFECT: không (hàm thuần).
     * =====================================================================
     *
     * @param  array<string, mixed>  $rawDna
     * @param  array<int|string, mixed>  $excludedSources
     */
    public function buildDescription(string $ingredientCategory, array $rawDna, array $excludedSources = []): string
    {
        return $this->descriptionBuilder->build($ingredientCategory, $rawDna, $excludedSources);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tự điền hoặc cập nhật `search_description` và `tags_json`
     *            cho `VisualReference` nếu cột đang trống hoặc đang giữ đúng
     *            bản máy viết trước đó; giữ nguyên nội dung nhân viên sửa và
     *            lưu dấu vết `auto_metadata` vào `diagnostics_json`.
     * =====================================================================
     * INPUT : VisualReference $reference, VisualReferenceAnalysis $analysis.
     * OUTPUT: VisualReference mới nhất từ DB.
     * SIDE EFFECT: ghi DB `visual_references` và `visual_reference_analyses.diagnostics_json`.
     * EXCEPTION/TRANSACTION: chạy trong `DB::transaction` kết hợp `lockForUpdate()`.
     * =====================================================================
     */
    public function fillMissing(VisualReference $reference, VisualReferenceAnalysis $analysis): VisualReference
    {
        if ($analysis->is_stale) {
            return $reference->fresh(['mediaAsset', 'latestAnalysis']) ?? $reference;
        }

        $rawDna = is_array($analysis->raw_dna_json) ? $analysis->raw_dna_json : [];
        $exclusionSources = [$rawDna['content_exclusions'] ?? null, $analysis->content_exclusions_json ?? null];
        $cleanTags = $this->descriptionBuilder->cleanTags($rawDna, $exclusionSources);
        $hasSearchDescColumn = Schema::hasColumn('visual_references', 'search_description');
        $rebuild = function (VisualReferenceAnalysis $previous, string $category): array {
            $prevDna = is_array($previous->raw_dna_json) ? $previous->raw_dna_json : [];
            $prevExclusions = [$prevDna['content_exclusions'] ?? null, $previous->content_exclusions_json ?? null];

            return [
                'description' => $this->describeAnalysis($category, $previous, $prevExclusions),
                'tags'        => $this->descriptionBuilder->cleanTags($prevDna, $prevExclusions),
            ];
        };

        DB::transaction(function () use ($reference, $analysis, $exclusionSources, $cleanTags, $hasSearchDescColumn, $rebuild): void {
            $locked = VisualReference::query()->whereKey($reference->id)->lockForUpdate()->first();
            if ($locked === null) {
                return;
            }

            $category = (string) ($locked->ingredient_category ?: VisualIngredientCategory::FullDesign->value);
            $autoDesc = $hasSearchDescColumn ? $this->describeAnalysis($category, $analysis, $exclusionSources) : '';
            $patch = $this->metadataResolver->resolvePatch($locked, $autoDesc, $cleanTags, $hasSearchDescColumn, $rebuild);
            if ($patch !== []) {
                $locked->update($patch);
            }

            $this->metadataResolver->rememberMachineVersion($analysis, $autoDesc, $cleanTags);
        });

        return $reference->fresh(['mediaAsset', 'latestAnalysis']) ?? $reference;
    }

    /** CHỨC NĂNG: Dựng mô tả. INPUT: Ngăn, phân tích và cụm cấm. OUTPUT: Văn bản tìm kiếm, không đổi DNA lưu. */
    private function describeAnalysis(string $category, VisualReferenceAnalysis $analysis, array $exclusions): string
    {
        $dna = is_array($analysis->raw_dna_json) ? $analysis->raw_dna_json : [];
        $ratio = VisualIngredientDescriptionBuilder::frameRatioLabel($category, $analysis->ingredient_dna_json);
        if ($ratio !== '') {
            $dna['style_summary'] = $ratio.'. '.($dna['style_summary'] ?? '');
        }

        return $this->buildDescription($category, $dna, $exclusions);
    }
}
