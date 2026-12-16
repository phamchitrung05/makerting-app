<?php

namespace Modules\Core\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Contract dịch vụ cấp phát số thứ tự tăng dần (`CodeSequence`).
 * =====================================================================
 *
 * Cho phép các module tầng trên (`Order`, `Shipping`, `Payment`...) sinh mã
 * chứng từ dạng tiền tố + STT tăng dần trong O(1) mà không phụ thuộc cứng
 * vào implementation bên trong `Modules/Core`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - nextNumber(): trả về số nguyên tăng dần tiếp theo cho `(scope, sequenceKey)`.
 * - nextFormatted(): trả về chuỗi mã đã ghép tiền tố và đệm 0 bên trái.
 * =====================================================================
 */
interface CodeSequenceServiceContract
{
    /**
     * CHỨC NĂNG: Cấp phát số thứ tự tăng dần tiếp theo cho cặp `(scope, sequenceKey)`.
     *
     * INPUT:
     * - $scope (string): phạm vi nghiệp vụ (vd: `'order_code'`).
     * - $sequenceKey (string): khóa bộ đếm (vd: `'ODR-161226-'`).
     * - $seedResolver (?callable): callback trả về số khởi tạo chỉ gọi 1 lần khi chưa có row sequence.
     *
     * OUTPUT: int (>= 1).
     */
    public function nextNumber(string $scope, string $sequenceKey, ?callable $seedResolver = null): int;

    /**
     * CHỨC NĂNG: Sinh mã hoàn chỉnh dạng `{prefix}{str_pad(next, padLength, '0', LEFT)}`.
     *
     * INPUT: string $scope, string $prefix, int $padLength, ?callable $seedResolver.
     * OUTPUT: string.
     */
    public function nextFormatted(string $scope, string $prefix, int $padLength = 3, ?callable $seedResolver = null): string;
}
