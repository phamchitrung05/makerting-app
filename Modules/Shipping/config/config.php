<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cấu hình chung cho module Shipping.
 * =====================================================================
 *
 * Khai báo tên module và số bản ghi mặc định mỗi trang trên màn hình Vận chuyển.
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
    'name'     => 'Shipping',
    'per_page' => 15,
];
