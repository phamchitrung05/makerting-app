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
 * - __construct(): nhận các dịch vụ phối.
 * - mergePrintProfile(): hợp nhất thông số in.
 * - resolve(): tổng hợp bản phối 3 lớp, lưu lịch sử `(case_id, brief_version)` & trả DTO.
 * - listByCase(): lấy toàn bộ lịch sử phiên bản bản phối thuộc 1 `case_id`.
 * - adoptLockedMix(): ghi & khóa nguyên công thức của 1 phương án đã chốt vào `case_id` gốc.
 * - lockMix(): khóa cố định 1 bản phối do nhân viên/người dùng chốt.
 * - resolvePreservedMinorEdit(): giữ nguyên Style/bố cục khi khách chỉ sửa SĐT/chi tiết nhỏ.
 * - persistMix(): ghi phiên bản mới trong transaction & chuyển bản cũ sang `superseded`.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Yêu cầu phối và lịch sử.
 * - OUTPUT: Bản phối đã kiểm tra và lưu theo yêu cầu.
 * =====================================================================
 */
class VisualStyleMixResolverService
{
    /** CHỨC NĂNG: Khởi tạo. INPUT: Parser, guard và merger. OUTPUT: Dịch vụ phối. */
    public function __construct(
        private readonly VisualBriefSignalParser $parser,
        private readonly VisualStyleMixGuard $guard,
        private readonly VisualStyleMixLayerMerger $merger,
    ) {}

    /**
     * CHỨC NĂNG: Ghép DNA với bảng đã chọn nhấn, giữ nền vật liệu, lọc họa tiết cấm rồi dựng prompt và lưu bản phối mới.
     * INPUT : VisualStyleMixRequestDto $request.
     * OUTPUT: VisualStyleMixResultDto.
     * SIDE EFFECT: Ghi 1 phiên bản `brief_version` mới vào `visual_style_mixes` khi `persist = true`.
     * Khi `ignorePreviousMix = true`: không kế thừa bản phối cũ và không chuyển bản cũ sang `superseded`.
     */
    public function resolve(VisualStyleMixRequestDto $request): VisualStyleMixResultDto
    {
        $previousMix = ! $request->ignorePreviousMix && Schema::hasTable('visual_style_mixes')
            ? VisualStyleMix::query()->forCase($request->caseId)->first()
            : null;

        $parsedBrief = $this->parser->parse(
            queryText: $request->briefText,
            explicitDesignType: $request->designType,
            explicitOverrides: $request->overrides,
            printProfile: $request->printProfile,
        );

        $removeCharacter = ! empty($parsedBrief['overrides']['remove_character']);
        if ($previousMix !== null && ! $removeCharacter
            && $this->guard->isMinorDetailEdit($request->briefText, $request->overrides, $parsedBrief['color_intent'])) {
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
        $previousSources = is_array($previousMix?->dna_sources_json) ? $previousMix->dna_sources_json : [];
        $dnaSources = $request->dnaSources !== [] ? $request->dnaSources : $previousSources;

        // Bản đã khóa và khách không đổi Style/nguồn ảnh: dựa trên đúng DNA đã chốt (gồm cả phần ghép chéo),
        // không dựng lại từ Style gốc. Vẫn chạy Lớp 3 để kiểm tra lại quyền ảnh.
        $lockedDna = $previousMix !== null
            && $previousMix->isLocked()
            && $previousMix->style_id === $targetStyleId
            && $dnaSources == $previousSources
            && $designType === $previousMix->design_type
            && is_array($previousMix->resolved_dna_json)
                ? $previousMix->resolved_dna_json
                : [];

        $overrides = $request->overrides;
        [$resolvedDna, $provenance, $keptSummary, $excludedSummary, $warnings, $allowedImgRefs, $refDoNotCopy,
            $colorSourceRoles, $parsedBrief['color_intent']] = $this->merger->applySourcesWithMaterial(
            $resolvedDna, $dnaSources, $provenance, $keptSummary, $excludedSummary, $warnings,
            colorIntent: $parsedBrief['color_intent'],
            overrides: $overrides,
        );

        if ($lockedDna !== []) {
            // Nhóm lấy từ ảnh đã bị thu hồi quyền thì dùng lại DNA của Style nền thay vì bản đã chốt.
            $resolvedDna = $this->merger->revertRevokedSections($lockedDna, $resolvedDna, $dnaSources, $colorSourceRoles);
            $keptSummary[] = "Giữ phong cách đã chốt ở bản phối v{$previousMix->brief_version}";
            foreach (VisualStyleDnaAdapter::allSections() as $sec) {
                $provenance[$sec] = "locked_mix_v{$previousMix->brief_version}";
            }
        } elseif (isset($dnaSources['illustration'])) {
            [$resolvedDna, $provenance, $keptSummary] = (new VisualStyleMixLegacyIllustration())->apply(
                $dnaSources['illustration'], $resolvedDna, $provenance, $keptSummary,
            );
        }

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

        // Khách có thể ghi đè cả danh sách, giữ riêng lệnh cấm của Style và nguồn ảnh.
        $priorExclusions = array_merge(
            (array) ($baseDna['decoration']['excluded_motifs'] ?? []),
            (array) ($resolvedDna['decoration']['excluded_motifs'] ?? []),
        );
        [$resolvedDna, $provenance, $overriddenSummary, $excludedSummary, $missingColors] = $this->merger->applyCustomerOverrides(
            resolvedDna: $resolvedDna,
            parsedBrief: $parsedBrief,
            explicitOverrides: $overrides,
            provenance: $provenance,
            overriddenSummary: $overriddenSummary,
            sourceRoles: $colorSourceRoles,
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
        $warnings = array_merge($warnings, $this->guard->colorWarnings(
            (array) ($resolvedDna['color_mood'] ?? []), $printProfile, $parsedBrief['color_intent']['questions'], $missingColors,
        ));
        $warnings = $this->guard->collectWarnings($resolvedDna, $mergedBrief, $request->briefText, array_merge($warnings, $enforced['warnings']), $printProfile);
        $excludedSummary = array_merge($excludedSummary, $enforced['exclusions']);
        foreach ($enforced['applied_rules'] as $rule) {
            $provenance['print_profile:' . $rule] = 'layer_1_print_policy';
        }

        if ($lockedDna === [] || $removeCharacter || ! empty($request->overrides['decoration']['excluded_motifs'])) {
            [$resolvedDna, $excludedSummary] = (new VisualStyleMixMotifFilter())->apply(
                $resolvedDna, $priorExclusions, $removeCharacter, $excludedSummary,
            );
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
     * CHỨC NĂNG: Ghi & khóa nguyên công thức của phương án khách đã chốt thành phiên bản mới của `case_id` gốc.
     * Không phối lại, nên kết quả đúng với mẫu khách đã xem dù Style gốc vừa được sửa.
     * INPUT : string $caseId, VisualStyleMix $source, array $resolvedDna, array $dnaSources (đã ghép chéo nếu có), ?int $userId.
     * OUTPUT: VisualStyleMix đã khóa. SIDE EFFECT: ghi bản mới, chuyển bản cũ của `case_id` sang `superseded`.
     *
     * @param  array<string, mixed>  $resolvedDna
     * @param  array<string, mixed>  $dnaSources
     */
    public function adoptLockedMix(string $caseId, VisualStyleMix $source, array $resolvedDna, array $dnaSources, ?int $userId = null): VisualStyleMix
    {
        return DB::transaction(static function () use ($caseId, $source, $resolvedDna, $dnaSources, $userId): VisualStyleMix {
            $previous = VisualStyleMix::query()->forCase($caseId)->lockForUpdate()->first();
            VisualStyleMix::query()
                ->where('case_id', $caseId)
                ->whereIn('status', [VisualStyleMixStatus::Draft->value, VisualStyleMixStatus::Resolved->value, VisualStyleMixStatus::Locked->value])
                ->update(['status' => VisualStyleMixStatus::Superseded->value]);

            return VisualStyleMix::query()->create([
                'case_id'            => $caseId,
                'brief_version'      => (int) ($previous?->brief_version ?? 0) + 1,
                'style_id'           => $source->style_id,
                'style_version'      => $source->style_version,
                'design_type'        => $source->design_type,
                'brief_json'         => array_merge((array) ($previous?->brief_json ?? []), (array) ($source->brief_json ?? [])),
                'dna_sources_json'   => $dnaSources,
                'overrides_json'     => $source->overrides_json ?? [],
                'print_profile_json' => array_merge((array) ($previous?->print_profile_json ?? []), (array) ($source->print_profile_json ?? [])),
                'resolved_dna_json'  => $resolvedDna,
                'warnings_json'      => $source->warnings_json ?? [],
                'status'             => VisualStyleMixStatus::Locked->value,
                'locked_by_user'     => true,
                'locked_by'          => $userId,
                'locked_at'          => now(),
                'created_by'         => $userId,
            ]);
        });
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

    /**
     * CHỨC NĂNG: Vá chi tiết nhỏ, áp giới hạn mực nếu đổi cấu hình.
     * INPUT : Yêu cầu và bản trước. OUTPUT: Kết quả phối. SIDE EFFECT: Lưu phiên bản nếu được yêu cầu.
     */
    private function resolvePreservedMinorEdit(VisualStyleMixRequestDto $request, VisualStyleMix $previousMix): VisualStyleMixResultDto
    {
        $style = $previousMix->style_id ? VisualStyle::query()->find($previousMix->style_id) : null;
        $designType = (string) ($previousMix->design_type ?: ($style?->design_type ?: 'product_photo'));
        $resolvedDna = is_array($previousMix->resolved_dna_json) ? $previousMix->resolved_dna_json : [];
        $dnaSources = is_array($previousMix->dna_sources_json) ? $previousMix->dna_sources_json : [];
        $printProfile = $this->mergePrintProfile(is_array($previousMix->print_profile_json) ? $previousMix->print_profile_json : [], $request->printProfile, null);
        $mergedBrief = array_merge(is_array($previousMix->brief_json) ? $previousMix->brief_json : [], $this->guard->extractContactPatch($request->briefText, $request->brief));
        $warnings = [];
        if (isset($request->printProfile['max_colors'])) {
            $enforced = $this->guard->enforcePrintProfile($resolvedDna, $designType, $printProfile);
            $resolvedDna = $enforced['dna'];
            $warnings = $enforced['warnings'];
        }
        $warnings = array_merge($warnings, $this->guard->colorWarnings((array) ($resolvedDna['color_mood'] ?? []), $printProfile));
        $warnings = $this->guard->collectWarnings($resolvedDna, $mergedBrief, $request->briefText, $warnings, $printProfile);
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
            $mergedBrief, $dnaSources, array_replace((array) $previousMix->overrides_json, $request->overrides),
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

    /**
     * CHỨC NĂNG: Ghi phiên bản bản phối mới; chuyển bản cũ sang `superseded` trừ khi `ignorePreviousMix = true`.
     * INPUT : yêu cầu gốc, bản phối trước (nếu có) và dữ liệu đã hợp nhất. OUTPUT: [mixId, briefVersion].
     * SIDE EFFECT: Ghi `visual_style_mixes` trong transaction khi `persist = true`.
     *
     * @return array{0: ?int, 1: int}
     */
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
        if ($request->ignorePreviousMix) {
            // Bản cũ không được nạp, nhưng (case_id, brief_version) là duy nhất nên vẫn phải nối tiếp số phiên bản.
            $nextVersion = (int) VisualStyleMix::query()->where('case_id', $request->caseId)->max('brief_version') + 1;
        }

        /** @var VisualStyleMix $saved */
        $saved = DB::transaction(static function () use (
            $request, $nextVersion, $styleId, $styleVersion, $designType, $brief,
            $dnaSources, $overrides, $printProfile, $resolvedDna, $warnings, $status, $locked,
        ): VisualStyleMix {
            if (! $request->ignorePreviousMix) {
                VisualStyleMix::query()
                    ->where('case_id', $request->caseId)
                    ->whereIn('status', [VisualStyleMixStatus::Draft->value, VisualStyleMixStatus::Resolved->value, VisualStyleMixStatus::Locked->value])
                    ->update(['status' => VisualStyleMixStatus::Superseded->value]);
            }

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

    /** CHỨC NĂNG: Hợp nhất hồ sơ in. INPUT: Cấu hình cũ, mới và kích thước. OUTPUT: Cấu hình cuối. */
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
