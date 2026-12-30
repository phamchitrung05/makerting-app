<?php

namespace Modules\VisualStyle\Services\Exploration;

use Modules\VisualStyle\Enums\VisualExplorationAngle;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ lập ma trận công thức đa phương án thuần tính toán
 * (`VisualExplorationMatrixBuilder`, không truy vấn DB). Từ danh sách
 * Style nền và 4 ngăn chất liệu đã xếp hạng, sinh ra các công thức khác
 * nhau có chủ đích, khử trùng theo chữ ký và gắn giải thích tiếng Việt.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - build(): tạo danh sách công thức khác nhau đôi một cho tới tối đa `$count`.
 * - buildCandidatePlans(): dựng danh sách bộ hạng ưu tiên và phần tổ hợp còn lại.
 * - normalizeStyles() / normalizeIngredientsBySection() / normalizeHistoryFormula():
 *   chuẩn hóa đầu vào Style, chất liệu theo hạng và công thức theo gu cũ.
 * - resolveFormulaFromRanks(): ánh xạ bộ hạng sang công thức có fallback hạng 1.
 * - makeSignature() / formatSlotCode() / buildRationale(): khử trùng, đánh mã và giải thích.
 * =====================================================================
 */
class VisualExplorationMatrixBuilder
{
    private const LABEL_MAX_LENGTH = 120;

    /** @var list<string> Thứ tự chuẩn 4 nhóm chất liệu DNA. */
    private const SECTION_ORDER = [
        'typography',
        'composition',
        'environment',
        'decoration',
    ];

    /** @var array<string, string> Nhãn hiển thị từng nhóm chất liệu trong rationale. */
    private const SECTION_LABELS = [
        'typography'  => 'Chữ',
        'composition' => 'Khung',
        'environment' => 'Chất liệu nền',
        'decoration'  => 'Họa tiết',
    ];

    /** @var array<string, string> Cụm tên nhóm dùng trong câu so sánh khác biệt với phương án A. */
    private const SECTION_DIFF_NAMES = [
        'typography'  => 'chữ',
        'composition' => 'khung',
        'environment' => 'chất liệu nền',
        'decoration'  => 'họa tiết',
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Lập danh sách tối đa `$count` công thức phối khác nhau có
     *            chủ đích từ tập Style nền và 4 nhóm chất liệu đã xếp hạng.
     * =====================================================================
     * INPUT : array $styles (list `['style_id' => int, 'name' => string]`),
     *         array $ingredientsBySection (4 khóa `typography`, `composition`,
     *         `environment`, `decoration`),
     *         int $count (số công thức mục tiêu),
     *         ?array $historyFormula (công thức theo gu cũ, chèn ở vị trí 5 khi `$count >= 5`).
     * OUTPUT: list<array{slot_code: string, angle: VisualExplorationAngle,
     *         label: string, style_id: ?int, dna_sources: array<string, string>,
     *         rationale: string}>.
     * SIDE EFFECT: không.
     * =====================================================================
     *
     * @param  list<array<string, mixed>>  $styles
     * @param  array<string, list<array<string, mixed>>>  $ingredientsBySection
     * @param  array{style_id?: ?int, name?: string, dna_sources?: array<string, string>}|null  $historyFormula
     * @return list<array{
     *     slot_code: string,
     *     angle: VisualExplorationAngle,
     *     label: string,
     *     style_id: ?int,
     *     dna_sources: array<string, string>,
     *     rationale: string
     * }>
     */
    public function build(
        array $styles,
        array $ingredientsBySection,
        int $count,
        ?array $historyFormula = null,
    ): array {
        if ($count <= 0) {
            return [];
        }

        $normalizedStyles = $this->normalizeStyles($styles);
        $normalizedSections = $this->normalizeIngredientsBySection($ingredientsBySection);
        $normalizedHistory = $count >= 5 ? $this->normalizeHistoryFormula($historyFormula) : null;

        $hasAnyIngredient = false;
        foreach (self::SECTION_ORDER as $section) {
            if ($normalizedSections[$section] !== []) {
                $hasAnyIngredient = true;
                break;
            }
        }
        if ($normalizedStyles === [] && ! $hasAnyIngredient && $normalizedHistory === null) {
            return [];
        }

        $plans = $this->buildCandidatePlans();
        if ($normalizedHistory !== null) {
            array_splice($plans, 4, 0, [[
                'angle'    => VisualExplorationAngle::CustomerHistory,
                'resolved' => $normalizedHistory,
            ]]);
        }

        $selected = [];
        $seenSignatures = [];

        foreach ($plans as $plan) {
            if (count($selected) >= $count) {
                break;
            }

            $resolved = isset($plan['resolved'])
                ? $plan['resolved']
                : $this->resolveFormulaFromRanks($plan['ranks'], $normalizedStyles, $normalizedSections);
            $signature = $this->makeSignature($resolved['style_id'], $resolved['dna_sources']);
            if (isset($seenSignatures[$signature])) {
                continue;
            }

            $angle = $plan['angle'];
            // Khi kho thiếu Style (không đổi được style_id so với phương án A), hạ AltStylePalette về CustomHybrid.
            if (
                $selected !== []
                && $angle === VisualExplorationAngle::AltStylePalette
                && $resolved['style_id'] === $selected[0]['style_id']
            ) {
                $angle = VisualExplorationAngle::CustomHybrid;
            }

            $seenSignatures[$signature] = true;
            $selected[] = [
                'angle'       => $angle,
                'style_id'    => $resolved['style_id'],
                'style_name'  => $resolved['style_name'],
                'dna_sources' => $resolved['dna_sources'],
                'items'       => $resolved['items'],
            ];
        }

        if ($selected === []) {
            return [];
        }

        $first = $selected[0];
        $formulas = [];
        foreach ($selected as $index => $entry) {
            $slotCode = $this->formatSlotCode($index);
            /** @var VisualExplorationAngle $angle */
            $angle = $entry['angle'];

            $formulas[] = [
                'slot_code'   => $slotCode,
                'angle'       => $angle,
                'label'       => mb_substr(sprintf('Phương án %s — %s', $slotCode, $angle->label()), 0, self::LABEL_MAX_LENGTH, 'UTF-8'),
                'style_id'    => $entry['style_id'],
                'dna_sources' => $entry['dna_sources'],
                'rationale'   => $this->buildRationale($entry, $index === 0 ? null : $first),
            ];
        }

        return $formulas;
    }

    /**
     * CHỨC NĂNG: Sinh thứ tự duyệt các bộ hạng (9 công thức ưu tiên + tổ hợp còn lại 1..3 × 1..2^4).
     *
     * @return list<array{angle: VisualExplorationAngle, ranks: array{int, int, int, int, int}}>
     */
    private function buildCandidatePlans(): array
    {
        $plans = [
            ['angle' => VisualExplorationAngle::BestFit,          'ranks' => [1, 1, 1, 1, 1]],
            ['angle' => VisualExplorationAngle::AltTypography,    'ranks' => [1, 2, 2, 1, 1]],
            ['angle' => VisualExplorationAngle::AltStylePalette,  'ranks' => [2, 1, 1, 2, 1]],
            ['angle' => VisualExplorationAngle::AltMotifCreative, 'ranks' => [1, 1, 1, 1, 2]],
            ['angle' => VisualExplorationAngle::CustomHybrid,     'ranks' => [2, 2, 1, 1, 2]],
            ['angle' => VisualExplorationAngle::CustomHybrid,     'ranks' => [3, 1, 1, 1, 1]],
            ['angle' => VisualExplorationAngle::CustomHybrid,     'ranks' => [3, 2, 2, 1, 1]],
            ['angle' => VisualExplorationAngle::CustomHybrid,     'ranks' => [2, 1, 2, 1, 1]],
            ['angle' => VisualExplorationAngle::CustomHybrid,     'ranks' => [1, 2, 1, 2, 1]],
        ];

        $queued = [];
        foreach ($plans as $plan) {
            $queued[implode('-', $plan['ranks'])] = true;
        }

        for ($s = 1; $s <= 3; $s++) {
            for ($t = 1; $t <= 2; $t++) {
                for ($c = 1; $c <= 2; $c++) {
                    for ($e = 1; $e <= 2; $e++) {
                        for ($d = 1; $d <= 2; $d++) {
                            $ranks = [$s, $t, $c, $e, $d];
                            $key = implode('-', $ranks);
                            if (! isset($queued[$key])) {
                                $queued[$key] = true;
                                $plans[] = ['angle' => VisualExplorationAngle::CustomHybrid, 'ranks' => $ranks];
                            }
                        }
                    }
                }
            }
        }

        return $plans;
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa danh sách Style nền hợp lệ theo thứ tự hạng.
     *
     * @param  list<array<string, mixed>>  $styles
     * @return list<array{style_id: int, name: string}>
     */
    private function normalizeStyles(array $styles): array
    {
        $normalized = [];
        foreach ($styles as $item) {
            if (! is_array($item) || ! isset($item['style_id']) || ! is_numeric($item['style_id'])) {
                continue;
            }
            $styleId = (int) $item['style_id'];
            if ($styleId <= 0) {
                continue;
            }
            $name = isset($item['name']) && is_scalar($item['name']) ? trim((string) $item['name']) : '';
            $normalized[] = [
                'style_id' => $styleId,
                'name'     => $name !== '' ? $name : sprintf('Style #%d', $styleId),
            ];
        }

        return $normalized;
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa 4 ngăn chất liệu DNA theo thứ tự hạng.
     *
     * @param  array<string, mixed>  $ingredientsBySection
     * @return array<string, list<array{reference_id: ?int, dna_source_token: string, title: string}>>
     */
    private function normalizeIngredientsBySection(array $ingredientsBySection): array
    {
        $normalized = [];
        foreach (self::SECTION_ORDER as $section) {
            $normalized[$section] = [];
            $bucket = $ingredientsBySection[$section] ?? [];
            if (! is_array($bucket)) {
                continue;
            }
            foreach ($bucket as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $refId = isset($item['reference_id']) && is_numeric($item['reference_id']) ? (int) $item['reference_id'] : null;
                $token = isset($item['dna_source_token']) && is_scalar($item['dna_source_token'])
                    ? trim((string) $item['dna_source_token'])
                    : '';
                if ($token === '' && $refId !== null && $refId > 0) {
                    $token = 'ref:' . $refId;
                }
                if ($token === '') {
                    continue;
                }
                $normalized[$section][] = [
                    'reference_id'     => $refId !== null && $refId > 0 ? $refId : null,
                    'dna_source_token' => $token,
                    'title'            => isset($item['title']) && is_scalar($item['title']) ? trim((string) $item['title']) : '',
                ];
            }
        }

        return $normalized;
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa công thức theo gu cũ sang cùng định dạng với công thức giải theo hạng.
     *
     * @param  array<string, mixed>|null  $historyFormula
     * @return array<string, mixed>|null
     */
    private function normalizeHistoryFormula(?array $historyFormula): ?array
    {
        $sections = [];
        foreach ((array) ($historyFormula['dna_sources'] ?? []) as $section => $token) {
            $isRef = is_string($token) && preg_match('/^ref:(\d+)$/', trim($token), $matches) === 1;
            $sections[$section] = [['dna_source_token' => $token, 'reference_id' => $isRef ? (int) $matches[1] : null]];
        }

        $resolved = $this->resolveFormulaFromRanks(
            [1, 1, 1, 1, 1],
            $this->normalizeStyles([$historyFormula ?? []]),
            $this->normalizeIngredientsBySection($sections),
        );

        return $resolved['style_id'] === null && $resolved['dna_sources'] === [] ? null : $resolved;
    }

    /**
     * CHỨC NĂNG: Ánh xạ bộ hạng sang Style và nguồn DNA cụ thể (thiếu hạng lùi về hạng 1).
     *
     * @param  array{int, int, int, int, int}  $ranks
     * @param  list<array{style_id: int, name: string}>  $styles
     * @param  array<string, list<array{reference_id: ?int, dna_source_token: string, title: string}>>  $sections
     * @return array{
     *     style_id: ?int,
     *     style_name: ?string,
     *     dna_sources: array<string, string>,
     *     items: array<string, array{reference_id: ?int, dna_source_token: string, title: string}>
     * }
     */
    private function resolveFormulaFromRanks(array $ranks, array $styles, array $sections): array
    {
        $stylePick = $styles !== [] ? ($styles[$ranks[0] - 1] ?? $styles[0]) : null;
        $dnaSources = [];
        $pickedItems = [];

        foreach (self::SECTION_ORDER as $offset => $section) {
            $candidates = $sections[$section] ?? [];
            if ($candidates === []) {
                continue;
            }
            $item = $candidates[$ranks[$offset + 1] - 1] ?? $candidates[0];
            $dnaSources[$section] = $item['dna_source_token'];
            $pickedItems[$section] = $item;
        }

        return [
            'style_id'    => $stylePick['style_id'] ?? null,
            'style_name'  => $stylePick['name'] ?? null,
            'dna_sources' => $dnaSources,
            'items'       => $pickedItems,
        ];
    }

    /**
     * CHỨC NĂNG: Tạo chữ ký khử trùng từ `style_id` và `dna_sources` đã sắp khóa.
     *
     * @param  array<string, string>  $dnaSources
     */
    private function makeSignature(?int $styleId, array $dnaSources): string
    {
        ksort($dnaSources);

        return (string) json_encode(['style_id' => $styleId, 'dna_sources' => $dnaSources], JSON_UNESCAPED_UNICODE);
    }

    /** CHỨC NĂNG: Quy đổi chỉ số 0-based sang mã slot liên tiếp (`A`, `B`, `C`...). */
    private function formatSlotCode(int $index): string
    {
        $n = $index;
        $code = '';
        do {
            $code = chr(ord('A') + ($n % 26)) . $code;
            $n = intdiv($n, 26) - 1;
        } while ($n >= 0);

        return $code;
    }

    /**
     * CHỨC NĂNG: Sinh lời giải thích tiếng Việt và khác biệt so với phương án A (A không có câu so sánh).
     *
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>|null  $firstEntry
     */
    private function buildRationale(array $entry, ?array $firstEntry): string
    {
        $parts = [
            $entry['style_id'] !== null
                ? sprintf('Nền: %s', $entry['style_name'] ?? sprintf('Style #%d', $entry['style_id']))
                : 'Nền: chưa có Style phù hợp',
        ];

        foreach (self::SECTION_ORDER as $section) {
            if (! isset($entry['items'][$section])) {
                continue;
            }
            $item = $entry['items'][$section];
            $label = self::SECTION_LABELS[$section];
            $title = $item['title'];
            $refId = $item['reference_id'];

            if ($title !== '' && $refId !== null) {
                $parts[] = sprintf('%s: %s (#%d)', $label, $title, $refId);
            } elseif ($title !== '') {
                $parts[] = sprintf('%s: %s', $label, $title);
            } elseif ($refId !== null) {
                $parts[] = sprintf('%s: Mẫu #%d', $label, $refId);
            } else {
                $parts[] = sprintf('%s: %s', $label, $item['dna_source_token']);
            }
        }

        $summary = implode(' · ', $parts) . '.';
        if ($firstEntry === null) {
            return $summary;
        }

        $diffs = [];
        if ($entry['style_id'] !== $firstEntry['style_id']) {
            $diffs[] = 'phong cách nền';
        }
        foreach (self::SECTION_ORDER as $section) {
            if (($entry['dna_sources'][$section] ?? null) !== ($firstEntry['dna_sources'][$section] ?? null)) {
                $diffs[] = self::SECTION_DIFF_NAMES[$section];
            }
        }

        return $diffs !== [] ? sprintf('%s Khác phương án A ở: %s.', $summary, implode(', ', $diffs)) : $summary;
    }
}
