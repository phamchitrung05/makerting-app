<?php

namespace Modules\Core\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng Tầng 0 (`Core`) cho bộ khớp mờ tên/SĐT khách
 * hàng tiếng Việt (`CustomerFuzzyMatcherContract`).
 * =====================================================================
 *
 * Cho phép các module tầng trên (`Order`, `OmniInbox`, `AiAgentStudio`)
 * tra cứu khách hàng tương tự (viết liền không dấu, sai chính tả nhẹ,
 * đổi thứ tự từ, khớp SĐT) và chặn tạo khách hàng trùng mà không phụ
 * thuộc trực tiếp vào `Modules\Customer\Services\*`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - findBestMatches(): tìm Top N khách hàng khớp mờ nhất theo từ khóa/SĐT.
 * - findPossibleDuplicates(): phát hiện khách cũ có nguy cơ bị tạo trùng.
 * =====================================================================
 */
interface CustomerFuzzyMatcherContract
{
    /**
     * Tìm Top N khách hàng khớp mờ tốt nhất theo từ khóa tên/thương hiệu/SĐT.
     *
     * @return list<array{
     *   customer_id: int,
     *   name: string,
     *   brand_name: ?string,
     *   phone: ?string,
     *   address: ?string,
     *   is_active: bool,
     *   score: float,
     *   score_percent: int,
     *   match_reason: string
     * }>
     */
    public function findBestMatches(
        string $keyword,
        ?string $phone = null,
        int $limit = 5,
        float $minScore = 0.55,
        ?bool $activeOnly = true,
    ): array;

    /**
     * Phát hiện danh sách khách hàng CRM có khả năng trùng với tên/SĐT sắp tạo mới.
     *
     * @return list<array{
     *   customer_id: int,
     *   name: string,
     *   brand_name: ?string,
     *   phone: ?string,
     *   address: ?string,
     *   is_active: bool,
     *   score: float,
     *   score_percent: int,
     *   match_reason: string
     * }>
     */
    public function findPossibleDuplicates(
        ?string $name,
        ?string $phone = null,
        int $limit = 5,
        float $minScore = 0.75,
    ): array;
}
