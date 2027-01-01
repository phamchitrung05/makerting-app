<?php

namespace Modules\VisualStyle\Services\Exploration;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualExplorationPackStatus;
use Modules\VisualStyle\Models\VisualCustomerTasteProfile;
use Modules\VisualStyle\Models\VisualExplorationPack;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualStyle;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ tính hồ sơ gu thẩm mỹ khách hàng từ lịch sử pack đã chốt
 * (`CustomerVisualTasteService`): tính lại từ đầu, tính boost giảm dần theo thời gian,
 * lấy công thức gu cũ còn hiệu lực và nhận diện brief đổi phong cách mới.
 * CÁC HÀM/METHOD TRONG FILE: rebuildProfile(), buildBoostMapForDesignType(), historyFormula(),
 * briefRequestsFreshStyle(), accumulateStat(), buildRankedEntries(), extractPaletteHexes(),
 * buildTasteSummary(), parseReferenceId().
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Lịch sử đã chốt → hồ sơ gu, điểm ưu tiên và công thức cũ.
 * =====================================================================
 */
class CustomerVisualTasteService
{
    private const MAX_PACKS = 200;
    private const MAX_ITEMS_PER_TYPE = 20;
    private const MAX_PALETTE_PER_TYPE = 6;
    private const MAX_SUMMARY_LENGTH = 1000;
    private const DEFAULT_MAX_TASTE_BOOST = 0.15;
    private const DEFAULT_HALF_LIFE_DAYS = 90.0;
    private const MIN_BOOST_THRESHOLD = 0.005;

    /** @var array<string, string> Ánh xạ nhóm DNA sang 5 ngăn chất liệu trong hồ sơ gu. */
    private const DNA_SECTION_TO_CATEGORY = [
        'typography' => 'typography', 'composition' => 'layout_frame',
        'environment' => 'background_texture', 'decoration' => 'decoration_motif',
        'color_mood' => 'color_palette',
    ];

    /** @var list<string> Các cụm từ không dấu biểu thị khách muốn đổi phong cách mới. */
    private const FRESH_STYLE_PHRASES = [
        'doi moi hoan toan', 'lam moi hoan toan', 'khac mau cu', 'khong giong mau cu',
        'khac han lan truoc', 'phong cach moi', 'doi phong cach', 'style moi',
    ];

    /**
     * CHỨC NĂNG: Tính lại hồ sơ gu từ tối đa 200 pack đã chốt mới nhất; không có pack thì xóa hồ sơ.
     * INPUT : int $customerId. OUTPUT: ?VisualCustomerTasteProfile.
     * SIDE EFFECT: Đọc `visual_exploration_packs`, xóa hoặc `updateOrCreate` `visual_customer_taste_profiles` (giữ `disliked_traits_json`).
     */
    public function rebuildProfile(int $customerId): ?VisualCustomerTasteProfile
    {
        $packs = VisualExplorationPack::query()->where('customer_id', $customerId)
            ->where('status', VisualExplorationPackStatus::Selected->value)
            ->with('lockedMix.style')->orderByDesc('selected_at')->orderByDesc('id')->limit(self::MAX_PACKS)->get();
        if ($packs->isEmpty()) {
            VisualCustomerTasteProfile::query()->forCustomer($customerId)->delete();
            return null;
        }

        $designTypeCounts = $styleBuckets = $styleNames = $paletteByType = [];
        $ingredientBuckets = array_fill_keys(array_values(self::DNA_SECTION_TO_CATEGORY), []);

        // Đối chiếu theo lô vì các bản phối cũ có thể trỏ color_mood vào ảnh nền.
        $paletteIds = $packs->map(fn ($pack) => $this->parseReferenceId($pack->lockedMix?->dna_sources_json['color_mood'] ?? null))
            ->filter()->unique();
        $palettes = VisualReference::query()->whereIn('id', $paletteIds)
            ->where('ingredient_category', self::DNA_SECTION_TO_CATEGORY['color_mood'])->pluck('id', 'id');

        foreach ($packs as $pack) {
            $mix = $pack->lockedMix;
            $designType = trim((string) ($pack->design_type ?: ($mix?->design_type ?? '')));
            if ($designType === '') {
                continue;
            }
            $selectedAt = $pack->selected_at ?? $pack->updated_at ?? $pack->created_at;
            $designTypeCounts[$designType] = ($designTypeCounts[$designType] ?? 0) + 1;
            if ($mix === null) {
                continue;
            }
            if (($styleId = $mix->style_id !== null ? (int) $mix->style_id : 0) > 0) {
                $this->accumulateStat($styleBuckets, $designType, $styleId, $selectedAt);
                if (! isset($styleNames[$styleId]) && trim((string) ($mix->style?->name ?? '')) !== '') {
                    $styleNames[$styleId] = trim((string) $mix->style->name);
                }
            }
            $dnaSources = is_array($mix->dna_sources_json) ? $mix->dna_sources_json : [];
            foreach (self::DNA_SECTION_TO_CATEGORY as $section => $category) {
                if (($refId = $this->parseReferenceId($dnaSources[$section] ?? null)) !== null) {
                    if ($section === 'color_mood' && ! isset($palettes[$refId])) {
                        continue;
                    }
                    $this->accumulateStat($ingredientBuckets[$category], $designType, $refId, $selectedAt);
                }
            }
            $this->extractPaletteHexes($paletteByType, $designType, $mix->resolved_dna_json);
        }

        arsort($designTypeCounts);
        $preferredStyles = $this->buildRankedEntries($styleBuckets, 'style_id');
        $preferredIngredients = [];
        foreach (self::DNA_SECTION_TO_CATEGORY as $category) {
            $preferredIngredients[$category] = $this->buildRankedEntries($ingredientBuckets[$category], 'reference_id');
        }
        $latestPack = $packs->first();

        return VisualCustomerTasteProfile::query()->updateOrCreate(
            ['customer_id' => $customerId],
            [
                'preferred_design_types_json'   => $designTypeCounts,
                'preferred_style_ids_json'      => $preferredStyles,
                'preferred_ingredient_ids_json' => $preferredIngredients,
                'preferred_palette_hex_json'    => $paletteByType,
                'taste_summary'                 => $this->buildTasteSummary($designTypeCounts, $preferredStyles, $styleNames, $paletteByType),
                'selection_count'               => $packs->count(),
                'last_selected_pack_id'         => (int) $latestPack->id,
                'last_selected_at'              => $latestPack->selected_at ?? $latestPack->updated_at ?? $latestPack->created_at,
            ],
        );
    }

    /**
     * CHỨC NĂNG: Tính map `[reference_id => boost]` theo loại ấn phẩm, giảm một nửa sau mỗi `taste_half_life_days` ngày.
     * INPUT : int $customerId, string $designType. OUTPUT: array<int, float>.
     * SIDE EFFECT: Đọc `visual_customer_taste_profiles`.
     *
     * @return array<int, float>
     */
    public function buildBoostMapForDesignType(int $customerId, string $designType): array
    {
        $designType = trim($designType);
        $profile = $designType !== '' ? VisualCustomerTasteProfile::query()->forCustomer($customerId)->first() : null;
        $ingredientsByCategory = $profile?->preferred_ingredient_ids_json;
        $configuredMax = config('visualstyle.matching.ingredients.max_taste_boost', self::DEFAULT_MAX_TASTE_BOOST);
        $maxBoost = is_numeric($configuredMax) ? max(0.0, (float) $configuredMax) : self::DEFAULT_MAX_TASTE_BOOST;
        $configuredHalfLife = config('visualstyle.exploration.taste_half_life_days', self::DEFAULT_HALF_LIFE_DAYS);
        $halfLifeDays = is_numeric($configuredHalfLife) && $configuredHalfLife > 0 ? (float) $configuredHalfLife : self::DEFAULT_HALF_LIFE_DAYS;
        if (! is_array($ingredientsByCategory) || $maxBoost <= 0.0) {
            return [];
        }

        $now = now();
        $boostMap = [];
        foreach ($ingredientsByCategory as $items) {
            foreach (is_array($items) ? $items : [] as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $itemType = is_string($item['design_type'] ?? null) ? trim($item['design_type']) : '';
                $refId = is_numeric($item['reference_id'] ?? null) ? (int) $item['reference_id'] : 0;
                $score = is_numeric($item['score'] ?? null) ? (float) $item['score'] : -1.0;
                $rawLast = $item['last_selected_at'] ?? null;
                if ($itemType !== $designType || $refId <= 0 || $score <= 0.0 || ! is_string($rawLast) || trim($rawLast) === '') {
                    continue;
                }
                try {
                    $days = max(0.0, Carbon::parse($rawLast)->diffInSeconds($now, false) / 86400.0);
                } catch (Throwable) {
                    continue;
                }
                $boost = round(min($maxBoost, $score * (0.5 ** ($days / $halfLifeDays)) * $maxBoost), 4);
                if ($boost >= self::MIN_BOOST_THRESHOLD) {
                    $boostMap[$refId] = max($boostMap[$refId] ?? 0.0, $boost);
                }
            }
        }

        return $boostMap;
    }

    /**
     * CHỨC NĂNG: Lấy công thức chốt gần nhất cùng loại ấn phẩm nếu Style còn active và ảnh chưa bị thu hồi.
     * INPUT : int $customerId, string $designType. OUTPUT: ?array{style_id: ?int, name: string, dna_sources: array<string, string>}.
     * SIDE EFFECT: Đọc `visual_exploration_packs`, `visual_styles`, `visual_references`.
     *
     * @return array{style_id: ?int, name: string, dna_sources: array<string, string>}|null
     */
    public function historyFormula(int $customerId, string $designType): ?array
    {
        $designType = trim($designType);
        $pack = $designType !== ''
            ? VisualExplorationPack::query()->where('customer_id', $customerId)->where('design_type', $designType)
                ->where('status', VisualExplorationPackStatus::Selected->value)
                ->with('lockedMix')->orderByDesc('selected_at')->orderByDesc('id')->first()
            : null;
        if (($mix = $pack?->lockedMix) === null) {
            return null;
        }

        $styleId = $mix->style_id !== null ? (int) $mix->style_id : null;
        $styleName = '';
        if ($styleId !== null) {
            $style = VisualStyle::query()->active()->whereKey($styleId)->first(['id', 'name']);
            if ($style === null) {
                return null;
            }
            $styleName = trim((string) $style->name);
        }

        $dnaSources = $parsedRefs = [];
        foreach (array_keys(self::DNA_SECTION_TO_CATEGORY) as $section) {
            if (($refId = $this->parseReferenceId(is_array($mix->dna_sources_json) ? ($mix->dna_sources_json[$section] ?? null) : null)) !== null) {
                $parsedRefs[$section] = $refId;
            }
        }
        if ($parsedRefs !== []) {
            $validLookup = VisualReference::query()->whereIn('id', array_values(array_unique($parsedRefs)))
                ->where('status', '!=', VisualReference::STATUS_REVOKED)
                ->pluck('ingredient_category', 'id');
            foreach ($parsedRefs as $section => $refId) {
                if ($validLookup->has($refId) && ($section !== 'color_mood' || $validLookup[$refId] === self::DNA_SECTION_TO_CATEGORY[$section])) {
                    $dnaSources[$section] = 'ref:' . $refId;
                }
            }
        }

        return ($styleId === null && $dnaSources === []) ? null : ['style_id' => $styleId, 'name' => $styleName, 'dna_sources' => $dnaSources];
    }

    /**
     * CHỨC NĂNG: Nhận diện mô tả yêu cầu có hàm ý đổi phong cách mới hoàn toàn (bỏ dấu/hoa thường);
     * câu phủ định như "không đổi phong cách", "đừng đổi phong cách" thì không tính.
     * INPUT : string $briefText. OUTPUT: bool. SIDE EFFECT: không.
     */
    public function briefRequestsFreshStyle(string $briefText): bool
    {
        $normalized = (string) preg_replace('/\s+/', ' ', trim(mb_strtolower(Str::ascii($briefText), 'UTF-8')));
        $normalized = (string) preg_replace(
            '/\b(?:khong|chua|khoi|dung(?= (?:thay )?doi))(?: can| muon| phai| nen)*(?: thay)? (?:' . implode('|', self::FRESH_STYLE_PHRASES) . ')/',
            '',
            $normalized,
        );
        foreach (self::FRESH_STYLE_PHRASES as $phrase) {
            if ($normalized !== '' && str_contains($normalized, $phrase)) {
                return true;
            }
        }

        return false;
    }

    /** Cộng dồn số lần chọn và thời điểm chốt mới nhất theo `(design_type, id)`. */
    private function accumulateStat(array &$buckets, string $designType, int $id, ?CarbonInterface $selectedAt): void
    {
        $entry = $buckets[$designType][$id] ?? ['count' => 0, 'last_selected_at' => null];
        $entry['count']++;
        if ($selectedAt !== null && ($entry['last_selected_at'] === null || $selectedAt->gt($entry['last_selected_at']))) {
            $entry['last_selected_at'] = $selectedAt;
        }
        $buckets[$designType][$id] = $entry;
    }

    /** Chuẩn hóa điểm 0..1 theo từng loại ấn phẩm, sắp giảm dần rồi giới hạn 20 mục/loại. */
    private function buildRankedEntries(array $bucketsByType, string $idKey): array
    {
        $result = [];
        $cmp = static fn (array $a, array $b): int => ($b['score'] <=> $a['score']) ?: ($b['_ts'] <=> $a['_ts']) ?: ($a[$idKey] <=> $b[$idKey]);
        foreach ($bucketsByType as $designType => $itemsById) {
            if ($itemsById === []) {
                continue;
            }
            $maxCount = max(array_column($itemsById, 'count'));
            $perType = [];
            foreach ($itemsById as $id => $stat) {
                $ts = $stat['last_selected_at'];
                $perType[] = [
                    $idKey => (int) $id, 'design_type' => $designType,
                    'score' => round($stat['count'] / $maxCount, 4), 'selected_count' => (int) $stat['count'],
                    'last_selected_at' => $ts instanceof CarbonInterface ? $ts->toIso8601String() : null,
                    '_ts' => $ts instanceof CarbonInterface ? $ts->getTimestamp() : 0,
                ];
            }
            usort($perType, $cmp);
            array_push($result, ...array_slice($perType, 0, self::MAX_ITEMS_PER_TYPE));
        }
        usort($result, $cmp);
        foreach ($result as &$row) {
            unset($row['_ts']);
        }
        return $result;
    }

    /** Gom tối đa 6 mã màu `#RRGGBB` viết hoa không trùng theo loại ấn phẩm, ưu tiên lần chốt mới. */
    private function extractPaletteHexes(array &$paletteByType, string $designType, mixed $resolvedDna): void
    {
        $palette = is_array($resolvedDna) ? ($resolvedDna['color_mood']['palette_hex'] ?? null) : null;
        if (! is_array($palette)) {
            return;
        }
        $existing = $paletteByType[$designType] ?? [];
        foreach ($palette as $rawColor) {
            if (count($existing) >= self::MAX_PALETTE_PER_TYPE) {
                break;
            }
            if (is_string($rawColor) && preg_match('/^#[0-9A-F]{6}$/', $hex = strtoupper(trim($rawColor))) === 1 && ! in_array($hex, $existing, true)) {
                $existing[] = $hex;
            }
        }
        if ($existing !== []) {
            $paletteByType[$designType] = $existing;
        }
    }

    /** Tự ghép câu tóm tắt gu tiếng Việt cho từng loại ấn phẩm (tối đa 1000 ký tự). */
    private function buildTasteSummary(array $designTypeCounts, array $preferredStyles, array $styleNames, array $paletteByType): string
    {
        $topStyleByType = $sentences = [];
        foreach ($preferredStyles as $row) {
            $topStyleByType[$row['design_type']] ??= (int) $row['style_id'];
        }
        foreach ($designTypeCounts as $designType => $count) {
            $parts = [sprintf('%s: đã chốt %d lần', VisualDesignType::tryFrom($designType)?->label() ?? $designType, $count)];
            if (($topId = $topStyleByType[$designType] ?? null) !== null && isset($styleNames[$topId])) {
                $parts[] = sprintf('hay chọn nền "%s"', $styleNames[$topId]);
            }
            if (($colors = $paletteByType[$designType] ?? []) !== []) {
                $parts[] = 'màu ' . implode(', ', $colors);
            }
            $sentences[] = implode(', ', $parts) . '.';
        }

        return mb_substr(implode(' ', $sentences), 0, self::MAX_SUMMARY_LENGTH, 'UTF-8');
    }

    /** Tách `reference_id` nguyên dương từ token dạng `ref:22`. */
    private function parseReferenceId(mixed $token): ?int
    {
        return is_string($token) && preg_match('/^ref:(\d+)$/', trim($token), $m) === 1 && (int) $m[1] > 0 ? (int) $m[1] : null;
    }
}
