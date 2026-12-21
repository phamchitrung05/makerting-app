<?php

namespace Modules\Core\Contracts;

use Modules\Core\DTOs\TypedQueryPlanDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng tùy chọn cho `QueryableEntityContract`
 * khai báo schema trường có kiểu (`type`, `unit`, `filter_ops`, `enum`,
 * `sortable`, `groupable`, `aggregate_ops`) và thực thi truy vấn có
 * toán tử (`eq`, `gt`, `gte`, `lt`, `in`) + phân trang cursor.
 * =====================================================================
 *
 * Tách riêng khỏi `QueryableEntityContract` để đảm bảo tương thích ngược:
 * 13 entity hiện tại vẫn hoạt động bình thường, chỉ entity nào cần lọc
 * động nâng cao / thống kê SQL mới cần implement thêm interface này.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `TypedQueryPlanDto` đã qua kiểm tra quyền & validate tham số.
 * - OUTPUT: Metadata trường có kiểu và danh sách dòng dữ liệu sạch (`limit + 1` dòng để executor xác định `has_more`).
 * =====================================================================
 */
interface SupportsTypedFiltersContract
{
    /**
     * CHỨC NĂNG: Khai báo chi tiết schema từng trường công khai.
     *
     * Mỗi phần tử có cấu trúc:
     * `field_key => [
     *   'type' => 'integer'|'float'|'string'|'boolean'|'datetime',
     *   'unit' => ?string,
     *   'nullable' => bool,
     *   'enum' => list<scalar>|null,
     *   'selectable' => bool,
     *   'filter_ops' => list<'eq'|'gt'|'gte'|'lt'|'in'>,
     *   'sortable' => bool,
     *   'groupable' => bool,
     *   'aggregate_ops' => list<'sum'>,
     *   'description' => string,
     * ]`
     *
     * @return array<string, array<string, mixed>>
     */
    public function fieldDefinitions(): array;

    /**
     * CHỨC NĂNG: Khai báo các phép toán được phép trên entity (vd `['query', 'count', 'sum']`).
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function supportedOperations(): array;

    /**
     * CHỨC NĂNG: Giới hạn số dòng tối đa riêng của entity (null = theo trần chung; chỉ được hạ, không nâng vượt config chung).
     * INPUT: không. OUTPUT: ?int.
     */
    public function maxPageSize(): ?int;

    /**
     * CHỨC NĂNG: Thực thi truy vấn theo `TypedQueryPlanDto` (trả tối đa `$plan->limit + 1` dòng để Executor phát hiện `has_more`).
     * INPUT: TypedQueryPlanDto $plan. OUTPUT: list<array<string, mixed>>.
     *
     * @return list<array<string, mixed>>
     */
    public function executeTypedQuery(TypedQueryPlanDto $plan): array;
}
