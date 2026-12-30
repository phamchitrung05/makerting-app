<?php

namespace Modules\VisualStyle\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến (`readonly class`) đóng gói dữ liệu đầu
 * vào cho dịch vụ phối trộn DNA 3 lớp `VisualStyleMixResolverService`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): khởi tạo thông số case, style nền, nguồn DNA từng nhóm,
 *   ghi đè mới nhất của khách và hồ sơ kỹ thuật in (`print_profile`).
 * - fromArray(): hydrate DTO từ mảng khóa snake_case (API / Tool / Playground).
 * =====================================================================
 */
readonly class VisualStyleMixRequestDto
{
    /**
     * CHỨC NĂNG: Khởi tạo yêu cầu tổng hợp bản phối DNA 3 lớp.
     * INPUT : caseId, styleId, styleVersion, designType, briefText, brief,
     *         dnaSources, overrides, printProfile, lockByUser, persist, userId,
     *         ignorePreviousMix (chỉ dùng nội bộ khi lập nhiều phương án: phối độc lập,
     *         không kế thừa và không thay thế bản phối cũ; cố ý không nhận từ `fromArray()`).
     * OUTPUT: Instance bất biến `VisualStyleMixRequestDto`. SIDE EFFECT: không.
     *
     * @param  array<string, mixed>  $brief
     * @param  array<string, mixed>  $dnaSources
     * @param  array<string, mixed>  $overrides
     * @param  array<string, mixed>  $printProfile
     */
    public function __construct(
        public string $caseId,
        public ?int $styleId = null,
        public ?int $styleVersion = null,
        public ?string $designType = null,
        public ?string $briefText = null,
        public array $brief = [],
        public array $dnaSources = [],
        public array $overrides = [],
        public array $printProfile = [],
        public bool $lockByUser = false,
        public bool $persist = true,
        public ?int $userId = null,
        public bool $ignorePreviousMix = false,
    ) {}

    /**
     * CHỨC NĂNG: Tạo DTO chuẩn hóa từ mảng đầu vào snake_case dùng cho API & Tool.
     * INPUT : array<string, mixed> $input, ?int $userId.
     * OUTPUT: VisualStyleMixRequestDto. SIDE EFFECT: không.
     *
     * @param  array<string, mixed>  $input
     */
    public static function fromArray(array $input, ?int $userId = null): self
    {
        $caseId = trim((string) ($input['case_id'] ?? ''));
        if ($caseId === '') {
            $caseId = 'playground-' . date('YmdHis');
        }

        return new self(
            caseId: $caseId,
            styleId: isset($input['style_id']) && is_numeric($input['style_id']) ? (int) $input['style_id'] : null,
            styleVersion: isset($input['style_version']) && is_numeric($input['style_version']) ? (int) $input['style_version'] : null,
            designType: isset($input['design_type']) && trim((string) $input['design_type']) !== '' ? trim((string) $input['design_type']) : null,
            briefText: isset($input['brief_text']) && trim((string) $input['brief_text']) !== ''
                ? trim((string) $input['brief_text'])
                : (isset($input['query_text']) && trim((string) $input['query_text']) !== '' ? trim((string) $input['query_text']) : null),
            brief: is_array($input['brief'] ?? null) ? $input['brief'] : [],
            dnaSources: is_array($input['dna_sources'] ?? null) ? $input['dna_sources'] : [],
            overrides: is_array($input['overrides'] ?? null) ? $input['overrides'] : [],
            printProfile: is_array($input['print_profile'] ?? null) ? $input['print_profile'] : [],
            lockByUser: (bool) ($input['lock_by_user'] ?? false),
            persist: array_key_exists('persist', $input) ? (bool) $input['persist'] : true,
            userId: $userId,
        );
    }
}
