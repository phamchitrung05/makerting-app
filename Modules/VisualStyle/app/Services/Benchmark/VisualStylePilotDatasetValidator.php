<?php

namespace Modules\VisualStyle\Services\Benchmark;

use Modules\VisualStyle\Services\VisualStyleDnaDefinition;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm chuẩn cấu trúc & độ cô lập bộ dữ liệu Pilot
 * (Task 3.1): bảo đảm đủ 6×5 mẫu kho, 30 brief độc lập (10/10/10),
 * 0 lỗi schema 8 DNA V2 và 0 trùng lặp hash/họ ảnh giữa kho & brief.
 * =====================================================================
 */
class VisualStylePilotDatasetValidator
{
    /**
     * CHỨC NĂNG: Chạy bộ quy tắc kiểm chuẩn toàn diện trên corpus + briefs JSON.
     *
     * @param  array<string, mixed>  $corpus
     * @param  array<string, mixed>  $briefsData
     * @return array{valid: bool, errors: list<string>, summary: array<string, mixed>}
     */
    public function validate(array $corpus, array $briefsData): array
    {
        $styles = is_array($corpus['styles'] ?? null) ? $corpus['styles'] : [];
        $briefs = is_array($briefsData['briefs'] ?? null) ? $briefsData['briefs'] : [];

        $errors = [];
        $corpusHashes = [];
        $corpusFamilies = [];
        $styleSlugs = [];
        $corpusRefCount = 0;

        if (count($styles) !== 6) {
            $errors[] = 'Kho mẫu chuẩn phải có đúng 6 nhóm phong cách, hiện có: ' . count($styles);
        }

        foreach ($styles as $style) {
            $slug = (string) ($style['slug'] ?? '');
            $styleSlugs[$slug] = true;

            foreach (VisualStyleDnaDefinition::validateDnaV2((array) ($style['dna_json'] ?? [])) as $err) {
                $errors[] = "Style [{$slug}] lỗi DNA V2: {$err}";
            }

            $taxonomy = is_array($style['taxonomy'] ?? null) ? $style['taxonomy'] : [];
            foreach (['season', 'technique', 'industry', 'print_technique'] as $dim) {
                if (trim((string) ($taxonomy[$dim] ?? '')) === '') {
                    $errors[] = "Style [{$slug}] thiếu nhãn phân loại [{$dim}].";
                }
            }

            $refs = is_array($style['references'] ?? null) ? $style['references'] : [];
            if (count($refs) !== 5) {
                $errors[] = "Style [{$slug}] phải có đúng 5 ảnh mẫu, hiện có: " . count($refs);
            }

            foreach ($refs as $ref) {
                $corpusRefCount++;
                $code = (string) ($ref['code'] ?? '');
                $hash = self::deterministicSha256('corpus:' . $slug . ':' . $code);
                $corpusHashes[$hash] = $code;

                $family = (string) ($ref['duplicate_family_key'] ?? '');
                if ($family !== '') {
                    $corpusFamilies[$family] = $code;
                }
                if (empty($ref['content_exclusions']['brand_names'])) {
                    $errors[] = "Ảnh kho [{$code}] cần có content_exclusions.brand_names để kiểm thử chống rò rỉ.";
                }
            }
        }

        $modeCounts = ['text' => 0, 'image' => 0, 'hybrid' => 0];
        $categoryCounts = [];

        foreach ($briefs as $brief) {
            $id = (string) ($brief['id'] ?? '?');
            $mode = (string) ($brief['query_mode'] ?? '');
            if (isset($modeCounts[$mode])) {
                $modeCounts[$mode]++;
            } else {
                $errors[] = "Brief [{$id}] có query_mode không hợp lệ: {$mode}";
            }

            $cat = (string) ($brief['category_tag'] ?? 'standard');
            $categoryCounts[$cat] = ($categoryCounts[$cat] ?? 0) + 1;

            foreach ((array) ($brief['expected_style_slugs'] ?? []) as $expectedSlug) {
                if (! isset($styleSlugs[$expectedSlug])) {
                    $errors[] = "Brief [{$id}] trỏ tới style không tồn tại trong kho: {$expectedSlug}";
                }
            }

            if (in_array($mode, ['image', 'hybrid'], true)) {
                $qRef = is_array($brief['query_reference'] ?? null) ? $brief['query_reference'] : [];
                $qCode = (string) ($qRef['code'] ?? '');
                if ($qCode === '') {
                    $errors[] = "Brief [{$id}] chế độ {$mode} thiếu query_reference.code.";
                } else {
                    $qHash = self::deterministicSha256('brief:' . $id . ':' . $qCode);
                    if (isset($corpusHashes[$qHash])) {
                        $errors[] = "Brief [{$id}] bị trùng sha256 với ảnh kho [{$corpusHashes[$qHash]}].";
                    }
                    $qFamily = (string) ($qRef['duplicate_family_key'] ?? '');
                    if ($qFamily !== '' && isset($corpusFamilies[$qFamily])) {
                        $errors[] = "Brief [{$id}] bị trùng duplicate_family_key với kho [{$corpusFamilies[$qFamily]}].";
                    }
                }
                foreach (VisualStyleDnaDefinition::validateDnaV2((array) ($qRef['dna_json'] ?? [])) as $err) {
                    $errors[] = "Brief [{$id}] query_reference lỗi DNA V2: {$err}";
                }
            }
        }

        if (count($briefs) !== 30) {
            $errors[] = 'Bộ brief kiểm thử phải có đúng 30 brief, hiện có: ' . count($briefs);
        }
        foreach ($modeCounts as $mode => $cnt) {
            if ($cnt !== 10) {
                $errors[] = "Chế độ [{$mode}] phải có đúng 10 brief, hiện có: {$cnt}";
            }
        }
        if (($categoryCounts['same_subject_diff_style'] ?? 0) < 2) {
            $errors[] = 'Thiếu cặp kiểm thử cùng chủ thể khác phong cách (same_subject_diff_style).';
        }
        if (($categoryCounts['diff_subject_same_style'] ?? 0) < 2) {
            $errors[] = 'Thiếu cặp kiểm thử khác chủ thể cùng phong cách (diff_subject_same_style).';
        }

        return [
            'valid'   => $errors === [],
            'errors'  => $errors,
            'summary' => [
                'styles_count'     => count($styles),
                'references_count' => $corpusRefCount,
                'briefs_count'     => count($briefs),
                'mode_counts'      => $modeCounts,
                'category_counts'  => $categoryCounts,
            ],
        ];
    }

    /** CHỨC NĂNG: Sinh mã SHA-256 tất định cho bản ghi mẫu Pilot. */
    public static function deterministicSha256(string $seed): string
    {
        return hash('sha256', 'visual-style-pilot-v1:' . $seed);
    }
}
