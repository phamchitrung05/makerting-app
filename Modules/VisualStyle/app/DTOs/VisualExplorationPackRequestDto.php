<?php

namespace Modules\VisualStyle\DTOs;

use Modules\VisualStyle\Enums\VisualExplorationStrategy;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến (`readonly class`) đóng gói dữ liệu đầu
 * vào để lập bộ công thức nhiều phương án (`VisualExplorationPackService`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): khởi tạo thông số case, brief, loại ấn phẩm, chiến lược
 *   số phương án, ghi đè, hồ sơ in, bảng màu chỉ định và tỷ lệ ảnh.
 * - fromArray(): chuẩn hóa mảng đầu vào khóa snake_case sang DTO bất biến.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Dữ liệu lập phương án → yêu cầu đã chuẩn hóa, gồm ID bảng màu tùy chọn.
 * =====================================================================
 */
readonly class VisualExplorationPackRequestDto
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo DTO yêu cầu lập bộ công thức nhiều phương án.
     * =====================================================================
     * INPUT : caseId, briefText, designType, customerId, conversationId,
     *         strategy, variantCount, brief, overrides, printProfile,
     *         aspectRatio, imageModelId, userId, colorPaletteReferenceId.
     * OUTPUT: Instance bất biến `VisualExplorationPackRequestDto`.
     * SIDE EFFECT: không.
     * =====================================================================
     *
     * @param  array<string, mixed>  $brief
     * @param  array<string, mixed>  $overrides
     * @param  array<string, mixed>  $printProfile
     */
    public function __construct(
        public string $caseId,
        public string $briefText,
        public ?string $designType = null,
        public ?int $customerId = null,
        public ?int $conversationId = null,
        public VisualExplorationStrategy $strategy = VisualExplorationStrategy::Balanced4,
        public ?int $variantCount = null,
        public array $brief = [],
        public array $overrides = [],
        public array $printProfile = [],
        public ?string $aspectRatio = null,
        public ?int $imageModelId = null,
        public ?int $userId = null,
        public ?int $colorPaletteReferenceId = null,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo DTO từ mảng khóa snake_case (API / AI Tool / Playground);
     *            trim chuỗi và quy đổi chiến lược không hợp lệ về `Balanced4`.
     * =====================================================================
     * INPUT : array<string, mixed> $input, ?int $userId.
     * OUTPUT: VisualExplorationPackRequestDto.
     * SIDE EFFECT: không.
     * =====================================================================
     *
     * @param  array<string, mixed>  $input
     */
    public static function fromArray(array $input, ?int $userId = null): self
    {
        $caseId = isset($input['case_id']) && is_scalar($input['case_id'])
            ? trim((string) $input['case_id'])
            : '';

        $briefText = isset($input['brief_text']) && is_scalar($input['brief_text'])
            ? trim((string) $input['brief_text'])
            : '';

        $designType = isset($input['design_type']) && is_scalar($input['design_type'])
            ? trim((string) $input['design_type'])
            : '';

        $rawStrategy = $input['strategy'] ?? null;
        if ($rawStrategy instanceof VisualExplorationStrategy) {
            $strategy = $rawStrategy;
        } elseif (is_string($rawStrategy)) {
            $strategy = VisualExplorationStrategy::tryFrom(trim($rawStrategy))
                ?? VisualExplorationStrategy::Balanced4;
        } else {
            $strategy = VisualExplorationStrategy::Balanced4;
        }

        $rawAspectRatio = isset($input['aspect_ratio']) && is_scalar($input['aspect_ratio'])
            ? trim((string) $input['aspect_ratio'])
            : '';

        $resolvedUserId = $userId ?? (
            isset($input['user_id']) && is_numeric($input['user_id'])
                ? (int) $input['user_id']
                : null
        );

        return new self(
            caseId: $caseId,
            briefText: $briefText,
            designType: $designType !== '' ? $designType : null,
            customerId: isset($input['customer_id']) && is_numeric($input['customer_id']) ? (int) $input['customer_id'] : null,
            conversationId: isset($input['conversation_id']) && is_numeric($input['conversation_id']) ? (int) $input['conversation_id'] : null,
            strategy: $strategy,
            variantCount: isset($input['variant_count']) && is_numeric($input['variant_count']) ? (int) $input['variant_count'] : null,
            brief: is_array($input['brief'] ?? null) ? $input['brief'] : [],
            overrides: is_array($input['overrides'] ?? null) ? $input['overrides'] : [],
            printProfile: is_array($input['print_profile'] ?? null) ? $input['print_profile'] : [],
            aspectRatio: $rawAspectRatio !== '' ? $rawAspectRatio : null,
            imageModelId: isset($input['image_model_id']) && is_numeric($input['image_model_id']) ? (int) $input['image_model_id'] : null,
            userId: $resolvedUserId,
            colorPaletteReferenceId: isset($input['color_palette_reference_id']) ? (int) $input['color_palette_reference_id'] : null,
        );
    }
}
