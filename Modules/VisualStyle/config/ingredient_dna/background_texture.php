<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo DNA riêng của ngăn Chất liệu nền.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - Không có, tệp chỉ khai báo cấu hình.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Danh mục trường nền và bề mặt của DNA V2.
 * - OUTPUT: Hướng dẫn phân tích, chín trường và ánh xạ sang bản chuẩn.
 * =====================================================================
 */
$extended = (require __DIR__.'/../dna_v2.php')['extended_fields'];
$environment = $extended['environment'];
$camera = $extended['camera'];

return [
    'schema_version' => '1.0',
    'label' => 'Chất liệu nền',
    'analysis_focus' => <<<'PROMPT'
Chỉ phân tích bề mặt và nền. Bỏ qua chữ, khung, họa tiết rời và sản phẩm.
Phân biệt hoa văn chìm trong vật liệu với hình trang trí đặt lên trên. Chỉ mô tả đặc điểm nhìn thấy được.
KHÔNG ghi tên màu hay mã màu trong bất kỳ trường nào, kể cả tóm tắt, ràng buộc và thẻ. Màu được đo riêng và sẽ thay theo thiết kế.
PROMPT,
    'fields' => [
        'background_type' => [
            'label' => 'Kiểu nền',
            'type' => 'enum',
            'maps_to' => 'environment.background_type',
        ] + $environment['background_type'],
        'surface_type' => [
            'label' => 'Loại bề mặt',
            'type' => 'enum',
            'maps_to' => 'camera.surface_texture',
        ] + $camera['surface_texture'],
        'roughness' => [
            'label' => 'Độ nhám',
            'type' => 'enum',
            'maps_to' => 'camera.texture_intensity',
        ] + $camera['texture_intensity'],
        'embedded_pattern' => $environment['texture_pattern'] + ['type' => 'text', 'maps_to' => 'environment.texture_pattern'],
        'gradient_style' => $environment['gradient_style'] + ['type' => 'enum', 'maps_to' => 'environment.gradient_style'],
        'text_safe_area' => $environment['text_safe_area'] + ['type' => 'text', 'maps_to' => 'environment.text_safe_area'],
        'tone_level' => [
            'label' => 'Sáng / tối',
            'type' => 'enum',
            'values' => ['light', 'medium', 'dark'],
            'value_labels' => ['light' => 'Sáng', 'medium' => 'Trung bình', 'dark' => 'Tối'],
            'hint' => 'Đánh giá độ sáng chung của nền.',
            'maps_to' => null,
        ],
        'seamless' => [
            'label' => 'Lặp liền mạch',
            'type' => 'boolean',
            'hint' => 'Có thể ghép lặp nền mà không lộ đường nối không? Để null khi không chắc.',
            'maps_to' => null,
        ],
        'recolorable' => [
            'label' => 'Đổi màu nền được không',
            'type' => 'boolean',
            'hint' => 'Chọn false khi màu là bản chất vật liệu như gỗ, giấy kraft, đá, ánh kim. Chọn true với nền in, nền phẳng hoặc giấy trắng. Để null khi không chắc.',
            'maps_to' => null,
        ],
    ],
];
