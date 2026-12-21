<?php

namespace Modules\Core\DTOs;

use Modules\Core\Contracts\AgentExecutionContextContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến đóng gói kế hoạch tổng hợp số liệu
 * (`AggregatePlanDto`) cho `SupportsAggregationContract`.
 * =====================================================================
 *
 * Được `AggregateExecutor` khởi tạo sau khi đã xác thực quyền entity,
 * phép toán (`count` | `sum`), trường tính tổng, bộ lọc `QueryFilterDto`,
 * danh sách `group_by` và trần `maxGroups`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Các tham số tổng hợp đã kiểm duyệt từ `AggregateExecutor`.
 * - OUTPUT: Readonly DTO bất biến truyền xuống `executeAggregate()`.
 * =====================================================================
 */
readonly class AggregatePlanDto
{
    public const OP_COUNT = 'count';

    public const OP_SUM = 'sum';

    public const SUPPORTED_OPERATIONS = [
        self::OP_COUNT,
        self::OP_SUM,
    ];

    /**
     * CHỨC NĂNG: Khởi tạo kế hoạch tổng hợp số liệu.
     *
     * @param  list<QueryFilterDto>  $filters
     * @param  list<string>  $groupBy
     */
    public function __construct(
        public string $entity,
        public string $operation,
        public ?string $field = null,
        public array $filters = [],
        public array $groupBy = [],
        public int $maxGroups = 100,
        public string $timezone = 'Asia/Ho_Chi_Minh',
        public string $traceId = '',
        public ?AgentExecutionContextContract $context = null,
    ) {}
}
