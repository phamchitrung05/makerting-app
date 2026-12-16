<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cấu hình chung cho module Payment.
 * =====================================================================
 *
 * Khai báo tên module và số bản ghi mặc định mỗi trang trên màn hình Thanh toán.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - Không có (trả về mảng cấu hình tĩnh).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Không có.
 * - OUTPUT: array{name: string, per_page: int}.
 * =====================================================================
 */

return [
    'name'     => 'Payment',
    'per_page' => 15,
];
