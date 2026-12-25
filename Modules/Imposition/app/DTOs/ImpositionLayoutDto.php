<?php

namespace Modules\Imposition\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến (`readonly class`) đóng gói kết quả tính
 * toán bình bài từ Python Graphics Engine (`/layout/calculate`).
 * =====================================================================
 *
 * Tách biệt rõ dữ liệu hình học từ Engine khỏi lớp báo giá thương mại,
 * dùng chung cho cả `ImpositionQuoteService` và màn hình preview Canvas.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): khởi tạo thông số bình bài, kế hoạch chia tờ và danh sách tọa độ.
 * - fromEngineResponse(): hydrate DTO từ JSON response của Python `/layout/calculate`.
 * - toArray(): chuyển DTO sang mảng chuẩn hóa.
 * =====================================================================
 */
readonly class ImpositionLayoutDto
{
    /**
     * CHỨC NĂNG: Khởi tạo DTO kết quả bình bài.
     * INPUT : Chiến lược thắng, số con/tờ, kích thước hiệu dụng, kế hoạch tờ và placements.
     * OUTPUT: Instance bất biến `ImpositionLayoutDto`. SIDE EFFECT: không.
     *
     * @param  array<string, mixed>  $plan
     * @param  list<array<string, mixed>>  $placements
     */
    public function __construct(
        public string $selectedStrategy,
        public int $itemsPerSheet,
        public float $utilizationPercent,
        public float $elapsedMs,
        public float $effectiveWidthMm,
        public float $effectiveHeightMm,
        public array $plan,
        public array $placements = [],
    ) {}

    /**
     * CHỨC NĂNG: Hydrate `ImpositionLayoutDto` từ mảng JSON trả về bởi `ImpositionEngineClient::calculateLayout()`.
     * INPUT : array<string, mixed> $response, float $fallbackWidthMm, float $fallbackHeightMm.
     * OUTPUT: ImpositionLayoutDto. SIDE EFFECT: không.
     *
     * @param  array<string, mixed>  $response
     */
    public static function fromEngineResponse(
        array $response,
        float $fallbackWidthMm,
        float $fallbackHeightMm,
    ): self {
        $effective = is_array($response['effective_item_mm'] ?? null) ? $response['effective_item_mm'] : [];
        $plan = is_array($response['plan'] ?? null) ? $response['plan'] : [];
        $placements = is_array($response['placements'] ?? null) ? array_values($response['placements']) : [];

        return new self(
            selectedStrategy: (string) ($response['selected_strategy'] ?? 'none'),
            itemsPerSheet: (int) ($response['items_per_sheet'] ?? 0),
            utilizationPercent: (float) ($response['utilization_percent'] ?? 0.0),
            elapsedMs: (float) ($response['elapsed_ms'] ?? 0.0),
            effectiveWidthMm: (float) ($effective['width_mm'] ?? $fallbackWidthMm),
            effectiveHeightMm: (float) ($effective['height_mm'] ?? $fallbackHeightMm),
            plan: $plan,
            placements: $placements,
        );
    }

    /**
     * CHỨC NĂNG: Chuyển DTO bình bài sang mảng chuẩn hóa.
     * INPUT : không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'selected_strategy'   => $this->selectedStrategy,
            'items_per_sheet'     => $this->itemsPerSheet,
            'utilization_percent' => $this->utilizationPercent,
            'elapsed_ms'          => $this->elapsedMs,
            'effective_width_mm'  => $this->effectiveWidthMm,
            'effective_height_mm' => $this->effectiveHeightMm,
            'plan'                => $this->plan,
            'placements'          => $this->placements,
        ];
    }
}
