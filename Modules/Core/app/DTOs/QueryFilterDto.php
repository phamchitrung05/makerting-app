<?php

namespace Modules\Core\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến biểu diễn 1 điều kiện lọc có kiểu
 * (`field`, `op`, `value`) cho Generic Tool (`studio.query_data` &
 * `studio.aggregate_data`).
 * =====================================================================
 *
 * Được `FilterValidator` của `AiAgentStudio` tạo ra sau khi đã kiểm tra
 * whitelist trường, toán tử (`eq`, `gt`, `gte`, `lt`, `in`) và ép kiểu giá trị.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Tên trường công khai, toán tử hợp lệ, giá trị đã chuẩn hóa kiểu.
 * - OUTPUT: Readonly DTO bất biến truyền xuống Entity adapter.
 * =====================================================================
 */
readonly class QueryFilterDto
{
    public const OP_EQ = 'eq';

    public const OP_GT = 'gt';

    public const OP_GTE = 'gte';

    public const OP_LT = 'lt';

    public const OP_IN = 'in';

    public const SUPPORTED_OPS = [
        self::OP_EQ,
        self::OP_GT,
        self::OP_GTE,
        self::OP_LT,
        self::OP_IN,
    ];

    /**
     * CHỨC NĂNG: Khởi tạo DTO bộ lọc có kiểu.
     * INPUT: string $field, string $op, mixed $value. OUTPUT: void.
     */
    public function __construct(
        public string $field,
        public string $op,
        public mixed $value,
    ) {}

    /**
     * CHỨC NĂNG: Xuất dạng mảng thuần phục vụ hash cursor hoặc debug trace đã lọc nhạy cảm.
     * INPUT: không. OUTPUT: array{field: string, op: string, value: mixed}.
     *
     * @return array{field: string, op: string, value: mixed}
     */
    public function toArray(): array
    {
        return [
            'field' => $this->field,
            'op'    => $this->op,
            'value' => $this->value,
        ];
    }
}
