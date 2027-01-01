<?php

namespace Modules\VisualStyle\Services\Ingredients;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Jobs\SyncVisualReferenceVectorJob;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Services\Embedding\VisualContentScrubber;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ cập nhật metadata & mô tả tìm kiếm tiếng Việt
 * cho chất liệu (`VisualIngredientMetadataService`), tự động gột sạch thông
 * tin khách cũ và xếp hàng đồng bộ lại vector khi trường ảnh hưởng thay đổi.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): Nhận bộ lọc nội dung.
 * - update(): chuẩn hóa dữ liệu PATCH, gột sạch `search_description`, lưu DB
 *   trong transaction và dispatch `SyncVisualReferenceVectorJob` sau commit
 *   khi cần thiết.
 * - buildPatch() / hasVectorFieldChanged(): helper chuẩn hóa và so sánh thay đổi.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Chất liệu và thông tin cần sửa.
 * - OUTPUT: Chất liệu đã cập nhật, khóa ảnh khi chuyển sang Bảng màu.
 * =====================================================================
 */
class VisualIngredientMetadataService
{
    /** @var list<string> Các cột khi đổi giá trị thật sự sẽ làm vector cũ lệch nội dung. */
    private const VECTOR_AFFECTING_FIELDS = [
        'title',
        'search_description',
        'tags_json',
        'ingredient_category',
    ];

    private readonly VisualContentScrubber $scrubber;

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo dịch vụ cập nhật metadata chất liệu.
     * =====================================================================
     * INPUT : ?VisualContentScrubber $scrubber.
     * OUTPUT: void.
     * SIDE EFFECT: không.
     * =====================================================================
     */
    public function __construct(?VisualContentScrubber $scrubber = null)
    {
        $this->scrubber = $scrubber ?? new VisualContentScrubber();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cập nhật metadata chất liệu, gột sạch `search_description`
     *            và kích hoạt đồng bộ lại vector ở job nền nếu cần.
     * =====================================================================
     * INPUT : VisualReference $reference, array<string, mixed> $validated.
     * OUTPUT: VisualReference đã nạp mới kèm `mediaAsset`, `latestAnalysis`.
     * SIDE EFFECT: ghi DB `visual_references`, dispatch `SyncVisualReferenceVectorJob` sau commit.
     * EXCEPTION/TRANSACTION: chạy trong `DB::transaction`.
     * =====================================================================
     *
     * @param  array<string, mixed>  $validated
     */
    public function update(VisualReference $reference, array $validated): VisualReference
    {
        $reference->loadMissing('latestAnalysis');
        $analysis = $reference->latestAnalysis;

        $patch = $this->buildPatch($validated, $analysis);
        if ($patch === []) {
            return $reference->fresh(['mediaAsset', 'latestAnalysis']) ?? $reference;
        }

        $vectorFieldChanged = $this->hasVectorFieldChanged($reference, $patch);
        $shouldReindex = $vectorFieldChanged
            && $analysis instanceof VisualReferenceAnalysis
            && ! $analysis->is_stale
            && $reference->usage_scope === VisualReferenceUsageScope::LibraryShared->value
            && $reference->status !== VisualReference::STATUS_REVOKED;

        if ($shouldReindex && Schema::hasColumn('visual_references', 'indexed_at')) {
            $patch['indexed_at'] = null;
        }

        $referenceId = (int) $reference->id;

        DB::transaction(static function () use ($reference, $patch, $shouldReindex, $referenceId): void {
            $reference->update($patch);

            if ($shouldReindex) {
                DB::afterCommit(static function () use ($referenceId): void {
                    SyncVisualReferenceVectorJob::dispatch($referenceId);
                });
            }
        });

        return $reference->fresh(['mediaAsset', 'latestAnalysis']) ?? $reference;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Khóa ảnh khi chuyển sang Bảng màu, chuẩn hóa các cột lưu DB,
     *            gột sạch `search_description` theo exclusions của phân tích mới nhất.
     * =====================================================================
     * INPUT : array<string, mixed> $validated, ?VisualReferenceAnalysis $analysis.
     * OUTPUT: array<string, mixed>.
     * SIDE EFFECT: không.
     * =====================================================================
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function buildPatch(array $validated, ?VisualReferenceAnalysis $analysis): array
    {
        $patch = [];

        foreach (['title', 'ingredient_category', 'source_note'] as $field) {
            if (array_key_exists($field, $validated)) {
                $patch[$field] = is_string($validated[$field])
                    ? (trim($validated[$field]) ?: null)
                    : $validated[$field];
            }
        }

        if (($patch['ingredient_category'] ?? null) === VisualIngredientCategory::ColorPalette->value) {
            $patch['allow_image_gen_ref'] = false;
        }

        if (array_key_exists('tags', $validated)) {
            $patch['tags_json'] = is_array($validated['tags'])
                ? array_values(array_unique(array_filter(
                    array_map(static fn ($t): string => trim((string) $t), $validated['tags']),
                    static fn (string $t): bool => $t !== '',
                )))
                : null;
        }

        if (array_key_exists('search_description', $validated)) {
            $rawDesc = $validated['search_description'];
            if (is_string($rawDesc)) {
                $rawDnaExclusions = is_array($analysis?->raw_dna_json)
                    ? ($analysis->raw_dna_json['content_exclusions'] ?? null)
                    : null;
                $scrubbed = $this->scrubber->scrubWithExclusions(
                    $rawDesc,
                    $analysis?->content_exclusions_json,
                    $rawDnaExclusions,
                );
                $patch['search_description'] = $scrubbed !== '' ? $scrubbed : null;
            } else {
                $patch['search_description'] = null;
            }
        }

        return $patch;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra có ít nhất một trường ảnh hưởng vector thật sự đổi giá trị.
     * =====================================================================
     * INPUT : VisualReference $reference, array<string, mixed> $patch.
     * OUTPUT: bool.
     * SIDE EFFECT: không.
     * =====================================================================
     *
     * @param  array<string, mixed>  $patch
     */
    private function hasVectorFieldChanged(VisualReference $reference, array $patch): bool
    {
        foreach (self::VECTOR_AFFECTING_FIELDS as $field) {
            if (! array_key_exists($field, $patch)) {
                continue;
            }

            if ($field === 'tags_json') {
                $oldTags = is_array($reference->tags_json) ? array_values($reference->tags_json) : [];
                $newTags = is_array($patch['tags_json']) ? array_values($patch['tags_json']) : [];
                if ($oldTags !== $newTags) {
                    return true;
                }

                continue;
            }

            if ($reference->getAttribute($field) !== $patch[$field]) {
                return true;
            }
        }

        return false;
    }
}
