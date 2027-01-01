<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Danh mục DNA đo từ mã màu, dùng lại nhãn và giá trị của nhóm màu chuẩn.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - Không có, tệp chỉ khai báo cấu hình.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Các trường màu trong dna_field và dna_v2.
 * - OUTPUT: Sáu trường và ánh xạ sang color_mood.
 * =====================================================================
 */
$base = (require __DIR__.'/../dna_field.php')['color_mood']['fields'];
$extended = (require __DIR__.'/../dna_v2.php')['extended_fields']['color_mood'];

return [
    'schema_version' => '1.0',
    'label' => 'Bảng màu',
    'analysis_mode' => 'measured',
    'fields' => [
        'color_roles' => [
            'label' => 'Vai trò bảng màu',
            'type' => 'color_roles',
            'roles' => $extended['color_roles']['roles'],
            'role_labels' => [
                'background' => 'Nền',
                'text' => 'Chữ',
                'primary' => 'Chủ đạo',
                'secondary' => 'Phụ',
                'accent' => 'Nhấn',
            ],
            'hint' => 'Vai trò và tỷ lệ của từng màu theo thứ tự nhập.',
            'maps_to' => 'color_mood.color_roles',
        ],
        'palette_hex' => [
            'label' => 'Bảng màu',
            'type' => 'hex_list',
            'max_items' => 8,
            'hint' => 'Mã màu theo thứ tự chủ đạo, phụ, nhấn, nền và chữ.',
            'maps_to' => 'color_mood.palette_hex',
        ],
        'temperature' => $base['temperature'] + ['type' => 'enum', 'maps_to' => 'color_mood.temperature'],
        'contrast' => $base['contrast'] + ['type' => 'enum', 'maps_to' => 'color_mood.contrast'],
        'saturation' => $extended['saturation'] + ['type' => 'enum', 'maps_to' => 'color_mood.saturation'],
        'mood_group' => $extended['mood_group'] + ['type' => 'enum', 'maps_to' => 'color_mood.mood_group'],
    ],
];
