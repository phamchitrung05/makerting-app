<?php

namespace Modules\Core\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến chuẩn hóa kết quả thực thi thao tác hàng loạt.
 * =====================================================================
 *
 * Dùng cho cơ chế partial success: ghi nhận rõ số bản ghi thành công,
 * danh sách ID thành công và danh sách lỗi chi tiết cho từng bản ghi bị bỏ qua.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): khởi tạo DTO bất biến với đầy đủ số liệu thống kê.
 * - fromResult() : helper tạo nhanh DTO và tự tính `totalCount`, `succeededCount`, `failedCount`, `message`.
 * - toArray()    : chuyển sang mảng chuẩn trả trong `BaseResponse::success(...)`.
 * =====================================================================
 */
final readonly class BulkActionResultDto
{
    /**
     * CHỨC NĂNG: Khởi tạo DTO kết quả thực thi bulk action.
     *
     * @param  list<int>  $succeededIds
     * @param  list<array{id: int, reason: string}>  $errors
     */
    public function __construct(
        public array $succeededIds,
        public array $errors,
        public int $totalCount,
        public int $succeededCount,
        public int $failedCount,
        public string $message,
    ) {}

    /**
     * CHỨC NĂNG: Tạo DTO từ danh sách ID thành công và danh sách lỗi từng bản ghi.
     *
     * @param  list<int|numeric-string>  $succeededIds
     * @param  list<array{id: int, reason: string}>  $errors
     */
    public static function fromResult(array $succeededIds, array $errors = [], ?string $message = null): self
    {
        $normalizedIds = array_values(array_map('intval', $succeededIds));
        $normalizedErrors = array_values($errors);
        $succeededCount = count($normalizedIds);
        $failedCount = count($normalizedErrors);
        $totalCount = $succeededCount + $failedCount;

        $resolvedMessage = $message ?? ($failedCount === 0
            ? "Đã xử lý thành công {$succeededCount}/{$totalCount} mục."
            : "Đã xử lý {$succeededCount}/{$totalCount} mục ({$failedCount} mục bị bỏ qua).");

        return new self(
            succeededIds: $normalizedIds,
            errors: $normalizedErrors,
            totalCount: $totalCount,
            succeededCount: $succeededCount,
            failedCount: $failedCount,
            message: $resolvedMessage,
        );
    }

    /**
     * CHỨC NĂNG: Chuyển DTO sang mảng JSON chuẩn đặt trong `data` của `BaseResponse`.
     *
     * @return array{
     *     action: string,
     *     total_count: int,
     *     succeeded_count: int,
     *     failed_count: int,
     *     succeeded_ids: list<int>,
     *     errors: list<array{id: int, reason: string}>
     * }
     */
    public function toArray(string $actionKey): array
    {
        return [
            'action'          => $actionKey,
            'total_count'     => $this->totalCount,
            'succeeded_count' => $this->succeededCount,
            'failed_count'    => $this->failedCount,
            'succeeded_ids'   => $this->succeededIds,
            'errors'          => $this->errors,
        ];
    }
}
