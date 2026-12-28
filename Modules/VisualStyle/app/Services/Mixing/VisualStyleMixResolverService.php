<?php

namespace Modules\VisualStyle\Services\Mixing;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\VisualStyle\DTOs\VisualStyleMixRequestDto;
use Modules\VisualStyle\DTOs\VisualStyleMixResultDto;
use Modules\VisualStyle\Enums\VisualStyleMixStatus;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleMix;
use Modules\VisualStyle\Services\Matching\VisualBriefSignalParser;
use Modules\VisualStyle\Services\VisualStyleDnaAdapter;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ điều phối Phối trộn DNA 3 lớp
 * (`VisualStyleMixResolverService`) theo thứ tự ưu tiên chuẩn Giai đoạn 2
 * mà KHÔNG bao giờ làm thay đổi Style gốc đã phát hành.
 * =====================================================================
 *
 * Thứ tự ưu tiên hợp nhất:
 * (1) Quyền ảnh & giới hạn kỹ thuật `Print Profile` & nội dung khóa bắt buộc
 * → (2) Yêu cầu mới nhất của khách theo từng trường (`overrides` + `briefText`)
 * → (3) Nguồn ảnh chỉ định theo từng nhóm (`dna_sources`)
 * → (4) Style đã phát hành (`VisualStyleVersion` / `active_version_number`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - resolve(): tổng hợp bản phối 3 lớp, lưu lịch sử `(case_id, brief_version)` & trả DTO.
 * - listByCase(): lấy toàn bộ lịch sử phiên bản bản phối thuộc 1 `case_id`.
 * - lockMix(): khóa cố định 1 bản phối do nhân viên/người dùng chốt.
 * - resolvePreservedMinorEdit(): giữ nguyên Style/bố cục khi khách chỉ sửa SĐT/chi tiết nhỏ.
 * - persistMix(): ghi phiên bản mới trong transaction & chuyển bản cũ sang `superseded`.
 * =====================================================================
 */
class VisualStyleMixResolverService
{
    public function __construct(
        private readonly VisualBriefSignalParser $parser,
        private readonly VisualStyleMixGuard $guard,
        private readonly VisualStyleMixLayerMerger $merger,
    ) {}

    /**
     * CHỨC NĂNG: Hợp nhất DNA 3 lớp theo đúng thứ tự ưu tiên (1→4) và lưu bản phối mới.
     * INPUT : VisualStyleMixRequestDto $request.
     * OUTPUT: VisualStyleMixResultDto.
     * SIDE EFFECT: Ghi 1 phiên bản `brief_version` mới vào `visual_style_mixes` khi `persist = true`.
     */
    public function resolve(VisualStyleMixRequestDto $request): VisualStyleMixResultDto
    {
        $previousMix = Schema::hasTable('visual_style_mixes')
            ? VisualStyleMix::query()->forCase($request->caseId)->first()
            : null;

        if ($previousMix !== null && $this->guard->isMinorDetailEdit($request->briefText, $request->overrides)) {
            return $this->resolvePreservedMinorEdit($request, $previousMix);
        }

        // Lớp 4: Nạp Style đã phát hành
        $targetStyleId = ($previousMix !== null && $previousMix->isLocked() && $request->styleId === null)
            ? $previousMix->style_id
            : ($request->styleId ?? $previousMix?->style_id);

        [$style, $styleVersion, $baseDna, $baseExclusions] = $this->merger->resolveBaseStyleSnapshot(
            $targetStyleId,
            $request->styleVersion ?? ($previousMix?->style_id === $targetStyleId ? $previousMix?->style_version : null),
        );

        $parsedBrief = $this->parser->parse(
            queryText: $request->briefText,
            explicitDesignType: $request->designType,
            explicitOverrides: $request->overrides,
            printProfile: $request->printProfile,
        );

        $designType = (string) ($request->designType
            ?: ($parsedBrief['inferred_design_type'] ?? null)
            ?: ($style?->design_type ?: ($previousMix?->design_type ?: 'product_photo')));

        $resolvedDna = VisualStyleDnaAdapter::toCanonicalV2($baseDna, '2.0', $designType);
        unset($resolvedDna['content_exclusions']);

        $provenance = [];
        $keptSummary = [];
        $overriddenSummary = [];
        $excludedSummary = array_map(static fn (string $ex): string => "Loại trừ nội dung mẫu cũ: {$ex}", $baseExclusions);
        $warnings = [];

        if ($style !== null) {
            $keptSummary[] = "Style nền đã phát hành: {$style->name} (v{$styleVersion})";
            foreach (VisualStyleDnaAdapter::allSections() as $sec) {
                $provenance[$sec] = "layer_4_published_style:style_{$style->id}_v{$styleVersion}";
            }
        }

        // Lớp 3: Nguồn ảnh chỉ định cho từng nhóm DNA
        $dnaSources = $request->dnaSources !== []
            ? $request->dnaSources
            : (is_array($previousMix?->dna_sources_json) ? $previousMix->dna_sources_json : []);

        [$resolvedDna, $provenance, $keptSummary, $excludedSummary, $warnings, $allowedImgRefs, $refDoNotCopy] = $this->merger->applyDesignatedDnaSources(
            resolvedDna: $resolvedDna,
            dnaSources: $dnaSources,
            provenance: $provenance,
            keptSummary: $keptSummary,
            excludedSummary: $excludedSummary,
            warnings: $warnings,
        );

        // Lớp 2: Yêu cầu mới nhất của khách theo từng trường
        $mergedBrief = array_merge(
            is_array($previousMix?->brief_json) ? $previousMix->brief_json : [],
            $this->guard->extractContactPatch($request->briefText, $request->brief),
        );
        if (! empty($parsedBrief['overrides']['brand_emphasis']) && empty($mergedBrief['brand_name'])) {
            $mergedBrief['brand_name'] = $parsedBrief['overrides']['brand_emphasis'];
        }
        if (! empty($parsedBrief['overrides']['subject_swap']) && empty($mergedBrief['subject'])) {
            $mergedBrief['subject'] = $parsedBrief['overrides']['subject_swap'];
        }

        [$resolvedDna, $provenance, $overriddenSummary, $excludedSummary] = $this->merger->applyCustomerOverrides(
            resolvedDna: $resolvedDna,
            parsedBrief: $parsedBrief,
            explicitOverrides: $request->overrides,
            provenance: $provenance,
            overriddenSummary: $overriddenSummary,
            excludedSummary: $excludedSummary,
        );

        // Lớp 1: Print Profile + Quyền + Tự cắt ống kính/camera cho 2D + Cảnh báo OCR/SĐT/xung đột
        $printProfile = $this->mergePrintProfile(
            is_array($previousMix?->print_profile_json) ? $previousMix->print_profile_json : [],
            $request->printProfile,
            $parsedBrief['dimensions_mm'] ?? null,
        );

        $enforced = $this->guard->enforcePrintProfile($resolvedDna, $designType, $printProfile);
        $resolvedDna = $enforced['dna'];
        $warnings = $this->guard->collectWarnings($resolvedDna, $mergedBrief, $request->briefText, array_merge($warnings, $enforced['warnings']), $printProfile);
        $excludedSummary = array_merge($excludedSummary, $enforced['exclusions']);
        foreach ($enforced['applied_rules'] as $rule) {
            $provenance['print_profile:' . $rule] = 'layer_1_print_policy';
        }

        $promptPayload = $this->merger->buildPromptPayload(
            style: $style,
            styleVersion: $styleVersion,
            designType: $designType,
            resolvedDna: $resolvedDna,
            brief: $mergedBrief,
            printProfile: $printProfile,
            allowedImageGenRefIds: $allowedImgRefs,
            doNotCopy: array_values(array_unique(array_merge($baseExclusions, $refDoNotCopy))),
            warnings: $warnings,
        );

        $locked = $request->lockByUser || ($previousMix !== null && $previousMix->isLocked());
        $status = $locked ? VisualStyleMixStatus::Locked : VisualStyleMixStatus::Resolved;

        [$mixId, $briefVersion] = $this->persistMix(
            $request, $previousMix, $style?->id, $styleVersion, $designType,
            $mergedBrief, $dnaSources, $request->overrides, $printProfile, $resolvedDna, $warnings, $status, $locked,
        );

        return new VisualStyleMixResultDto(
            mixId: $mixId,
            caseId: $request->caseId,
            briefVersion: $briefVersion,
            status: $status->value,
            styleId: $style?->id,
            styleName: $style?->name,
            styleVersion: $styleVersion,
            designType: $designType,
            lockedByUser: $locked,
            preservedPreviousLayout: false,
            brief: $mergedBrief,
            dnaSources: $dnaSources,
            printProfile: $printProfile,
            resolvedDna: $resolvedDna,
            keptSummary: array_values(array_unique($keptSummary)),
            overriddenSummary: array_values(array_unique($overriddenSummary)),
            excludedSummary: array_values(array_unique($excludedSummary)),
            warnings: $warnings,
            promptPayload: $promptPayload,
            provenance: $provenance,
        );
    }

    /**
     * CHỨC NĂNG: Trả toàn bộ lịch sử phiên bản bản phối DNA thuộc 1 `case_id` (mới nhất trước).
     * INPUT : string $caseId. OUTPUT: EloquentCollection<int, VisualStyleMix>. SIDE EFFECT: không.
     *
     * @return EloquentCollection<int, VisualStyleMix>
     */
    public function listByCase(string $caseId): EloquentCollection
    {
        return VisualStyleMix::query()
            ->with('style:id,name,design_type,active_version_number')
            ->forCase($caseId)
            ->get();
    }

    /**
     * CHỨC NĂNG: Khóa cố định 1 bản phối DNA đã chốt để các lượt sửa nhỏ sau giữ nguyên Style & bố cục.
     * INPUT : int $mixId, ?int $userId. OUTPUT: VisualStyleMix. SIDE EFFECT: cập nhật DB.
     */
    public function lockMix(int $mixId, ?int $userId = null): VisualStyleMix
    {
        /** @var VisualStyleMix $mix */
        $mix = VisualStyleMix::query()->findOrFail($mixId);
        $mix->forceFill([
            'status'         => VisualStyleMixStatus::Locked->value,
            'locked_by_user' => true,
            'locked_by'      => $userId,
            'locked_at'      => now(),
        ])->save();

        return $mix->refresh();
    }

    /** Giữ nguyên 100% Style, phiên bản & DNA thị giác từ bản phối trước; chỉ vá chi tiết nhỏ (vd SĐT). */
    private function resolvePreservedMinorEdit(VisualStyleMixRequestDto $request, VisualStyleMix $previousMix): VisualStyleMixResultDto
    {
        $style = $previousMix->style_id ? VisualStyle::query()->find($previousMix->style_id) : null;
        $designType = (string) ($previousMix->design_type ?: ($style?->design_type ?: 'product_photo'));
        $resolvedDna = is_array($previousMix->resolved_dna_json) ? $previousMix->resolved_dna_json : [];
        $dnaSources = is_array($previousMix->dna_sources_json) ? $previousMix->dna_sources_json : [];
        $printProfile = $this->mergePrintProfile(is_array($previousMix->print_profile_json) ? $previousMix->print_profile_json : [], $request->printProfile, null);
        $mergedBrief = array_merge(is_array($previousMix->brief_json) ? $previousMix->brief_json : [], $this->guard->extractContactPatch($request->briefText, $request->brief));
        $warnings = $this->guard->collectWarnings($resolvedDna, $mergedBrief, $request->briefText, [], $printProfile);
        $locked = $request->lockByUser || $previousMix->isLocked();
        $status = $locked ? VisualStyleMixStatus::Locked : VisualStyleMixStatus::Resolved;

        $provenance = ['brief_detail_patch' => 'layer_2_customer_override'];
        foreach (VisualStyleDnaAdapter::allSections() as $sec) {
            $provenance[$sec] = "preserved_from_mix_v{$previousMix->brief_version}";
        }

        $promptPayload = $this->merger->buildPromptPayload($style, $previousMix->style_version, $designType, $resolvedDna, $mergedBrief, $printProfile, [], [], $warnings);
        $promptPayload['preserve_layout_from_brief_version'] = $previousMix->brief_version;

        [$mixId, $briefVersion] = $this->persistMix(
            $request, $previousMix, $previousMix->style_id, $previousMix->style_version, $designType,
            $mergedBrief, $dnaSources, is_array($previousMix->overrides_json) ? $previousMix->overrides_json : [],
            $printProfile, $resolvedDna, $warnings, $status, $locked,
        );

        return new VisualStyleMixResultDto(
            mixId: $mixId,
            caseId: $request->caseId,
            briefVersion: $briefVersion,
            status: $status->value,
            styleId: $previousMix->style_id,
            styleName: $style?->name,
            styleVersion: $previousMix->style_version,
            designType: $designType,
            lockedByUser: $locked,
            preservedPreviousLayout: true,
            brief: $mergedBrief,
            dnaSources: $dnaSources,
            printProfile: $printProfile,
            resolvedDna: $resolvedDna,
            keptSummary: ["Giữ nguyên 100% Style & bố cục từ bản phối v{$previousMix->brief_version}"],
            overriddenSummary: ['Cập nhật chi tiết nội dung/liên hệ: ' . trim((string) ($request->briefText ?: ($mergedBrief['phone'] ?? 'brief')))],
            excludedSummary: [],
            warnings: $warnings,
            promptPayload: $promptPayload,
            provenance: $provenance,
        );
    }

    /** @return array{0: ?int, 1: int} */
    private function persistMix(
        VisualStyleMixRequestDto $request,
        ?VisualStyleMix $previousMix,
        ?int $styleId,
        ?int $styleVersion,
        string $designType,
        array $brief,
        array $dnaSources,
        array $overrides,
        array $printProfile,
        array $resolvedDna,
        array $warnings,
        VisualStyleMixStatus $status,
        bool $locked,
    ): array {
        $nextVersion = $previousMix ? ($previousMix->brief_version + 1) : 1;
        if (! $request->persist || ! Schema::hasTable('visual_style_mixes')) {
            return [null, $nextVersion];
        }

        /** @var VisualStyleMix $saved */
        $saved = DB::transaction(static function () use (
            $request, $nextVersion, $styleId, $styleVersion, $designType, $brief,
            $dnaSources, $overrides, $printProfile, $resolvedDna, $warnings, $status, $locked,
        ): VisualStyleMix {
            VisualStyleMix::query()
                ->where('case_id', $request->caseId)
                ->whereIn('status', [VisualStyleMixStatus::Draft->value, VisualStyleMixStatus::Resolved->value, VisualStyleMixStatus::Locked->value])
                ->update(['status' => VisualStyleMixStatus::Superseded->value]);

            return VisualStyleMix::query()->create([
                'case_id'            => $request->caseId,
                'brief_version'      => $nextVersion,
                'style_id'           => $styleId,
                'style_version'      => $styleVersion,
                'design_type'        => $designType,
                'brief_json'         => $brief,
                'dna_sources_json'   => $dnaSources,
                'overrides_json'     => $overrides,
                'print_profile_json' => $printProfile,
                'resolved_dna_json'  => $resolvedDna,
                'warnings_json'      => $warnings,
                'status'             => $status->value,
                'locked_by_user'     => $locked,
                'locked_by'          => $locked ? $request->userId : null,
                'locked_at'          => $locked ? now() : null,
                'created_by'         => $request->userId,
            ]);
        });

        return [(int) $saved->id, $nextVersion];
    }

    /** @return array<string, mixed> */
    private function mergePrintProfile(array $prev, array $incoming, ?array $parsedDims): array
    {
        $merged = array_merge($prev, $incoming);
        if ($parsedDims !== null && ! isset($merged['width_mm'], $merged['height_mm'])) {
            $merged['width_mm'] = $parsedDims['width_mm'];
            $merged['height_mm'] = $parsedDims['height_mm'];
        }

        return $merged;
    }
}
