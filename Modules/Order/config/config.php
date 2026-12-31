<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cấu hình chung module Order.
 * =====================================================================
 * Khai báo tên module, số bản ghi mặc định mỗi trang danh sách đơn hàng
 * và cấu hình lên lịch, hàng đợi cùng mẫu nội dung tin thông báo cho khách.
 * =====================================================================
 */

return [
    'name'     => 'Order',
    'per_page' => 15,

    /*
    |--------------------------------------------------------------------------
    | Tin thông báo trạng thái đơn hàng cho khách
    |--------------------------------------------------------------------------
    | Mẫu tin, số phút chờ, khung giờ và chế độ từng loại tin nằm trong nhóm
    | cài đặt `order_notices` (xem `config/setting.php`), sửa được trên giao diện.
    */
    'customer_notices' => [
        // Công tắc tổng ở mức hệ thống: false thì không lên lịch tin mới và không tự gửi.
        'enabled' => true,

        // Tên queue thực thi job soạn nội dung, tạo ảnh đơn hàng và tự gửi tin
        'queue' => 'default',
    ],
];
