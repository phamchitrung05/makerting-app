<?php

namespace Modules\VisualStyle\Services\Exploration;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Modules\VisualStyle\Enums\VisualExplorationPackStatus;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualStyleMixStatus;
use Modules\VisualStyle\Models\VisualExplorationPack;
use Modules\VisualStyle\Models\VisualExplorationVariant;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleMix;
use Modules\VisualStyle\Services\Dna\VisualIngredientDnaBridge;
use Modules\VisualStyle\Services\Embedding\VisualContentScrubber;
use Modules\VisualStyle\Services\Mixing\VisualStyleMixResolverService;
use Modules\VisualStyle\Services\VisualStyleDnaAdapter;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ chốt mẫu và khóa công thức DNA cho bộ phương án
 * phối đa phương án (`VisualExplorationSelectionService`).
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - selectVariant(): chốt mẫu (kèm ghép nhóm DNA nếu có) và khóa mix vào `case_id` gốc.
 * - resolveValidatedHybrids(): kiểm tra đầu vào ghép nhóm và ánh xạ sang variant nguồn.
 * - isAlreadyLocked() / assertSourcesNotRevoked(): nhận biết bấm trùng; chặn ảnh đã bị thu hồi quyền.
 * - mergeHybridFormula(): thay nhóm DNA, `section_states` và `dna_sources` từ slot nguồn; kiểu khung đi theo bố cục.
 *   Giữ màu đã phối của gói cũ nhưng không gắn ảnh nền làm nguồn bảng màu.
 * - collectExclusionTerms(): gom cụm từ loại trừ từ Style nền và ảnh `ref:N` liên quan.
 * - scrubDnaSections(): gột sạch chuỗi trong 8 nhóm DNA mà không đụng số, bool, `section_states`.
 * - scrubArrayRecursive(): duyệt đệ quy mảng trong nhóm DNA để bỏ chuỗi rỗng sau scrub.
 * - parseReferenceId(): trích ID ảnh tham chiếu từ biểu thức `ref:N`.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Mẫu gốc, nhóm mượn → bộ đã khóa và hồ sơ gu cập nhật.
 * =====================================================================
 */
class VisualExplorationSelectionService
{
    /** CHỨC NĂNG: Nhận các dịch vụ phụ thuộc qua DI. */
    public function __construct(
        private readonly VisualStyleMixResolverService $mixResolver,
        private readonly VisualContentScrubber $scrubber,
        private readonly CustomerVisualTasteService $tasteService,
        private readonly VisualIngredientDnaBridge $dnaBridge,
        private readonly VisualExplorationHybridMaterial $hybridMaterial,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Chốt 1 phương án trong pack (hoặc ghép từng nhóm DNA từ slot
     * khác cùng pack), khóa công thức vào `case_id` gốc và cập nhật hồ sơ gu.
     * =====================================================================
     * INPUT : VisualExplorationPack $pack, VisualExplorationVariant $variant,
     *         ?string $feedback, array<string, string> $hybridSections, ?int $userId.
     * OUTPUT: VisualExplorationPack (đã refresh và load variants, selectedVariant, lockedMix).
     * SIDE EFFECT: Ghi bản phối khóa vào `visual_style_mixes`, cập nhật pack/variants,
     *              gọi `CustomerVisualTasteService::rebuildProfile()` sau commit.
     * EXCEPTION/TRANSACTION: Chạy trong 1 `DB::transaction` với `lockForUpdate()`;
     *                        ném `InvalidArgumentException` tiếng Việt khi đầu vào sai.
     * =====================================================================
     *
     * @param  array<string, string>  $hybridSections
     */
    public function selectVariant(
        VisualExplorationPack $pack,
        VisualExplorationVariant $variant,
        ?string $feedback = null,
        array $hybridSections = [],
        ?int $userId = null,
    ): VisualExplorationPack {
        $trimmed = trim((string) ($feedback ?? ''));
        $normalizedFeedback = $trimmed === '' ? null : mb_substr($trimmed, 0, 2000, 'UTF-8');

        [$lockedPack, $changed] = DB::transaction(function () use ($pack, $variant, $normalizedFeedback, $hybridSections, $userId): array {
            $lockedPack = VisualExplorationPack::query()->whereKey($pack->id)->lockForUpdate()->first();
            if ($lockedPack === null) {
                throw new InvalidArgumentException('Không tìm thấy bộ phương án cần chốt.');
            }
            if ($lockedPack->status === VisualExplorationPackStatus::Generating) {
                throw new InvalidArgumentException('Bộ phương án đang tạo ảnh, chưa thể chốt mẫu lúc này.');
            }

            $packVariants = VisualExplorationVariant::query()->where('pack_id', $lockedPack->id)->with('mix')->get();
            $lockedVariant = $packVariants->firstWhere('id', $variant->id);
            if ($lockedVariant === null) {
                throw new InvalidArgumentException('Phương án được chọn không thuộc bộ phương án này.');
            }
            if ($lockedVariant->mix === null) {
                throw new InvalidArgumentException('Phương án được chọn không còn bản phối DNA hợp lệ.');
            }

            $effectiveHybrids = $this->resolveValidatedHybrids($packVariants, $lockedVariant, $hybridSections);
            [$finalDna, $finalSources] = $this->mergeHybridFormula($lockedVariant->mix, $effectiveHybrids);
            if (isset($effectiveHybrids['environment']) || isset($effectiveHybrids['color_mood'])) {
                $finalDna = $this->hybridMaterial->align(
                    $finalDna, $finalSources, $lockedVariant->mix, ($effectiveHybrids['environment'] ?? null)?->mix,
                    isset($effectiveHybrids['camera']), (string) $lockedPack->brief_text,
                );
            }
            if (($exclusionTerms = $this->collectExclusionTerms($lockedVariant, $effectiveHybrids)) !== []) {
                $finalDna = $this->scrubDnaSections($finalDna, $exclusionTerms);
            }

            if ($this->isAlreadyLocked($lockedPack, $lockedVariant, $finalDna, $finalSources)) {
                if ($normalizedFeedback !== null) {
                    $lockedPack->update(['selected_feedback' => $normalizedFeedback]);
                }

                return [$lockedPack, false];
            }
            $this->assertSourcesNotRevoked($finalSources);

            $lockedMix = $this->mixResolver->adoptLockedMix($lockedPack->case_id, $lockedVariant->mix, $finalDna, $finalSources, $userId);
            VisualExplorationVariant::query()->where('pack_id', $lockedPack->id)->update(['is_selected' => false]);
            VisualExplorationVariant::query()->whereKey($lockedVariant->id)->update(['is_selected' => true]);
            $lockedPack->forceFill([
                'status'              => VisualExplorationPackStatus::Selected->value,
                'selected_variant_id' => $lockedVariant->id,
                'locked_case_mix_id'  => $lockedMix->id,
                'selected_feedback'   => $normalizedFeedback,
                'selected_at'         => now(),
            ])->save();

            return [$lockedPack, true];
        });

        if ($changed && $lockedPack->customer_id !== null) {
            try {
                $this->tasteService->rebuildProfile((int) $lockedPack->customer_id);
            } catch (Throwable $exception) {
                Log::warning('Không thể cập nhật hồ sơ gu khách hàng sau khi chốt mẫu.', [
                    'pack_id' => $lockedPack->id, 'customer_id' => $lockedPack->customer_id, 'error' => $exception->getMessage(),
                ]);
            }
        }

        return $lockedPack->refresh()->load(['variants', 'selectedVariant', 'lockedMix']);
    }

    /** Bấm trùng: đúng phương án, đúng công thức (kể cả phần ghép) và bản khóa đó vẫn đang là bản hiện hành của case. */
    private function isAlreadyLocked(VisualExplorationPack $pack, VisualExplorationVariant $variant, array $finalDna, array $finalSources): bool
    {
        $current = $pack->status === VisualExplorationPackStatus::Selected
            && (int) $pack->selected_variant_id === (int) $variant->id
                ? $pack->lockedMix
                : null;

        return $current !== null
            && $current->status === VisualStyleMixStatus::Locked
            && $current->resolved_dna_json == $finalDna
            && $current->dna_sources_json == $finalSources;
    }

    /** Chặn chốt công thức còn dùng ảnh đã bị thu hồi quyền sau khi lập phương án. */
    private function assertSourcesNotRevoked(array $sources): void
    {
        $refIds = array_values(array_filter(array_map($this->parseReferenceId(...), $sources)));
        $revokedId = $refIds === [] ? null : VisualReference::query()
            ->whereIn('id', $refIds)
            ->where('status', VisualReference::STATUS_REVOKED)
            ->value('id');
        if ($revokedId !== null) {
            throw new InvalidArgumentException("Mẫu chất liệu #{$revokedId} trong phương án này đã bị thu hồi quyền dùng, vui lòng chọn phương án khác.");
        }
    }

    /** Kiểm tra đầu vào ghép nhóm DNA và ánh xạ sang variant nguồn (bỏ qua nếu trùng slot đang chọn). */
    private function resolveValidatedHybrids(Collection $packVariants, VisualExplorationVariant $selectedVariant, array $hybridSections): array
    {
        $validSections = VisualStyleDnaAdapter::allSections();
        $selectedSlot = strtoupper(trim((string) $selectedVariant->slot_code));
        $variantsBySlot = $packVariants->keyBy(fn (VisualExplorationVariant $v): string => strtoupper(trim((string) $v->slot_code)));

        $effective = [];
        foreach ($hybridSections as $section => $slotCode) {
            if (! is_string($section) || ! in_array($section, $validSections, true)) {
                throw new InvalidArgumentException("Nhóm DNA không hợp lệ: {$section}.");
            }
            $normalizedSlot = is_scalar($slotCode) ? strtoupper(trim((string) $slotCode)) : '';
            $donor = $normalizedSlot !== '' ? $variantsBySlot->get($normalizedSlot) : null;
            if ($donor === null) {
                throw new InvalidArgumentException("Không tìm thấy phương án nguồn ở slot {$normalizedSlot}.");
            }
            if ($normalizedSlot === $selectedSlot) {
                continue;
            }
            if ($donor->mix === null) {
                throw new InvalidArgumentException("Phương án nguồn ở slot {$normalizedSlot} không còn bản phối DNA hợp lệ.");
            }
            $effective[$section] = $donor;
        }

        return $effective;
    }

    /**
     * INPUT: Bản phối gốc và các phương án cho mượn. OUTPUT: DNA và nguồn đã ghép.
     * SIDE EFFECT: Đọc ngăn nguồn màu để bỏ liên kết nhầm sang ảnh nền cũ.
     * Thay từng nhóm DNA được ghép cùng `section_states` và `dna_sources` từ slot nguồn tương ứng.
     * Kiểu khung nằm trong `environment` nhưng luôn lấy theo mẫu cung cấp bố cục, không theo mẫu cung cấp nền.
     */
    private function mergeHybridFormula(VisualStyleMix $baseMix, array $effectiveHybrids): array
    {
        $finalDna = is_array($baseMix->resolved_dna_json) ? $baseMix->resolved_dna_json : [];
        $finalSources = is_array($baseMix->dna_sources_json) ? $baseMix->dna_sources_json : [];

        foreach ($effectiveHybrids as $section => $donorVariant) {
            $donorDna = is_array($donorVariant->mix->resolved_dna_json) ? $donorVariant->mix->resolved_dna_json : [];
            $donorSources = is_array($donorVariant->mix->dna_sources_json) ? $donorVariant->mix->dna_sources_json : [];
            $donorStates = is_array($donorDna['section_states'] ?? null) ? $donorDna['section_states'] : [];

            if (array_key_exists($section, $donorDna)) {
                $finalDna[$section] = $donorDna[$section];
            } else {
                unset($finalDna[$section]);
            }

            if (array_key_exists($section, $donorStates)) {
                $finalDna['section_states'] = is_array($finalDna['section_states'] ?? null) ? $finalDna['section_states'] : [];
                $finalDna['section_states'][$section] = $donorStates[$section];
            } elseif (is_array($finalDna['section_states'] ?? null)) {
                unset($finalDna['section_states'][$section]);
            }

            if (array_key_exists($section, $donorSources) && $donorSources[$section] !== null && $donorSources[$section] !== '') {
                $finalSources[$section] = $donorSources[$section];
            } else {
                unset($finalSources[$section]);
            }
        }

        if (isset($effectiveHybrids['composition']) || isset($effectiveHybrids['environment'])) {
            $frameDna = ($effectiveHybrids['composition']->mix ?? $baseMix)->resolved_dna_json;
            $finalDna = $this->dnaBridge->replaceFrameFields($finalDna, is_array($frameDna) ? $frameDna : []);
        }

        $colorId = $this->parseReferenceId($finalSources['color_mood'] ?? null);
        if ($colorId && VisualReference::query()->whereKey($colorId)
            ->where('ingredient_category', VisualIngredientCategory::BackgroundTexture->value)->exists()) {
            unset($finalSources['color_mood']);
        }

        return [$finalDna, $finalSources];
    }

    /** Gom danh sách cụm từ loại trừ từ Style nền và ảnh `ref:N` của variant chọn lẫn các slot ghép. */
    private function collectExclusionTerms(VisualExplorationVariant $selectedVariant, array $effectiveHybrids): array
    {
        $styleIds = [];
        $refIds = [];
        foreach ([$selectedVariant, ...array_values($effectiveHybrids)] as $item) {
            foreach ([$item->style_id, $item->mix?->style_id] as $id) {
                if (is_numeric($id) && (int) $id > 0) {
                    $styleIds[(int) $id] = (int) $id;
                }
            }
            foreach ([$item->dna_sources_json, $item->mix?->dna_sources_json] as $sources) {
                foreach (is_array($sources) ? $sources : [] as $spec) {
                    if (($refId = $this->parseReferenceId($spec)) !== null) {
                        $refIds[$refId] = $refId;
                    }
                }
            }
        }

        $exclusions = [];
        foreach ($styleIds !== [] ? VisualStyle::query()->whereIn('id', array_values($styleIds))->get(['id', 'dna_json']) : [] as $style) {
            $exclusions[] = $style->dna_json['content_exclusions'] ?? null;
        }
        foreach ($refIds !== [] ? VisualReference::query()->whereIn('id', array_values($refIds))->with('latestAnalysis')->get() : [] as $ref) {
            if ($ref->latestAnalysis !== null) {
                $exclusions[] = $ref->latestAnalysis->raw_dna_json['content_exclusions'] ?? null;
                $exclusions[] = $ref->latestAnalysis->content_exclusions_json;
            }
        }

        return $this->scrubber->collectTerms(...$exclusions);
    }

    /** Gột sạch mọi giá trị chuỗi trong 8 nhóm DNA; giữ nguyên số, bool và `section_states`. */
    private function scrubDnaSections(array $dna, array $terms): array
    {
        foreach (VisualStyleDnaAdapter::allSections() as $section) {
            if (! array_key_exists($section, $dna)) {
                continue;
            }
            if (is_array($dna[$section])) {
                $dna[$section] = $this->scrubArrayRecursive($dna[$section], $terms);
            } elseif (is_string($dna[$section])) {
                $cleaned = $this->scrubber->scrub($dna[$section], $terms);
                if ($cleaned === '') {
                    unset($dna[$section]);
                } else {
                    $dna[$section] = $cleaned;
                }
            }
        }

        return $dna;
    }

    /** Duyệt đệ quy mảng trong nhóm DNA để scrub chuỗi, bỏ phần tử thành rỗng và giữ nguyên số/bool. */
    private function scrubArrayRecursive(array $data, array $terms): array
    {
        $isList = array_is_list($data);
        $result = [];
        foreach ($data as $key => $value) {
            if (is_string($value) && ($value = $this->scrubber->scrub($value, $terms)) === '') {
                continue;
            }
            if (is_array($value)) {
                $value = $this->scrubArrayRecursive($value, $terms);
            }
            $isList ? ($result[] = $value) : ($result[$key] = $value);
        }

        return $result;
    }

    /** Trích ID ảnh tham chiếu từ chuỗi `ref:N`/`ref_N`, số nguyên dương hoặc mảng có `reference_id`. */
    private function parseReferenceId(mixed $spec): ?int
    {
        $id = is_int($spec) ? $spec : (is_array($spec) && is_numeric($spec['reference_id'] ?? null) ? (int) $spec['reference_id'] : null);

        return $id !== null
            ? ($id > 0 ? $id : null)
            : ((is_string($spec) && preg_match('/^ref[_:](\d+)$/i', trim($spec), $m) === 1) ? (int) $m[1] : null);
    }
}
