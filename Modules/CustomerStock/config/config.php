<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cấu hình chung cho module CustomerStock.
 * =====================================================================
 *
 * Khai báo tên module và số bản ghi mặc định mỗi trang trên màn hình Kho ký gửi.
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
    'name'     => 'CustomerStock',
    'per_page' => 15,
];
