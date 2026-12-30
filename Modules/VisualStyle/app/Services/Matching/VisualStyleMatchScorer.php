<?php

namespace Modules\VisualStyle\Services\Matching;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleEmbedding;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingService;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingTextBuilder;
use Modules\VisualStyle\Services\VisualStyleDnaAdapter;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ chấm điểm đa kênh & Xếp hạng RRF có trọng số (`VisualStyleMatchScorer`).
 * Hỗ trợ 3 kênh (`description`, `dna_traits`, `color_lab`), công thức RRF
 * `sum w/(k + rank)` (`k=10`, trọng số `4/2/1`) & khử trùng `duplicate_family_key`.
 * =====================================================================
 */
class VisualStyleMatchScorer
{
    /** CHỨC NĂNG: Nhận các dịch vụ phụ thuộc qua DI. */
    public function __construct(
        private readonly VisualBriefSignalParser $parser,
        private readonly VisualStyleEmbeddingService $embeddingService,
        private readonly VisualStyleEmbeddingTextBuilder $textBuilder,
    ) {}

    /**
     * CHỨC NĂNG: Chấm điểm đa kênh & xếp hạng RRF có trọng số cho tập Style ứng viên.
     *
     * @param  Collection<int, VisualStyle>  $styles
     * @param  array<string, mixed>  $parsedBrief
     * @param  list<string>  $activeChannels
     * @return list<array<string, mixed>>
     */
    public function scoreAndRank(
        Collection $styles,
        array $parsedBrief,
        ?VisualReference $queryReference,
        string $queryMode,
        array $activeChannels,
        ?string $requestedDesignType,
    ): array {
        if ($styles->isEmpty() || $activeChannels === []) {
            return [];
        }

        $rrfK = max(1, (int) config('visualstyle.matching.rrf_k', 10));
        $minChannelScore = (float) config('visualstyle.matching.min_channel_score', 0.18);
        $weights = (array) config('visualstyle.matching.weights', ['description' => 4.0, 'dna_traits' => 2.0, 'color_lab' => 1.0, 'image_vector' => 3.0]);

        $refDna = $this->extractReferenceDna($queryReference, $parsedBrief);
        $descriptionQuery = $this->buildDescriptionQuery($parsedBrief, $refDna);
        $queryTokens = $this->parser->extractTokens($descriptionQuery);
        $vectorScoresByStyle = in_array('description', $activeChannels, true) ? $this->buildVectorChannelScores($descriptionQuery, $requestedDesignType) : [];
        $queryPaletteLab = $this->resolveQueryPaletteLab($queryReference, $parsedBrief, $queryMode);
        $rawScores = ['description' => [], 'dna_traits' => [], 'color_lab' => []];
        $matchedTraitsByStyle = [];

        foreach ($styles as $style) {
            $sid = (int) $style->id;
            $canonical = VisualStyleDnaAdapter::toCanonicalV2(is_array($style->dna_json) ? $style->dna_json : [], (string) ($style->schema_version ?: '1.0'), (string) ($style->design_type ?: 'product_photo'));

            if (in_array('description', $activeChannels, true)) {
                $vec = (float) ($vectorScoresByStyle[$sid] ?? 0.0);
                $lex = $this->scoreLexicalDescription($style, $queryTokens);
                $descScore = $vec > 0.0 ? min(1.0, $vec * 0.72 + $lex * 0.28) : $lex;
                $refRender = (string) ($refDna['camera']['render_mode'] ?? '');
                $styleRender = (string) ($canonical['camera']['render_mode'] ?? '');
                if (($refRender === '3d_render' && $styleRender === 'flat_2d') || ($refRender === 'flat_2d' && $styleRender === '3d_render')) {
                    $descScore *= 0.45;
                }
                $rawScores['description'][$sid] = round($descScore, 4);
            }
            if (in_array('dna_traits', $activeChannels, true)) {
                [$rawScores['dna_traits'][$sid], $matchedTraitsByStyle[$sid]] = $this->scoreDnaTraits($style, $canonical, $parsedBrief, $refDna, $requestedDesignType);
            }
            if (in_array('color_lab', $activeChannels, true)) {
                $rawScores['color_lab'][$sid] = $this->parser->paletteSimilarity($queryPaletteLab, $this->extractStylePaletteLab($style, $canonical));
            }
        }

        // Xếp hạng từng kênh (chỉ ứng viên đạt ngưỡng `minChannelScore` mới được tính hạng)
        $channelRanks = [];
        $maxPossibleRrf = 0.0;
        foreach ($activeChannels as $channel) {
            $w = (float) ($weights[$channel] ?? 0.0);
            if ($w <= 0.0) {
                continue;
            }
            $maxPossibleRrf += $w / ($rrfK + 1);
            $eligible = array_filter($rawScores[$channel] ?? [], static fn (float $s): bool => $s >= $minChannelScore);
            arsort($eligible);
            $rank = 1;
            foreach (array_keys($eligible) as $sid) {
                $channelRanks[$channel][$sid] = $rank++;
            }
        }
        if ($maxPossibleRrf <= 0.0) {
            return [];
        }

        $ranked = [];
        foreach ($styles as $style) {
            $sid = (int) $style->id;
            $rrf = 0.0;
            $perChannelScore = [];
            $perChannelRank = [];
            $bestRawSignal = 0.0;

            foreach ($activeChannels as $channel) {
                $w = (float) ($weights[$channel] ?? 0.0);
                $s = round((float) ($rawScores[$channel][$sid] ?? 0.0), 4);
                $perChannelScore[$channel] = $s;
                $bestRawSignal = max($bestRawSignal, $s);
                if (isset($channelRanks[$channel][$sid])) {
                    $perChannelRank[$channel] = $channelRanks[$channel][$sid];
                    $rrf += $w / ($rrfK + $channelRanks[$channel][$sid]);
                }
            }
            if ($rrf <= 0.0) {
                continue;
            }

            [$reasons, $adjustments] = $this->buildReasonsAndAdjustments($style, $perChannelScore, $matchedTraitsByStyle[$sid] ?? [], $parsedBrief, $requestedDesignType);

            $ranked[] = [
                'style_id'           => $sid,
                'style_name'         => (string) $style->name,
                'style_version'      => (int) ($style->active_version_number ?: $style->version ?: 1),
                'design_type'        => (string) ($style->design_type ?: 'product_photo'),
                'rrf_score'          => round($rrf, 5),
                'normalized_score'   => round(min(1.0, $rrf / $maxPossibleRrf), 4),
                'best_raw_signal'    => round($bestRawSignal, 4),
                'channel_scores'     => $perChannelScore,
                'channel_ranks'      => $perChannelRank,
                'reasons'            => $reasons,
                'adjustments_needed' => $adjustments,
            ];
        }

        usort($ranked, static fn (array $a, array $b): int => ($b['rrf_score'] <=> $a['rrf_score']) ?: ($b['best_raw_signal'] <=> $a['best_raw_signal']));

        return $ranked;
    }

    /**
     * CHỨC NĂNG: Lấy điểm cosine vector theo Style có **khử nhân trọng số theo `duplicate_family_key`**.
     *            Nhiều ảnh biến thể cùng họ trong 1 Style chỉ giữ 1 điểm cao nhất (không cộng dồn).
     *
     * @return array<int, float>
     */
    private function buildVectorChannelScores(string $queryText, ?string $designType): array
    {
        if (trim($queryText) === '' || ! $this->embeddingService->isEnabled()) {
            return [];
        }

        $q = $this->embeddingService->embedQueryText($queryText);
        if ($q === null) {
            return [];
        }

        $hits = $this->embeddingService->searchTopK(
            queryVector: $q['vector'],
            entityTypes: [VisualStyleEmbedding::TYPE_STYLE_DNA, VisualStyleEmbedding::TYPE_REFERENCE_DNA],
            designType: $designType,
            topK: 40,
            minScore: 0.15,
            profileKey: $q['profile_key'],
            requireStyle: true,
        );

        $styleScores = [];
        $familyMaxByStyle = [];

        foreach ($hits as $hit) {
            $sid = (int) ($hit['visual_style_id'] ?? 0);
            if ($sid <= 0) {
                continue;
            }
            $score = max(0.0, min(1.0, (float) $hit['score']));

            if ($hit['entity_type'] === VisualStyleEmbedding::TYPE_STYLE_DNA) {
                $styleScores[$sid] = max($styleScores[$sid] ?? 0.0, $score);
                continue;
            }

            // Mỗi duplicate_family_key trong 1 Style chỉ được lấy tối đa 1 điểm đại diện
            $familyKey = trim((string) ($hit['metadata']['duplicate_family_key'] ?? '')) ?: ('ref_' . $hit['entity_id']);
            $familyMaxByStyle[$sid][$familyKey] = max($familyMaxByStyle[$sid][$familyKey] ?? 0.0, $score);
        }

        foreach ($familyMaxByStyle as $sid => $families) {
            $styleScores[$sid] = max($styleScores[$sid] ?? 0.0, max($families));
        }

        return $styleScores;
    }

    /**
     * CHỨC NĂNG: Chấm khớp từ khóa sạch tiếng Việt trên tài liệu 8 DNA đã lọc `content_exclusions`.
     * Không cắt trần mẫu số ở 8 để tránh bão hòa `1.0` giữa nhiều Style 2D cùng chia sẻ từ chung.
     *
     * @param  list<string>  $queryTokens
     */
    private function scoreLexicalDescription(VisualStyle $style, array $queryTokens): float
    {
        if ($queryTokens === []) {
            return 0.0;
        }

        $generic = array_flip([
            'flat', '2d', 'none', 'normal', 'medium', 'balanced', 'center', 'centered', 'solid', 'clean', 'studio',
            'applicable', 'unset', 'digital', 'abstract', 'composition', 'camera', 'lighting', 'environment',
            'color', 'mood', 'typography', 'illustration', 'decoration', 'style', 'design', 'label', 'print',
            'layout', 'mode', 'render', 'surface', 'texture', 'detail', 'level',
        ]);
        $filtered = array_values(array_filter($queryTokens, static fn (string $t): bool => ! isset($generic[$t])));
        $effectiveTokens = $filtered !== [] ? $filtered : $queryTokens;

        $existingEmb = $style->embeddings->firstWhere('entity_type', VisualStyleEmbedding::TYPE_STYLE_DNA);
        $cleanText = ($existingEmb instanceof VisualStyleEmbedding && trim((string) $existingEmb->indexed_text) !== '')
            ? (string) $existingEmb->indexed_text
            : $this->textBuilder->buildForStyle($style)->indexedText;
        $haystackTokens = array_flip($this->parser->extractTokens($cleanText));
        if ($haystackTokens === []) {
            return 0.0;
        }
        $hits = count(array_filter($effectiveTokens, static fn (string $t): bool => isset($haystackTokens[$t])));
        $recall = $hits / max(1, count($effectiveTokens));
        $boost = min(1.0, $hits / max(1, min(count($effectiveTokens), 14)));

        return round(min(1.0, $recall * 0.65 + $boost * 0.35), 4);
    }

    /**
     * CHỨC NĂNG: Chấm khớp đặc trưng 8 DNA (ưu tiên nhóm khách giữ, bỏ qua nhóm đã ghi đè).
     *
     * @param  array<string, mixed>  $canonical
     * @param  array<string, mixed>  $parsedBrief
     * @param  array<string, mixed>  $refDna
     * @return array{0: float, 1: list<string>}
     */
    private function scoreDnaTraits(
        VisualStyle $style,
        array $canonical,
        array $parsedBrief,
        array $refDna,
        ?string $requestedDesignType,
    ): array {
        $totalWeight = 0.0;
        $earned = 0.0;
        $hits = [];

        $targetType = $requestedDesignType ?: ($parsedBrief['inferred_design_type'] ?? null);
        if (is_string($targetType) && $targetType !== '') {
            $totalWeight += 1.5;
            if ((string) $style->design_type === $targetType) {
                $earned += 1.5;
                $hits[] = "Đúng loại thiết kế ({$targetType})";
            }
        }

        $keptSections = (array) ($parsedBrief['kept_sections'] ?? []);
        $colorOverridden = (bool) ($parsedBrief['overrides']['color_overridden'] ?? false);

        foreach ((array) ($parsedBrief['dna_signals'] ?? []) as $section => $signals) {
            if ($colorOverridden && $section === 'color_mood') {
                continue;
            }
            $secWeight = in_array($section, $keptSections, true) ? 1.8 : 1.0;
            $secBlob = Str::ascii(mb_strtolower(json_encode($canonical[$section] ?? [], JSON_UNESCAPED_UNICODE) ?: '', 'UTF-8'));
            foreach ((array) $signals as $sig) {
                $totalWeight += $secWeight;
                if ($secBlob !== '' && str_contains($secBlob, Str::ascii(strtolower((string) $sig)))) {
                    $earned += $secWeight;
                    $hits[] = "{$section}: {$sig}";
                }
            }
        }

        foreach (VisualStyleDnaAdapter::allSections() as $section) {
            if ($colorOverridden && $section === 'color_mood') {
                continue;
            }
            $refGroup = is_array($refDna[$section] ?? null) ? $refDna[$section] : [];
            $styleGroup = is_array($canonical[$section] ?? null) ? $canonical[$section] : [];
            if ($refGroup === []) {
                continue;
            }
            $secWeight = in_array($section, $keptSections, true) ? 2.0 : 1.0;
            foreach ($refGroup as $field => $refVal) {
                $styleVal = $styleGroup[$field] ?? null;
                if (is_scalar($refVal) && trim((string) $refVal) !== '') {
                    $totalWeight += $secWeight;
                    $ratio = $this->compareScalarTrait((string) $refVal, is_scalar($styleVal) ? (string) $styleVal : '');
                    if ($ratio > 0.0) {
                        $earned += $secWeight * $ratio;
                        $hits[] = "{$section}.{$field} = {$refVal}";
                    }
                } elseif (is_array($refVal) && $refVal !== [] && is_array($styleVal)) {
                    $norm = static fn (array $arr): array => array_values(array_filter(array_map(static fn ($v) => is_scalar($v) ? Str::ascii(mb_strtolower(trim((string) $v), 'UTF-8')) : '', $arr)));
                    $refItems = $norm($refVal);
                    $common = array_intersect($refItems, $norm($styleVal));
                    if ($refItems !== []) {
                        $totalWeight += $secWeight;
                        if ($common !== []) {
                            $earned += $secWeight * (count($common) / count($refItems));
                            $hits[] = "{$section}.{$field}: " . implode(', ', array_slice($common, 0, 2));
                        }
                    }
                }
            }
        }

        $score = $totalWeight > 0.0 ? min(1.0, $earned / $totalWeight) : 0.0;
        $refRender = (string) ($refDna['camera']['render_mode'] ?? '');
        $styleRender = (string) ($canonical['camera']['render_mode'] ?? '');
        if (($refRender === '3d_render' && $styleRender === 'flat_2d') || ($refRender === 'flat_2d' && $styleRender === '3d_render')) {
            $score *= 0.45;
        }

        return [round($score, 4), array_values(array_unique($hits))];
    }

    /** So khớp giá trị trait dạng chuỗi (khớp tuyệt đối = 1.0; giao từ khóa >= 1 từ = 0.55). */
    private function compareScalarTrait(string $refVal, string $styleVal): float
    {
        $a = Str::ascii(mb_strtolower(trim($refVal), 'UTF-8'));
        $b = Str::ascii(mb_strtolower(trim($styleVal), 'UTF-8'));
        if ($a === '' || $b === '') {
            return 0.0;
        }
        if ($a === $b) {
            return 1.0;
        }
        $common = array_intersect($this->parser->extractTokens($a), $this->parser->extractTokens($b));

        return $common !== [] ? min(0.85, 0.55 + 0.15 * (count($common) - 1)) : 0.0;
    }

    /** @param array<string, mixed> $parsedBrief @return array<string, mixed> */
    private function extractReferenceDna(?VisualReference $reference, array $parsedBrief): array
    {
        if ($reference === null || $reference->latestAnalysis === null || $reference->latestAnalysis->is_stale) {
            return [];
        }
        $raw = is_array($reference->latestAnalysis->raw_dna_json) ? $reference->latestAnalysis->raw_dna_json : [];
        if ((bool) ($parsedBrief['overrides']['color_overridden'] ?? false)) {
            unset($raw['color_mood']);
        }
        unset($raw['content_exclusions']);

        return $raw;
    }

    /** @param array<string, mixed> $parsedBrief @param array<string, mixed> $refDna */
    private function buildDescriptionQuery(array $parsedBrief, array $refDna): string
    {
        $parts = array_filter([trim((string) ($parsedBrief['raw_text'] ?? ''))]);
        foreach (VisualStyleDnaAdapter::allSections() as $sec) {
            foreach ((array) ($refDna[$sec] ?? []) as $v) {
                if (is_scalar($v) && trim((string) $v) !== '' && ! in_array((string) $v, ['none', 'flat', 'flat_2d', 'normal', 'medium', 'balanced', 'center', 'centered'], true)) {
                    $parts[] = str_replace('_', ' ', (string) $v);
                } elseif (is_array($v)) {
                    foreach ($v as $item) {
                        if (is_scalar($item) && trim((string) $item) !== '' && ! str_starts_with((string) $item, '#')) {
                            $parts[] = str_replace('_', ' ', (string) $item);
                        }
                    }
                }
            }
        }

        return trim(implode(' ', $parts));
    }

    /** @param array<string, mixed> $parsedBrief @return list<array<string, mixed>> */
    private function resolveQueryPaletteLab(?VisualReference $reference, array $parsedBrief, string $queryMode): array
    {
        $useRef = $reference !== null && ($queryMode === 'image' || ($queryMode === 'hybrid' && ! (bool) ($parsedBrief['overrides']['color_overridden'] ?? false)));
        if ($useRef && is_array($reference->python_metrics_json['palette'] ?? null) && $reference->python_metrics_json['palette'] !== []) {
            return array_values($reference->python_metrics_json['palette']);
        }

        return is_array($parsedBrief['target_palette_lab'] ?? null) ? $parsedBrief['target_palette_lab'] : [];
    }

    /** @param array<string, mixed> $canonical @return list<array<string, mixed>> */
    private function extractStylePaletteLab(VisualStyle $style, array $canonical): array
    {
        $metaLab = $style->embeddings->firstWhere('entity_type', VisualStyleEmbedding::TYPE_STYLE_DNA)?->metadata_json['palette_lab'] ?? null;
        if (is_array($metaLab) && $metaLab !== []) {
            return array_values($metaLab);
        }
        $labs = [];
        foreach ($style->styleReferences as $link) {
            $ref = $link->reference;
            if ($ref !== null && $ref->status !== VisualReference::STATUS_REVOKED && $ref->usage_scope === VisualReferenceUsageScope::LibraryShared->value && is_array($ref->python_metrics_json['palette'] ?? null)) {
                $labs = array_merge($labs, $ref->python_metrics_json['palette']);
            }
        }
        if ($labs !== []) {
            return array_slice($labs, 0, 8);
        }

        return array_values(array_filter(array_map('strval', is_array($canonical['color_mood']['palette_hex'] ?? null) ? $canonical['color_mood']['palette_hex'] : [])));
    }

    /**
     * CHỨC NĂNG: Sinh danh sách lý do khớp & hạng mục cần chỉnh tiếng Việt cho UI/Agent.
     *
     * @param  array<string, float>  $channelScores
     * @param  list<string>  $traitHits
     * @param  array<string, mixed>  $parsedBrief
     * @return array{0: list<string>, 1: list<string>}
     */
    private function buildReasonsAndAdjustments(VisualStyle $style, array $channelScores, array $traitHits, array $parsedBrief, ?string $requestedDesignType): array
    {
        $reasons = array_slice($traitHits, 0, 4);
        if (($channelScores['description'] ?? 0.0) >= 0.45) {
            $reasons[] = 'Độ tương đồng mô tả 8 DNA cao (' . round($channelScores['description'] * 100) . '%)';
        }
        if (($channelScores['color_lab'] ?? 0.0) >= 0.55) {
            $reasons[] = 'Bảng màu CIE Lab gần khớp (' . round($channelScores['color_lab'] * 100) . '%)';
        }
        $reasons = $reasons !== [] ? $reasons : ["Khớp tổng hợp RRF trong thư viện ({$style->design_type})"];

        $ov = (array) ($parsedBrief['overrides'] ?? []);
        $hexes = implode(', ', (array) ($parsedBrief['target_colors_hex'] ?? []));
        $d = is_array($parsedBrief['dimensions_mm'] ?? null) ? $parsedBrief['dimensions_mm'] : null;
        $adjustments = array_values(array_filter([
            ! empty($ov['subject_swap']) ? ('Đổi chủ thể sang: ' . $ov['subject_swap']) : null,
            ! empty($ov['color_overridden']) ? ('Ghi đè màu nền/tông màu theo brief' . ($hexes !== '' ? " ({$hexes})" : '')) : null,
            ! empty($ov['remove_character']) ? 'Loại bỏ nhân vật/linh vật khỏi bố cục' : null,
            ! empty($ov['brand_emphasis']) ? ('Tăng kích thước & điểm nhấn tên thương hiệu: ' . $ov['brand_emphasis']) : null,
            $d !== null ? "Điều chỉnh tỷ lệ in {$d['width_mm']}×{$d['height_mm']} mm" : null,
            ($requestedDesignType !== null && (string) $style->design_type !== $requestedDesignType) ? "Chuyển đổi preset từ {$style->design_type} sang {$requestedDesignType}" : null,
        ]));

        return [array_values(array_unique($reasons)), array_values(array_unique($adjustments))];
    }
}
