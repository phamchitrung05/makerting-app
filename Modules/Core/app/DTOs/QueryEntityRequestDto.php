<?php

namespace Modules\Core\DTOs;

use Modules\Core\Contracts\AgentExecutionContextContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO đóng gói yêu cầu truy vấn dữ liệu chuẩn hóa
 * cho Universal Data Query Tool (`studio.query_data`).
 * =====================================================================
 *
 * Được `StudioDataQueryExecutor` xây dựng sau khi đã kiểm tra quyền
 * (`allowed_query_entities` + Spatie permission) và lọc whitelist
 * `fields`, `filters`, `includes`, `sort`, `limit` trước khi chuyển
 * xuống cho `QueryableEntityContract::executeQuery()`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(...)    : khởi tạo DTO bất biến chứa tham số truy vấn sạch.
 * - isSingleLookup()    : kiểm tra yêu cầu có đang tra cứu chi tiết 1 bản ghi theo id/code không.
 * - filter(string, mixed): đọc an toàn 1 giá trị bộ lọc theo khóa.
 * - hasInclude(string)  : kiểm tra có yêu cầu nạp quan hệ đính kèm cụ thể không.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Tham số truy vấn đã qua lọc whitelist từ `StudioDataQueryExecutor`.
 * - OUTPUT: Readonly DTO bất biến truyền xuống các `QueryableEntityContract`.
 * =====================================================================
 */
readonly class QueryEntityRequestDto
{
    /**
     * CHỨC NĂNG: Khởi tạo DTO yêu cầu truy vấn dữ liệu chuẩn hóa.
     * INPUT: entity, id, code, keyword, filters, fields, includes, sort, limit, context.
     * OUTPUT: void.
     *
     * @param  array<string, mixed>  $filters
     * @param  list<string>  $fields
     * @param  list<string>  $includes
     */
    public function __construct(
        public string $entity,
        public int|string|null $id = null,
        public ?string $code = null,
        public ?string $keyword = null,
        public array $filters = [],
        public array $fields = [],
        public array $includes = [],
        public ?string $sort = null,
        public int $limit = 8,
        public ?AgentExecutionContextContract $context = null,
    ) {}

    /**
     * CHỨC NĂNG: Kiểm tra xem yêu cầu có đang truy vấn chi tiết 1 bản ghi cụ thể không.
     * INPUT: không. OUTPUT: bool.
     */
    public function isSingleLookup(): bool
    {
        return ($this->id !== null && $this->id !== '')
            || ($this->code !== null && trim($this->code) !== '');
    }

    /**
     * CHỨC NĂNG: Đọc an toàn 1 giá trị filter theo key (trả default nếu không tồn tại).
     * INPUT: string $key, mixed $default. OUTPUT: mixed.
     */
    public function filter(string $key, mixed $default = null): mixed
    {
        return $this->filters[$key] ?? $default;
    }

    /**
     * CHỨC NĂNG: Kiểm tra xem yêu cầu có cần nạp relation `include` cụ thể hay không.
     * INPUT: string $relationKey. OUTPUT: bool.
     */
    public function hasInclude(string $relationKey): bool
    {
        return in_array($relationKey, $this->includes, true);
    }
}
