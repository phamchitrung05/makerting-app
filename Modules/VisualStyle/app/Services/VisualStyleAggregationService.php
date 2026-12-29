<?php

namespace Modules\VisualStyle\Services;

use Modules\VisualStyle\Enums\VisualReferenceRole;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleReference;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ tổng hợp 8 DNA từ nhiều ảnh tham chiếu
 * (`VisualStyleAggregationService`).
 * =====================================================================
 *
 * Bảo đảm toàn bộ nguyên tắc an toàn của kế hoạch V2:
 * - **KHÔNG tự đè `visual_styles.dna_json` đang phát hành** — chỉ ghi kết
 *   quả vào `draft_dna_json` kèm bảng `diff` từng trường chờ người duyệt.
 * - **Chỉ tính ảnh đủ điều kiện (`eligible_reference_count`) theo đúng nhóm**:
 *   ảnh `color_only` chỉ tham gia `color_mood`, không làm loãng thống kê
 *   `typography` / `illustration` / `composition`.
 * - **Loại phản ví dụ (`is_negative_example`)** khỏi tập tổng hợp tích cực.
 * - **Khử nhân trọng số ảnh cùng họ** (`duplicate_family_key`): nhiều bản đổi
 *   màu của cùng mẫu chỉ tính 1 phiếu bầu.
 * - **Tôn trọng tuyệt đối khóa biên tập (`field_locks_json`)**: mọi nhóm
 *   hoặc trường đã khóa (`color_mood` hoặc `color_mood.palette_hex`) giữ
 *   nguyên giá trị cũ.
 * - Khi chỉ có 1 nguồn ảnh, gắn cờ `single_source = true`.
 * =====================================================================
 */
class VisualStyleAggregationService
{
    /**
     * CHỨC NĂNG: Tổng hợp DNA nháp 8 nhóm từ các ảnh tham chiếu đã duyệt gắn vào Style.
     *
     * @return array{
     *   draft_dna: array<string, mixed>,
     *   diff: list<array<string, mixed>>,
     *   meta: array<string, mixed>
     * }
     */
    public function aggregateToDraft(VisualStyle $style): array
    {
        $style->loadMissing([
            'styleReferences' => static fn ($q) => $q
                ->where('review_state', VisualStyleReference::REVIEW_APPROVED)
                ->with(['reference.latestAnalysis']),
        ]);

        $currentCanonical = VisualStyleDnaAdapter::toCanonicalV2(
            rawDna: is_array($style->dna_json) ? $style->dna_json : [],
            schemaVersion: (string) ($style->schema_version ?: '1.0'),
            designType: (string) ($style->design_type ?: 'product_photo'),
        );

        $locks = $this->normalizeLocks(is_array($style->field_locks_json) ? $style->field_locks_json : []);
        $proposed = $currentCanonical;
        $proposed['schema_version'] = '2.0';

        $links = $style->styleReferences;
        $positiveLinks = $links->filter(static function (VisualStyleReference $link): bool {
            if ($link->is_negative_example || $link->role === VisualReferenceRole::NegativeExample->value) {
                return false;
            }

            return $link->reference !== null
                && $link->reference->latestAnalysis !== null
                && ! $link->reference->latestAnalysis->is_stale;
        })->values();

        $negativeRefIds = $links
            ->filter(static fn (VisualStyleReference $l): bool => $l->is_negative_example || $l->role === VisualReferenceRole::NegativeExample->value)
            ->pluck('visual_reference_id')
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all();

        // Đếm số họ ảnh độc lập trên toàn bộ nguồn tích cực
        $distinctFamilies = $positiveLinks
            ->map(static fn (VisualStyleReference $l): string => $l->reference->duplicate_family_key ?: ('ref_' . $l->reference->id))
            ->unique()
            ->values()
            ->all();
        $singleSource = count($distinctFamilies) <= 1;

        $diff = [];
        $sectionStats = [];

        foreach (VisualStyleDnaAdapter::allSections() as $section) {
            // Lọc các ảnh đủ điều kiện đóng góp cho ĐÚNG nhóm DNA này
            $eligible = $positiveLinks->filter(static function (VisualStyleReference $link) use ($section): bool {
                $allowed = is_array($link->allowed_traits_json) ? $link->allowed_traits_json : [];
                if ($allowed === []) {
                    $role = VisualReferenceRole::tryFrom((string) $link->role);
                    $allowed = $role ? $role->defaultAllowedTraits() : [];
                }

                return in_array($section, $allowed, true);
            })->values();

            $eligibleFamilyCount = $eligible
                ->map(static fn (VisualStyleReference $l): string => $l->reference->duplicate_family_key ?: ('ref_' . $l->reference->id))
                ->unique()
                ->count();

            $sectionStats[$section] = [
                'eligible_reference_count' => $eligibleFamilyCount,
                'supporting_reference_ids' => $eligible->pluck('visual_reference_id')->map(static fn ($id): int => (int) $id)->values()->all(),
            ];

            if ($eligible->isEmpty()) {
                continue;
            }

            // Gom mọi field xuất hiện trong nhóm DNA này trên tập ảnh đủ điều kiện
            $fieldVotes = []; // field => [familyKey => [val, refId]]
            $allFieldKeys = [];
            foreach ($eligible as $link) {
                $analysis = $link->reference->latestAnalysis;
                $rawDna = is_array($analysis->raw_dna_json) ? $analysis->raw_dna_json : [];
                $group = is_array($rawDna[$section] ?? null) ? $rawDna[$section] : [];

                // Vai trò `background_only` chỉ đóng góp các trường bề mặt (`render_mode`, `surface_texture`,
                // `texture_intensity`, `detail_level`) trong `camera`, tuyệt đối không ghi đè ống kính/góc chụp.
                if ($section === 'camera' && $link->role === VisualReferenceRole::BackgroundOnly->value) {
                    $group = array_intersect_key(
                        $group,
                        array_flip(VisualReferenceRole::BACKGROUND_CAMERA_SURFACE_FIELDS),
                    );
                }

                // Nếu là color_mood và Python đã đo bảng màu thật -> ưu tiên gắn tỷ lệ %
                if ($section === 'color_mood') {
                    $pyMetrics = is_array($link->reference->python_metrics_json) ? $link->reference->python_metrics_json : [];
                    if (is_array($pyMetrics['palette'] ?? null) && $pyMetrics['palette'] !== []) {
                        $group['palette_hex'] = $group['palette_hex'] ?? array_values(array_map(
                            static fn (array $sw): string => strtoupper((string) ($sw['hex'] ?? '')),
                            array_slice($pyMetrics['palette'], 0, 6),
                        ));
                    }
                }

                $familyKey = $link->reference->duplicate_family_key ?: ('ref_' . $link->reference->id);
                foreach ($group as $field => $val) {
                    if ($val === null || $val === '' || $val === []) {
                        continue;
                    }
                    $allFieldKeys[$field] = true;
                    // Trong cùng 1 họ ảnh đổi màu chỉ tính tối đa 1 phiếu bầu
                    if (! isset($fieldVotes[$field][$familyKey])) {
                        $fieldVotes[$field][$familyKey] = [
                            'value'  => $val,
                            'ref_id' => (int) $link->reference->id,
                        ];
                    }
                }
            }

            $sectionLocked = $this->isLocked($locks, $section);
            foreach (array_keys($allFieldKeys) as $field) {
                $path = "{$section}.{$field}";
                $isFieldLocked = $sectionLocked || $this->isLocked($locks, $path);
                $currentVal = $currentCanonical[$section][$field] ?? null;
                $votes = $fieldVotes[$field] ?? [];

                $supportingRefIds = array_values(array_unique(array_column($votes, 'ref_id')));
                [$winnerVal, $agreementRatio] = $this->pickWinningValue($field, $votes);

                $changed = $currentVal !== $winnerVal;
                if ($isFieldLocked) {
                    // Giữ nguyên giá trị hiện tại khi đã khóa
                    $proposed[$section][$field] = $currentVal;
                } else {
                    $proposed[$section][$field] = $winnerVal;
                }

                if ($changed || $isFieldLocked) {
                    $diff[] = [
                        'path'                     => $path,
                        'section'                  => $section,
                        'field'                    => $field,
                        'current_value'            => $currentVal,
                        'proposed_value'           => $isFieldLocked ? $currentVal : $winnerVal,
                        'candidate_value'          => $winnerVal,
                        'locked'                   => $isFieldLocked,
                        'changed'                  => $changed && ! $isFieldLocked,
                        'agreement_ratio'          => $agreementRatio,
                        'supporting_reference_ids' => $supportingRefIds,
                        'eligible_reference_count' => $eligibleFamilyCount,
                    ];
                }
            }

            if ($eligible->isNotEmpty() && ! $sectionLocked) {
                $proposed['section_states'][$section] = VisualStyleDnaAdapter::STATE_APPLICABLE;
            }
        }

        // Hợp nhất `subject_rules` (chỉ bổ sung gợi ý chưa có, KHÔNG đè khi đã khóa)
        if (! $this->isLocked($locks, 'subject_rules')) {
            $preserve = $currentCanonical['subject_rules']['preserve'] ?? [];
            $forbidden = $currentCanonical['subject_rules']['forbidden'] ?? [];
            foreach ($positiveLinks as $link) {
                $sr = is_array($link->reference->latestAnalysis->raw_dna_json['subject_rules'] ?? null)
                    ? $link->reference->latestAnalysis->raw_dna_json['subject_rules']
                    : [];
                foreach ((array) ($sr['preserve'] ?? []) as $p) {
                    if (is_string($p) && trim($p) !== '' && ! in_array(trim($p), $preserve, true)) {
                        $preserve[] = trim($p);
                    }
                }
                foreach ((array) ($sr['forbidden'] ?? []) as $f) {
                    if (is_string($f) && trim($f) !== '' && ! in_array(trim($f), $forbidden, true)) {
                        $forbidden[] = trim($f);
                    }
                }
            }
            $proposed['subject_rules']['preserve'] = array_slice(array_values($preserve), 0, 12);
            $proposed['subject_rules']['forbidden'] = array_slice(array_values($forbidden), 0, 12);
        }

        // Ghi vào `draft_dna_json` — TUYỆT ĐỐI không ghi đè `dna_json` đang phát hành!
        $style->forceFill([
            'draft_dna_json' => $proposed,
        ])->save();

        return [
            'draft_dna' => $proposed,
            'diff'      => $diff,
            'meta'      => [
                'single_source'            => $singleSource,
                'distinct_family_count'    => count($distinctFamilies),
                'positive_reference_count' => $positiveLinks->count(),
                'negative_reference_ids'   => $negativeRefIds,
                'locked_keys'              => array_keys(array_filter($locks)),
                'section_stats'            => $sectionStats,
            ],
        ];
    }

    /**
     * @param  array<string, array{value: mixed, ref_id: int}>  $votes
     * @return array{0: mixed, 1: float}
     */
    private function pickWinningValue(string $field, array $votes): array
    {
        if ($votes === []) {
            return [null, 0.0];
        }

        $total = count($votes);

        // Nếu là mảng màu (`palette_hex`) hoặc mảng chuỗi -> gộp giữ các phần tử phổ biến nhất
        $firstVal = reset($votes)['value'];
        if (is_array($firstVal)) {
            $freq = [];
            foreach ($votes as $v) {
                if (! is_array($v['value'])) {
                    continue;
                }
                foreach (array_unique(array_map('strval', $v['value'])) as $item) {
                    $trimmed = trim($item);
                    if ($trimmed !== '') {
                        $freq[$trimmed] = ($freq[$trimmed] ?? 0) + 1;
                    }
                }
            }
            arsort($freq);
            $limit = $field === 'palette_hex' ? 6 : 12;

            return [array_slice(array_keys($freq), 0, $limit), 1.0];
        }

        // Giá trị vô hướng (enum / chuỗi / bool) -> chọn giá trị nhiều phiếu nhất
        $buckets = [];
        $rawByKey = [];
        foreach ($votes as $v) {
            $key = is_bool($v['value']) ? ($v['value'] ? '__true__' : '__false__') : (string) $v['value'];
            $buckets[$key] = ($buckets[$key] ?? 0) + 1;
            $rawByKey[$key] = $v['value'];
        }
        arsort($buckets);
        $topKey = (string) array_key_first($buckets);
        $topCount = (int) $buckets[$topKey];

        return [$rawByKey[$topKey], round($topCount / max(1, $total), 3)];
    }

    /**
     * @param  array<mixed>  $rawLocks
     * @return array<string, bool>
     */
    private function normalizeLocks(array $rawLocks): array
    {
        $out = [];
        foreach ($rawLocks as $k => $v) {
            if (is_int($k) && is_string($v) && trim($v) !== '') {
                $out[trim($v)] = true;
            } elseif (is_string($k) && $v) {
                $out[trim($k)] = true;
            }
        }

        return $out;
    }

    /** @param array<string, bool> $locks */
    private function isLocked(array $locks, string $path): bool
    {
        return ! empty($locks[$path]);
    }
}
