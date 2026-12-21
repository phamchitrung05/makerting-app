<?php

namespace Modules\Core\DTOs;

use Modules\Core\Contracts\AgentExecutionContextContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến đóng gói kế hoạch truy vấn có kiểu
 * (`TypedQueryPlanDto`) cho `SupportsTypedFiltersContract`.
 * =====================================================================
 *
 * Đã qua toàn bộ lớp kiểm tra quyền entity, quyền trường, toán tử `op`,
 * kiểu dữ liệu, giới hạn `limit`, múi giờ và giải mã `cursor`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Các tham số truy vấn đã xác thực từ `StudioDataQueryExecutor`.
 * - OUTPUT: Readonly DTO bất biến truyền xuống `executeTypedQuery()`.
 * =====================================================================
 */
readonly class TypedQueryPlanDto
{
    /**
     * CHỨC NĂNG: Khởi tạo kế hoạch truy vấn có kiểu.
     *
     * @param  list<string>  $fields
     * @param  list<QueryFilterDto>  $filters
     * @param  list<string>  $includes
     * @param  list<array{field: string, direction: string}>  $sorts
     * @param  array<string, mixed>|null  $cursorValues
     */
    public function __construct(
        public string $entity,
        public array $fields,
        public array $filters = [],
        public array $includes = [],
        public array $sorts = [],
        public int $limit = 20,
        public ?array $cursorValues = null,
        public string $timezone = 'Asia/Ho_Chi_Minh',
        public string $traceId = '',
        public ?AgentExecutionContextContract $context = null,
        public ?string $keyword = null,
    ) {}
}
