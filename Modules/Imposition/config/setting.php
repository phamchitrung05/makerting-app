<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Schema Settings cho nhóm 'imposition'
 * (Tab "Bình file & Phôi in" — Số ngày giữ file bình bài & dọn rác tự động).
 * =====================================================================
 */
return [
    'group'       => 'imposition',
    'label'       => 'Bình file & Phôi in',
    'description' => 'Cấu hình lưu trữ và tự động dọn file bình bài (PDF/PLT/SVG & phiên nháp) quá hạn.',
    'fields'      => [
        'file_retention_days' => [
            'type'        => 'integer',
            'default'     => 7,
            'rules'       => ['sometimes', 'required', 'integer', 'min:0', 'max:365'],
            'label'       => 'Số ngày giữ file bình bài (N ngày)',
            'description' => 'Tự động xóa file xuất (PDF/PLT/SVG) và phiên bình nháp/lỗi chưa gắn đơn hàng quá N ngày qua lệnh imposition:cleanup-temp. Nhập 0 để tạm tắt tự động xóa.',
            'public'      => false,
            'ai_readable' => false,
            'secret'      => false,
        ],
    ],
];
