<?php

namespace Modules\Core\Contracts;

use Modules\Core\DTOs\QueryEntityRequestDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng khai báo 1 thực thể dữ liệu chỉ đọc cho AI Agent
 * thông qua Universal Data Query Tool (`studio.query_data`).
 * =====================================================================
 *
 * Đặt tại `Modules/Core` (Tầng 0) để giữ chiều phụ thuộc 1 chiều:
 * Các module nghiệp vụ Tầng 3–4 (`Product`, `Order`, `Customer`, `Media`...)
 * chỉ cần implement interface này và đăng ký qua `QueryableEntityRegistryContract`
 * khi `boot()` mà không cần phụ thuộc lẫn nhau.
 *
 * AN TOÀN BẮT BUỘC:
 * - Chỉ các field nằm trong `allowedFields()` và quan hệ trong `allowedIncludes()`
 *   mới được phép trả ra cho LLM; không bao giờ đưa cột nhạy cảm (password, token,
 *   internal_note...) vào `allowedFields()`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - entity() / module() / label() / description() / requiredPermission(): metadata & phân quyền entity.
 * - allowedFields() / defaultFields(): khai báo whitelist trường đọc được và bộ trường mặc định.
 * - allowedFilters() / allowedIncludes() / allowedSorts(): khai báo bộ lọc, quan hệ và cột sắp xếp hợp lệ.
 * - executeQuery(QueryEntityRequestDto $request): thực thi truy vấn và trả mảng bản ghi thuần.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `QueryEntityRequestDto` đã được lọc whitelist bởi `StudioDataQueryExecutor`.
 * - OUTPUT: Metadata schema entity và danh sách dòng dữ liệu `list<array<string, mixed>>`.
 * =====================================================================
 */
interface QueryableEntityContract
{
    /** CHỨC NĂNG: Trả mã khóa entity duy nhất dạng snake_case (vd 'product', 'order'). INPUT: không. OUTPUT: string. */
    public function entity(): string;

    /** CHỨC NĂNG: Trả slug module sở hữu entity (vd 'product', 'order'). INPUT: không. OUTPUT: string. */
    public function module(): string;

    /** CHỨC NĂNG: Trả nhãn tiếng Việt hiển thị trên AiAgentStudio UI. INPUT: không. OUTPUT: string. */
    public function label(): string;

    /** CHỨC NĂNG: Trả mô tả ngắn công dụng để Agent & Admin hiểu. INPUT: không. OUTPUT: string. */
    public function description(): string;

    /** CHỨC NĂNG: Trả quyền Spatie (guard admin) bắt buộc khi đọc entity này. INPUT: không. OUTPUT: ?string. */
    public function requiredPermission(): ?string;

    /**
     * CHỨC NĂNG: Khai báo danh sách trường được phép đọc kèm mô tả ngắn gọn cho LLM.
     * INPUT: không. OUTPUT: array<string, string> Map `field_key => mô tả ngắn`.
     *
     * @return array<string, string>
     */
    public function allowedFields(): array;

    /**
     * CHỨC NĂNG: Khai báo danh sách trường mặc định trả về khi AI không truyền `fields`.
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function defaultFields(): array;

    /**
     * CHỨC NĂNG: Khai báo danh sách khóa lọc hợp lệ kèm mô tả ngắn cho LLM.
     * INPUT: không. OUTPUT: array<string, string> Map `filter_key => mô tả ngắn`.
     *
     * @return array<string, string>
     */
    public function allowedFilters(): array;

    /**
     * CHỨC NĂNG: Khai báo danh sách quan hệ có thể nạp thêm qua `includes` kèm mô tả ngắn.
     * INPUT: không. OUTPUT: array<string, string> Map `include_key => mô tả ngắn`.
     *
     * @return array<string, string>
     */
    public function allowedIncludes(): array;

    /**
     * CHỨC NĂNG: Khai báo danh sách cột cho phép sắp xếp (hỗ trợ `-col` để giảm dần).
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function allowedSorts(): array;

    /**
     * CHỨC NĂNG: Thực thi truy vấn trên model/service của module sở hữu và trả danh sách dòng dữ liệu.
     * INPUT: QueryEntityRequestDto $request. OUTPUT: list<array<string, mixed>>.
     *
     * @return list<array<string, mixed>>
     */
    public function executeQuery(QueryEntityRequestDto $request): array;
}
