<?php

namespace Modules\VisualStyle\Services\Ingredients;

use Closure;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Quyết định `search_description` và `tags_json` hiện tại
 * của `VisualReference` là do máy từng sinh hay do nhân viên biên tập
 * (`VisualIngredientAutoMetadataResolver`), từ đó trả về patch cập nhật an toàn.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - resolvePatch(): xét riêng mô tả và thẻ, chỉ đọc tối đa 5 lần phân tích
 *   gần nhất khi cần đối chiếu, trả về patch các cột được phép cập nhật.
 * - rememberMachineVersion(): lưu nội dung máy vừa sinh vào lần phân tích.
 * - machineVersions(): nội dung máy từng viết ở 1 lần phân tích, đọc bản đã
 *   lưu hoặc dựng lại qua closure `$rebuild` nếu là phân tích cũ.
 * - normalizeTags(): chuẩn hóa danh sách thẻ (trim từng phần tử, bỏ rỗng).
 * =====================================================================
 */
class VisualIngredientAutoMetadataResolver
{
    private const MAX_HISTORY_ANALYSES = 5;

    /**
     * =====================================================================
     * CHỨC NĂNG: Tính patch cập nhật `search_description` và `tags_json` sao cho
     *            chỉ điền cột trống hoặc thay bản máy từng viết, giữ nguyên nội
     *            dung nhân viên đã sửa.
     * =====================================================================
     * INPUT : VisualReference $locked, string $newDescription, list<string> $newTags,
     *         bool $hasDescriptionColumn, Closure $rebuild.
     * OUTPUT: array{search_description?: string, tags_json?: list<string>}.
     * SIDE EFFECT: chỉ truy vấn tối đa 5 bản ghi lịch sử `visual_reference_analyses`
     *              khi thật sự cần đối chiếu cột đang có dữ liệu.
     * =====================================================================
     *
     * @param  list<string>  $newTags
     * @param  Closure(VisualReferenceAnalysis, string): array{description: string, tags: list<string>}  $rebuild
     * @return array{search_description?: string, tags_json?: list<string>}
     */
    public function resolvePatch(
        VisualReference $locked,
        string $newDescription,
        array $newTags,
        bool $hasDescriptionColumn,
        Closure $rebuild,
    ): array {
        $patch = [];
        $normalizedNewDesc = trim($newDescription);
        $normalizedNewTags = $this->normalizeTags($newTags);

        $existingDesc = $hasDescriptionColumn ? trim((string) ($locked->search_description ?? '')) : '';
        $existingTags = $this->normalizeTags($locked->tags_json);

        $needDescHistory = false;
        if ($hasDescriptionColumn && $normalizedNewDesc !== '') {
            if ($existingDesc === '') {
                $patch['search_description'] = $normalizedNewDesc;
            } elseif ($normalizedNewDesc !== $existingDesc) {
                $needDescHistory = true;
            }
        }

        $needTagsHistory = false;
        if ($normalizedNewTags !== []) {
            if ($existingTags === []) {
                $patch['tags_json'] = $normalizedNewTags;
            } elseif ($normalizedNewTags !== $existingTags) {
                $needTagsHistory = true;
            }
        }

        if (! $needDescHistory && ! $needTagsHistory) {
            return $patch;
        }

        // Tính cả bản hiện tại: đổi ngăn rồi đồng bộ lại vẫn dùng đúng lần phân tích này.
        $analyses = $locked->analyses()->limit(self::MAX_HISTORY_ANALYSES)->get();
        foreach ($analyses as $analysis) {
            foreach ($this->machineVersions($analysis, $rebuild) as $version) {
                if ($needDescHistory && $version['description'] === $existingDesc) {
                    $patch['search_description'] = $normalizedNewDesc;
                    $needDescHistory = false;
                }
                if ($needTagsHistory && $version['tags'] === $existingTags) {
                    $patch['tags_json'] = $normalizedNewTags;
                    $needTagsHistory = false;
                }
                if (! $needDescHistory && ! $needTagsHistory) {
                    return $patch;
                }
            }
        }

        return $patch;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Ghi lại nội dung máy vừa sinh vào `diagnostics_json['auto_metadata']`
     *            của lần phân tích, giữ nguyên các khóa chẩn đoán khác.
     * =====================================================================
     * INPUT : VisualReferenceAnalysis $analysis, string $description, list<string> $tags.
     * OUTPUT: void.
     * SIDE EFFECT: ghi DB `visual_reference_analyses`, cập nhật model đang giữ.
     * EXCEPTION/TRANSACTION: chạy trong transaction của nơi gọi.
     * =====================================================================
     *
     * @param  list<string>  $tags
     */
    public function rememberMachineVersion(VisualReferenceAnalysis $analysis, string $description, array $tags): void
    {
        $stored = VisualReferenceAnalysis::query()->find($analysis->getKey());
        if ($stored === null) {
            return;
        }

        $diagnostics = is_array($stored->diagnostics_json) ? $stored->diagnostics_json : [];
        $diagnostics['auto_metadata'] = ['search_description' => $description, 'tags' => $tags];
        $stored->update(['diagnostics_json' => $diagnostics]);
        $analysis->setAttribute('diagnostics_json', $diagnostics)->syncOriginalAttribute('diagnostics_json');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Liệt kê nội dung máy từng viết ở 1 lần phân tích: đọc bản đã lưu,
     *            dữ liệu trước nâng cấp chưa lưu thì dựng lại theo từng ngăn.
     * =====================================================================
     * INPUT : VisualReferenceAnalysis $analysis, Closure $rebuild.
     * OUTPUT: iterable<array{description: string, tags: list<string>}>.
     * SIDE EFFECT: không.
     * =====================================================================
     *
     * @param  Closure(VisualReferenceAnalysis, string): array{description: string, tags: list<string>}  $rebuild
     * @return iterable<array{description: string, tags: list<string>}>
     */
    private function machineVersions(VisualReferenceAnalysis $analysis, Closure $rebuild): iterable
    {
        $saved = is_array($analysis->diagnostics_json) ? ($analysis->diagnostics_json['auto_metadata'] ?? null) : null;
        if (is_array($saved)) {
            yield [
                'description' => trim((string) ($saved['search_description'] ?? '')),
                'tags'        => $this->normalizeTags($saved['tags'] ?? []),
            ];

            return;
        }

        foreach (VisualIngredientCategory::values() as $category) {
            $rebuilt = $rebuild($analysis, $category);
            yield [
                'description' => trim($rebuilt['description']),
                'tags'        => $this->normalizeTags($rebuilt['tags']),
            ];
        }
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa danh sách thẻ (trim từng phần tử, bỏ phần tử không hợp lệ hoặc rỗng).
     * INPUT : mixed $tags. OUTPUT: list<string>. SIDE EFFECT: không.
     *
     * @return list<string>
     */
    private function normalizeTags(mixed $tags): array
    {
        if (! is_array($tags)) {
            return [];
        }

        $normalized = [];
        foreach ($tags as $tag) {
            if (! is_string($tag)) {
                continue;
            }
            $trimmed = trim($tag);
            if ($trimmed !== '') {
                $normalized[] = $trimmed;
            }
        }

        return $normalized;
    }
}
