<?php

namespace Modules\VisualStyle\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến (`readonly class`) đóng gói kết quả phối
 * trộn DNA 3 lớp trả ra từ `VisualStyleMixResolverService`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): đóng gói bản phối đã chuẩn hóa, bảng tóm tắt Giữ lại /
 *   Ghi đè / Loại trừ, danh sách cảnh báo kỹ thuật & OCR tiếng Việt và
 *   payload prompt gọn sạch cho Agent Thiết kế.
 * - toArray(): xuất mảng JSON khóa snake_case ổn định cho API & Tool.
 * =====================================================================
 */
readonly class VisualStyleMixResultDto
{
    /**
     * CHỨC NĂNG: Khởi tạo DTO kết quả phối trộn DNA 3 lớp.
     *
     * @param  array<string, mixed>  $brief
     * @param  array<string, mixed>  $dnaSources
     * @param  array<string, mixed>  $printProfile
     * @param  array<string, mixed>  $resolvedDna
     * @param  list<string>  $keptSummary
     * @param  list<string>  $overriddenSummary
     * @param  list<string>  $excludedSummary
     * @param  list<array<string, mixed>>  $warnings
     * @param  array<string, mixed>  $promptPayload
     * @param  array<string, string>  $provenance
     */
    public function __construct(
        public ?int $mixId,
        public string $caseId,
        public int $briefVersion,
        public string $status,
        public ?int $styleId,
        public ?string $styleName,
        public ?int $styleVersion,
        public string $designType,
        public bool $lockedByUser,
        public bool $preservedPreviousLayout,
        public array $brief,
        public array $dnaSources,
        public array $printProfile,
        public array $resolvedDna,
        public array $keptSummary,
        public array $overriddenSummary,
        public array $excludedSummary,
        public array $warnings,
        public array $promptPayload,
        public array $provenance,
    ) {}

    /**
     * CHỨC NĂNG: Xuất mảng JSON chuẩn hóa dùng chung cho Playground API & `visual_style.resolve_mix`.
     * INPUT : không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'mix_id'                    => $this->mixId,
            'case_id'                   => $this->caseId,
            'brief_version'             => $this->briefVersion,
            'status'                    => $this->status,
            'style_id'                  => $this->styleId,
            'style_name'                => $this->styleName,
            'style_version'             => $this->styleVersion,
            'design_type'               => $this->designType,
            'locked_by_user'            => $this->lockedByUser,
            'preserved_previous_layout' => $this->preservedPreviousLayout,
            'brief'                     => $this->brief,
            'dna_sources'               => $this->dnaSources,
            'print_profile'             => $this->printProfile,
            'resolved_dna'              => $this->resolvedDna,
            'kept_summary'              => $this->keptSummary,
            'overridden_summary'        => $this->overriddenSummary,
            'excluded_summary'          => $this->excludedSummary,
            'warnings'                  => $this->warnings,
            'prompt_payload'            => $this->promptPayload,
            'provenance'                => $this->provenance,
        ];
    }
}
