<?php

namespace Modules\VisualStyle\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến (`readonly class`) đóng gói dữ liệu đầu
 * vào cho bộ tìm kiếm & xếp hạng 3 kiểu `VisualStyleMatchService`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): khởi tạo thông số truy vấn (brief, ảnh tham khảo, loại thiết kế, ràng buộc).
 * - fromArray(): tạo DTO chuẩn hóa từ mảng đầu vào (Controller / AI Tool / Playground).
 * =====================================================================
 */
readonly class VisualStyleMatchRequestDto
{
    /**
     * CHỨC NĂNG: Khởi tạo DTO yêu cầu tìm kiếm Style 3 kiểu (`text` / `image` / `hybrid`).
     * INPUT : caseId, queryText, queryReferenceId, designType, explicitOverrides, printProfile, topK, persist, userId.
     * OUTPUT: Instance bất biến `VisualStyleMatchRequestDto`. SIDE EFFECT: không.
     *
     * @param  array<string, mixed>  $explicitOverrides
     * @param  array<string, mixed>  $printProfile
     */
    public function __construct(
        public ?string $caseId = null,
        public ?string $queryText = null,
        public ?int $queryReferenceId = null,
        public ?string $designType = null,
        public array $explicitOverrides = [],
        public array $printProfile = [],
        public int $topK = 3,
        public bool $persist = true,
        public ?int $userId = null,
    ) {}

    /**
     * CHỨC NĂNG: Hydrate DTO từ mảng khóa snake_case (dùng chung cho API & AI Tool).
     * INPUT : array<string, mixed> $input, ?int $userId. OUTPUT: VisualStyleMatchRequestDto. SIDE EFFECT: không.
     *
     * @param  array<string, mixed>  $input
     */
    public static function fromArray(array $input, ?int $userId = null): self
    {
        $topK = isset($input['top_k']) && is_numeric($input['top_k'])
            ? max(1, min(3, (int) $input['top_k']))
            : 3;

        return new self(
            caseId: isset($input['case_id']) && trim((string) $input['case_id']) !== '' ? trim((string) $input['case_id']) : null,
            queryText: isset($input['query_text']) && trim((string) $input['query_text']) !== ''
                ? trim((string) $input['query_text'])
                : (isset($input['brief_text']) && trim((string) $input['brief_text']) !== '' ? trim((string) $input['brief_text']) : null),
            queryReferenceId: isset($input['query_reference_id']) && is_numeric($input['query_reference_id'])
                ? (int) $input['query_reference_id']
                : null,
            designType: isset($input['design_type']) && trim((string) $input['design_type']) !== '' ? trim((string) $input['design_type']) : null,
            explicitOverrides: is_array($input['overrides'] ?? null) ? $input['overrides'] : [],
            printProfile: is_array($input['print_profile'] ?? null) ? $input['print_profile'] : [],
            topK: $topK,
            persist: array_key_exists('persist', $input) ? (bool) $input['persist'] : true,
            userId: $userId,
        );
    }
}
