<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cấu hình chung module Customer.
 * =====================================================================
 * Khai báo tiền tố mã khách hàng mặc định và cấu hình hiển thị danh sách
 * CRM nội bộ.
 * =====================================================================
 */

return [
    'name'        => 'Customer',
    'code_prefix' => env('CUSTOMER_CODE_PREFIX', 'KH'),
    'per_page'    => 15,
];
