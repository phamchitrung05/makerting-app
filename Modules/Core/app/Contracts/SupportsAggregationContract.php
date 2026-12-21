<?php

namespace Modules\Core\Contracts;

use Modules\Core\DTOs\AggregatePlanDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng tùy chọn cho `QueryableEntityContract`
 * hỗ trợ tổng hợp số liệu động (`count`, `sum`, `group_by`) trực tiếp
 * bằng SQL qua Generic Tool `studio.aggregate_data`.
 * =====================================================================
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `AggregatePlanDto` đã được `AggregateExecutor` kiểm quyền & validate.
 * - OUTPUT:
 *   - Không `group_by`: `['value' => int|float, 'matched' => int, 'unit' => ?string]`.
 *   - Có `group_by`   : `['groups' => list<array<string, mixed>>, 'matched' => int, 'unit' => ?string]`.
 *   - Nếu số nhóm vượt `$plan->maxGroups`, entity nên trả `$plan->maxGroups + 1` nhóm
 *     để Executor phát hiện và trả lỗi `QUERY_LIMIT_EXCEEDED` (không trả tổng thiếu).
 * =====================================================================
 */
interface SupportsAggregationContract
{
    /**
     * CHỨC NĂNG: Thực thi phép tổng hợp `count` hoặc `sum` (có thể kèm `group_by`).
     * INPUT: AggregatePlanDto $plan.
     * OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function executeAggregate(AggregatePlanDto $plan): array;
}
