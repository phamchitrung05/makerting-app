<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tách DNA vỏ khung khỏi cấu trúc ruột C01–C17 và kế hoạch bố trí tối đa 500 ký tự.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE: Không có.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Các trường bố cục và khung trong dna_field và dna_v2.
 * - OUTPUT: Ánh xạ sang composition và environment, giữ tỷ lệ mẫu để xem và tìm.
 * =====================================================================
 */
$base = (require __DIR__.'/../dna_field.php')['composition']['fields'];
$extended = (require __DIR__.'/../dna_v2.php')['extended_fields'];
$composition = $extended['composition'];
$environment = $extended['environment'];

return [
    'schema_version' => '1.0',
    'label' => 'Bố cục & Khung',
    'analysis_focus' => <<<'PROMPT'
Tách rõ VỎ và RUỘT. Các trường frame_style, corner_style, layout_split, frame_details và frame_ratio chỉ mô tả dáng vỏ và đường viền bao ngoài; frame_ratio chỉ ghi dáng khung mẫu, không suy ra khổ in.
primary_pattern (C01–C17) mô tả cấu trúc tổ chức đối tượng bên trong; secondary_pattern tùy chọn cho cụm chữ hoặc nhóm con, để null nếu chỉ có một cấu trúc. Chỉ chọn mã khi có đủ thành phần tương ứng, không tự thêm đối tượng.
Phân biệt C03 (xếp tầng), C05 (tỏa tia từ tâm), C08 (chữ chạy trên một cung đơn) và C09 (nhiều vòng đồng tâm): đường bế tròn tự nó không chứng minh bất kỳ kiểu nào.
zone_plan CHỈ mô tả cách sắp xếp đối tượng BÊN TRONG khung bằng 2–3 câu ngắn, tối đa 500 ký tự; không lặp lại vỏ khung, không ghi màu, tên font hay chữ thật. Bắt buộc đủ 4 ý:
(1) Tỷ lệ % diện tích của hình chính và từng cụm chữ trong vùng chứa.
(2) Vị trí và hướng xếp chữ của từng vai brand, product_name, slogan, info: ngang thẳng, xếp dọc, uốn cong sát viền hay chia cột; nêu rõ vai không xuất hiện, không tự thêm chữ.
(3) Chênh lệch cỡ chữ tương đối giữa vai chính, vai phụ và thông tin liên hệ, ví dụ chính : phụ : liên hệ khoảng 1 : 0.45 : 0.3.
(4) Cách liên kết khối và vị trí khoảng thở: nền phủ liền không kẻ viền đóng hộp cứng, chi tiết tràn nhẹ overlapping, chữ ôm contour; chỉ mô tả những quan hệ nhìn thấy.
Bỏ qua kiểu chữ, màu, chất liệu nền và hình vẽ cụ thể. Không ghi tên màu, mã màu hay nội dung chữ trên ảnh ở bất kỳ trường nào, kể cả tóm tắt và thẻ.
Chỉ ra vai trò chiếm trọng tâm thị giác lớn nhất ở focal_role: brand, product_name, hero_artwork hoặc slogan.
Liệt kê thứ tự mắt nhìn từ lớn nhất tới phụ nhất ở hierarchy, tối đa 6 mục theo vai trò chung như product_name, brand, hero_artwork, slogan, info, hotline; tuyệt đối không chép chữ thật trên ảnh.
Đánh giá sức chứa chữ phù hợp của bố cục ở text_density (minimal, moderate, dense), sao cho vẫn dễ đọc và thoáng mắt.
Mô tả cách hình và chữ tương tác ở image_text_relation: tách vùng (separate_zones), gom trong khung/huy hiệu (framed_badge), chữ cong quanh hình (curved_around), hình chạm/tràn nhẹ qua viền (overlapping_frame), hoặc chữ trên khoảng trống của hình/nền (text_over_clean_area).
PROMPT,
    'fields' => [
        'layout_mode' => $composition['layout_mode'] + ['type' => 'enum', 'maps_to' => 'composition.layout_mode'],
        'primary_pattern' => $composition['primary_pattern'] + ['type' => 'enum', 'maps_to' => 'composition.primary_pattern'],
        'secondary_pattern' => $composition['secondary_pattern'] + ['type' => 'enum', 'maps_to' => 'composition.secondary_pattern'],
        'alignment' => $composition['alignment'] + ['type' => 'enum', 'maps_to' => 'composition.alignment'],
        'symmetry' => $composition['symmetry'] + ['type' => 'enum', 'maps_to' => 'composition.symmetry'],
        'title_position' => $composition['title_position'] + ['type' => 'enum', 'maps_to' => 'composition.title_position'],
        'subject_position' => $composition['subject_position'] + ['type' => 'enum', 'maps_to' => 'composition.subject_position'],
        'info_position' => $composition['info_position'] + ['type' => 'enum', 'maps_to' => 'composition.info_position'],
        'zone_plan' => $composition['zone_plan'] + ['type' => 'text', 'max_chars' => 500, 'maps_to' => 'composition.zone_plan'],
        'negative_space' => $base['negative_space'] + ['type' => 'enum', 'maps_to' => 'composition.negative_space'],
        'focal_role' => $composition['focal_role'] + ['type' => 'enum', 'maps_to' => 'composition.focal_role'],
        'hierarchy' => $composition['hierarchy'] + ['type' => 'string_list', 'max_items' => 6, 'maps_to' => 'composition.hierarchy'],
        'text_density' => $composition['text_density'] + ['type' => 'enum', 'maps_to' => 'composition.text_density'],
        'image_text_relation' => $composition['image_text_relation'] + ['type' => 'enum', 'maps_to' => 'composition.image_text_relation'],
        'frame_style' => $environment['frame_style'] + ['type' => 'enum', 'maps_to' => 'environment.frame_style'],
        'corner_style' => $environment['corner_style'] + ['type' => 'enum', 'maps_to' => 'environment.corner_style'],
        'layout_split' => $environment['layout_split'] + ['type' => 'enum', 'maps_to' => 'environment.layout_split'],
        'frame_details' => $environment['frame_details'] + ['maps_to' => 'environment.frame_details'],
        'frame_ratio' => [
            'label' => 'Tỷ lệ khung của ảnh mẫu',
            'type' => 'enum',
            'values' => ['square', 'portrait', 'landscape', 'round'],
            'value_labels' => [
                'square' => 'Khung vuông', 'portrait' => 'Khung dọc', 'landscape' => 'Khung ngang', 'round' => 'Khung tròn',
            ],
            'hint' => 'Dáng tổng thể của khung trên ảnh mẫu, chỉ dùng khi tra cứu.',
            'maps_to' => null,
        ],
    ],
];
