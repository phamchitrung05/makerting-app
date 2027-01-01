<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Danh mục DNA riêng của ngăn Họa tiết trang trí.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE: Không có.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Nhãn và giá trị của decoration và illustration trong dna_v2.
 * - OUTPUT: Chủ đề, cách bố trí và năm đặc điểm kỹ thuật vẽ họa tiết phụ.
 * =====================================================================
 */
$sections = (require __DIR__.'/../dna_v2.php')['new_sections'];
$decoration = $sections['decoration']['fields'];
$illustration = $sections['illustration']['fields'];

return [
    'schema_version' => '1.0',
    'label' => 'Họa tiết trang trí',
    'analysis_focus' => <<<'PROMPT'
Chỉ nhìn họa tiết phụ trang trí và kỹ thuật vẽ các họa tiết đó. Bỏ qua nhân vật chính, linh vật chính, chữ, khung và nền.
Không ghi tên màu, mã màu hay nội dung chữ trên ảnh ở bất kỳ trường nào, kể cả tóm tắt và thẻ. Để null khi không thấy rõ.
PROMPT,
    'fields' => [
        'motif_themes' => [
            'label' => 'Chủ đề họa tiết',
            'type' => $decoration['motif_groups']['type'],
            'max_items' => 6,
            'hint' => 'Tối đa 6 cụm tiếng Việt, mỗi cụm gọi tên một họa tiết phụ như hoa sen, lá trà, sao bốn cánh.',
            'maps_to' => 'decoration.motif_groups',
        ],
        'density' => $decoration['density'] + ['type' => 'enum', 'maps_to' => 'decoration.density'],
        'scale_ratio' => $decoration['scale_ratio'] + ['type' => 'enum', 'maps_to' => 'decoration.scale_ratio'],
        'placement' => $decoration['placement'] + ['type' => 'enum', 'maps_to' => 'decoration.placement'],
        'repeat_mode' => $decoration['repeat_mode'] + ['type' => 'enum', 'maps_to' => 'decoration.repeat_mode'],
        'technique' => $illustration['technique'] + ['type' => 'enum', 'maps_to' => 'illustration.technique'],
        'stroke_width' => $illustration['stroke_width'] + ['type' => 'enum', 'maps_to' => 'illustration.stroke_width'],
        'stroke_variation' => $illustration['stroke_variation'] + ['type' => 'enum', 'maps_to' => 'illustration.stroke_variation'],
        'fill_style' => $illustration['fill_style'] + ['type' => 'enum', 'maps_to' => 'illustration.fill_style'],
        'detail_level' => $illustration['detail_level'] + ['type' => 'enum', 'maps_to' => 'illustration.detail_level'],
    ],
];
