<?php

namespace Modules\VisualStyle\Services\Mixing;

use Normalizer;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Lọc các họa tiết bị cấm trước khi lưu và dựng prompt.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - apply(): gộp lệnh cấm, lọc ba danh sách và dọn chỉ dẫn thừa.
 * - normalize(): chuẩn hóa Unicode và khoảng trắng, giữ nguyên dấu.
 * - isExcluded(): kiểm tra ranh giới cụm từ trong tên họa tiết.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : DNA sau khi phối, các nguồn cấm và tóm tắt hiện có.
 * - OUTPUT: DNA và tóm tắt đã cập nhật, không ghi dữ liệu.
 * =====================================================================
 */
final class VisualStyleMixMotifFilter
{
    private const LISTS = ['motif_groups', 'allowed_motifs', 'required_motifs'];

    /**
     * CHỨC NĂNG: Giữ lệnh cấm từ các lớp trước dù khách ghi đè danh sách loại trừ.
     * INPUT : DNA cuối, các lệnh cấm trước khi ghi đè, cờ bỏ nhân vật và tóm tắt.
     * OUTPUT: Cặp DNA và tóm tắt loại bỏ.
     */
    public function apply(array $dna, array $priorExclusions, bool $removeCharacter, array $summary): array
    {
        $decoration = $dna['decoration'] ?? [];
        $excluded = [];
        foreach (array_merge(
            $priorExclusions,
            (array) ($decoration['excluded_motifs'] ?? []),
            $removeCharacter ? ['nhân vật', 'mascot', 'linh vật', 'character'] : [],
        ) as $term) {
            if (is_string($term) && ($term = $this->normalize($term)) !== '') {
                $excluded[mb_strtolower($term)] ??= $term;
            }
        }
        if ($excluded === []) {
            return [$dna, $summary];
        }

        $decoration['excluded_motifs'] = array_values($excluded);
        $removed = false;
        $hasMotifs = false;
        foreach (self::LISTS as $key) {
            if (! is_array($decoration[$key] ?? null)) {
                continue;
            }

            $kept = [];
            foreach ($decoration[$key] as $motif) {
                if (! is_string($motif) || trim($motif) === '') {
                    continue;
                }
                if ($this->isExcluded($motif, $excluded)) {
                    $removed = true;
                } else {
                    $kept[] = $motif;
                }
            }
            if ($kept === []) {
                unset($decoration[$key]);
            } else {
                $decoration[$key] = $kept;
                $hasMotifs = true;
            }
        }

        if ($removed && ! $hasMotifs) {
            unset($decoration['density'], $decoration['scale_ratio'], $decoration['placement'], $decoration['repeat_mode']);
            $summary[] = 'Đã loại toàn bộ họa tiết bị cấm và chỉ dẫn bố trí đi kèm.';
        }
        $dna['decoration'] = $decoration;

        return [$dna, $summary];
    }

    /** CHỨC NĂNG: Chuẩn hóa để so khớp. INPUT: Cụm từ. OUTPUT: Chuỗi NFC cách nhau một khoảng trắng. */
    private function normalize(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', Normalizer::normalize($value, Normalizer::FORM_C)) ?? '');
    }

    /** CHỨC NĂNG: So khớp nguyên cụm. INPUT: Họa tiết và danh sách cấm. OUTPUT: Có cần loại cả mục hay không. */
    private function isExcluded(string $motif, array $excluded): bool
    {
        $name = $this->normalize($motif);
        foreach ($excluded as $term) {
            if (preg_match('/(?<![\p{L}\p{M}\p{N}])'.preg_quote($term, '/').'(?![\p{L}\p{M}\p{N}])/iu', $name)) {
                return true;
            }
        }

        return false;
    }
}
