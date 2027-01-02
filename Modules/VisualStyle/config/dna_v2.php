<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cấu hình mở rộng Visual Style V2 — 8 DNA, 6 Preset loại
 * thiết kế & Quy tắc chủ thể theo vai trò (`config('visualstyle.dna_v2')`).
 * =====================================================================
 *
 * Bảo toàn 100% 5 nhóm DNA gốc trong `config/dna_field.php`. File này chỉ:
 * - Bổ sung trường thiết kế 2D tùy chọn, gồm cấu trúc ruột C01–C17, sức chứa chữ và quan hệ hình–chữ, cho 5 nhóm cũ (`extended_fields`).
 * - Định nghĩa 3 nhóm DNA mới: `typography`, `illustration`, `decoration`.
 * - Khai báo 6 Preset loại thiết kế (`design_type_presets`) kiểm soát
 *   thứ tự tab & trường ẩn/hiện mà KHÔNG xóa dữ liệu đã nhập.
 * - Khai báo mẫu `subject_rule_roles` độc lập (không phải DNA thứ 9).
 *
 * CÁC HÀM/METHOD TRONG FILE: Không có.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Các vị trí dùng chung của khối trong bố cục.
 * - OUTPUT: Danh mục DNA chuẩn dùng cho Style và các ngăn chất liệu.
 * =====================================================================
 */

$compositionPatterns = require __DIR__.'/composition_patterns.php';
$patternLabels = array_combine(array_keys($compositionPatterns), array_column($compositionPatterns, 'label'));

$positions = [
    'top' => 'Phía trên', 'center' => 'Ở giữa', 'bottom' => 'Phía dưới',
    'left' => 'Bên trái', 'right' => 'Bên phải',
];
$subjectPositions = $positions + ['full_background' => 'Phủ toàn nền', 'none' => 'Không có'];
$infoPositions = $positions + ['none' => 'Không có'];

return [
    'schema_version' => '2.0',

    'sections' => [
        'composition',
        'camera',
        'lighting',
        'environment',
        'color_mood',
        'typography',
        'illustration',
        'decoration',
    ],

    'section_labels' => [
        'composition'  => 'Bố cục & phân cấp thông tin',
        'camera'       => 'Chất liệu, kỹ thuật thể hiện & ống kính',
        'lighting'     => 'Ánh sáng, bóng & chiều sâu',
        'environment'  => 'Nền, không gian & khung',
        'color_mood'   => 'Bảng màu & sắc thái',
        'typography'   => 'Kiểu chữ (Typography)',
        'illustration' => 'Minh họa & tạo hình',
        'decoration'   => 'Họa tiết & trang trí',
    ],

    /* ---------------------------------------------------------------------
     * TRƯỜNG MỞ RỘNG 2D CHO 5 NHÓM DNA CŨ (giữ nguyên toàn bộ khóa gốc).
     * --------------------------------------------------------------------- */
    'extended_fields' => [
        'composition' => [
            'layout_mode' => [
                'label'        => 'Chế độ bố cục 2D',
                'values'       => ['centered', 'asymmetric', 'grid', 'badge', 'split_columns', 'horizontal_band'],
                'value_labels' => [
                    'centered'        => 'Trung tâm',
                    'asymmetric'      => 'Bất đối xứng',
                    'grid'            => 'Lưới (Grid)',
                    'badge'           => 'Huy hiệu / Nhãn tròn',
                    'split_columns'   => 'Chia cột',
                    'horizontal_band' => 'Dải ngang',
                ],
                'hint' => 'Kiểu bố cục phẳng dùng cho tem nhãn, logo, menu hoặc bao bì.',
            ],
            'primary_pattern' => [
                'label' => 'Cấu trúc ruột chủ đạo',
                'values' => array_keys($compositionPatterns),
                'value_labels' => $patternLabels,
                'hint' => 'Mã cấu trúc sắp xếp đối tượng chủ đạo BÊN TRONG khung; chỉ chọn khi có đủ thành phần tương ứng, không đánh đồng đường bế tròn với C05/C08/C09.',
            ],
            'secondary_pattern' => [
                'label' => 'Cấu trúc ruột phụ',
                'values' => array_keys($compositionPatterns),
                'value_labels' => $patternLabels,
                'hint' => 'Mã cấu trúc phụ áp dụng cho cụm chữ hoặc vùng con bên trong nếu có; để null khi chỉ dùng một cấu trúc.',
            ],
            'focal_role' => [
                'label'        => 'Điểm nhấn ưu tiên',
                'values'       => ['brand', 'product_name', 'hero_artwork', 'slogan'],
                'value_labels' => [
                    'brand'        => 'Tên thương hiệu',
                    'product_name' => 'Tên món / sản phẩm',
                    'hero_artwork' => 'Hình minh họa chính',
                    'slogan'       => 'Khẩu hiệu phụ',
                ],
                'hint' => 'Vai trò chiếm trọng tâm thị giác lớn nhất trên thiết kế.',
            ],
            'alignment' => [
                'label'        => 'Căn lề chính',
                'values'       => ['center', 'left', 'right', 'balanced'],
                'value_labels' => [
                    'center'   => 'Căn giữa',
                    'left'     => 'Căn trái',
                    'right'    => 'Căn phải',
                    'balanced' => 'Cân bằng hai bên',
                ],
                'hint' => 'Hướng căn chỉnh chính của khối chữ và hình.',
            ],
            'symmetry' => [
                'label' => 'Đối xứng',
                'values' => ['symmetric', 'near_symmetric', 'asymmetric'],
                'value_labels' => [
                    'symmetric' => 'Đối xứng', 'near_symmetric' => 'Gần đối xứng', 'asymmetric' => 'Bất đối xứng',
                ],
                'hint' => 'So sánh vị trí và kích thước các khối hai bên trục chính.',
            ],
            'title_position' => [
                'label' => 'Vị trí tiêu đề',
                'values' => array_keys($positions),
                'value_labels' => $positions,
                'hint' => 'Vị trí khối tiêu đề, để null khi không thấy tiêu đề.',
            ],
            'subject_position' => [
                'label' => 'Vị trí hình chính',
                'values' => array_keys($subjectPositions),
                'value_labels' => $subjectPositions,
                'hint' => 'Vị trí khối hình chính, chọn full_background nếu hình phủ toàn nền hoặc none nếu không có.',
            ],
            'info_position' => [
                'label' => 'Vị trí thông tin',
                'values' => array_keys($infoPositions),
                'value_labels' => $infoPositions,
                'hint' => 'Vị trí khối thông tin phụ, chọn none nếu không có.',
            ],
            'zone_plan' => [
                'label' => 'Chia vùng',
                'values' => [],
                'hint' => 'Mô tả 2–3 câu (tối đa 500 ký tự) cách tổ chức đối tượng BÊN TRONG khung: tỷ lệ % diện tích từng khối, vị trí & hướng xếp chữ từng vai, độ chênh cỡ chữ chính–phụ và cách liên kết khối/khoảng thở; không lặp lại mô tả vỏ khung, không ghi màu hay chữ thật.',
            ],
            'hierarchy' => [
                'label'  => 'Thứ bậc nội dung',
                'values' => [],
                'type'   => 'string_list',
                'hint'   => 'Danh sách vai trò sắp theo ưu tiên từ lớn tới nhỏ (vd: product_name, hero_artwork, brand, hotline).',
            ],
            'text_density' => [
                'label' => 'Mật độ chữ phù hợp',
                'values' => ['minimal', 'moderate', 'dense'],
                'value_labels' => [
                    'minimal' => 'Ít chữ (thoáng, 1–2 dòng ngắn)',
                    'moderate' => 'Chữ vừa phải (3–4 khối thông tin)',
                    'dense' => 'Nhiều chữ (nhiều dòng thành phần / liên hệ)',
                ],
                'hint' => 'Lượng chữ mà cấu trúc bố cục này chứa tốt nhất mà vẫn dễ đọc và thoáng mắt.',
            ],
            'image_text_relation' => [
                'label' => 'Quan hệ hình và chữ',
                'values' => ['separate_zones', 'framed_badge', 'curved_around', 'overlapping_frame', 'text_over_clean_area'],
                'value_labels' => [
                    'separate_zones' => 'Tách vùng hình và chữ riêng biệt',
                    'framed_badge' => 'Gom gọn trong khung / huy hiệu',
                    'curved_around' => 'Chữ uốn cong quanh hình',
                    'overlapping_frame' => 'Hình chạm hoặc tràn nhẹ qua viền',
                    'text_over_clean_area' => 'Chữ đặt trên khoảng trống của hình/nền',
                ],
                'hint' => 'Cách khối chữ và hình minh họa/chủ thể tương tác hoặc tách lớp trong bố cục.',
            ],
            'aspect_variants' => [
                'label'  => 'Biến thể theo tỷ lệ',
                'values' => [],
                'type'   => 'object',
                'hint'   => 'Ghi chú bố cục theo dáng tem: portrait, landscape, circle, cup_wrap.',
            ],
            'text_zone_ratio' => [
                'label'  => 'Vùng chữ dự kiến (tỷ lệ 0..1)',
                'values' => [],
                'type'   => 'object',
                'hint'   => 'Tọa độ tương đối {x,y,width,height} vùng ưu tiên đặt chữ.',
            ],
        ],
        'camera' => [
            'render_mode' => [
                'label'        => 'Cách thể hiện chung',
                'values'       => ['flat_2d', 'photograph', '3d_render', 'mixed'],
                'value_labels' => [
                    'flat_2d'    => 'Đồ họa phẳng (2D)',
                    'photograph' => 'Ảnh chụp thật',
                    '3d_render'  => 'Mô phỏng 3D',
                    'mixed'      => 'Kết hợp (Mixed)',
                ],
                'hint' => 'Với tem nhãn 2D chọn flat_2d để tự bỏ chỉ dẫn ống kính.',
            ],
            'surface_texture' => [
                'label'        => 'Bề mặt thị giác',
                'values'       => ['smooth', 'paper', 'kraft', 'subtle_grain', 'matte', 'glossy', 'wood', 'fabric', 'stone', 'metal_foil'],
                'value_labels' => [
                    'smooth'       => 'Mịn phẳng',
                    'paper'        => 'Giấy mỹ thuật',
                    'kraft'        => 'Giả Kraft',
                    'subtle_grain' => 'Hạt nhẹ (Grain)',
                    'matte'        => 'Mờ (Matte)',
                    'glossy'       => 'Bóng nhẹ',
                    'wood'         => 'Gỗ',
                    'fabric'       => 'Vải',
                    'stone'        => 'Đá',
                    'metal_foil'   => 'Lá kim loại',
                ],
                'hint' => 'Mô tả hiệu ứng thị giác bề mặt (vật liệu in thật do đơn hàng quy định).',
            ],
            'texture_intensity' => [
                'label'        => 'Cường độ chất liệu',
                'values'       => ['none', 'light', 'medium', 'strong'],
                'value_labels' => [
                    'none'   => 'Không có',
                    'light'  => 'Nhẹ',
                    'medium' => 'Vừa',
                    'strong' => 'Rõ rệt',
                ],
                'hint' => 'Mức độ lộ rõ vân giấy/hạt trên ảnh.',
            ],
            'detail_level' => [
                'label'        => 'Mức độ chi tiết',
                'values'       => ['minimal', 'balanced', 'rich'],
                'value_labels' => [
                    'minimal'  => 'Tối giản',
                    'balanced' => 'Vừa phải',
                    'rich'     => 'Giàu chi tiết',
                ],
                'hint' => 'Độ phức tạp của nét vẽ hoặc kết cấu.',
            ],
        ],
        'lighting' => [
            'lighting_mode' => [
                'label'        => 'Chế độ ánh sáng',
                'values'       => ['flat', 'natural', 'studio'],
                'value_labels' => [
                    'flat'    => 'Phẳng (2D — không nguồn sáng)',
                    'natural' => 'Ánh sáng tự nhiên',
                    'studio'  => 'Ánh sáng Studio',
                ],
                'hint' => 'Chọn flat cho tem nhãn/logo phẳng để ẩn các thông số nguồn sáng.',
            ],
            'direction' => [
                'label'        => 'Hướng sáng',
                'values'       => ['none', 'front', 'top', 'side_left', 'side_right', 'back'],
                'value_labels' => [
                    'none'       => 'Không áp dụng',
                    'front'      => 'Chính diện',
                    'top'        => 'Từ trên',
                    'side_left'  => 'Bên trái',
                    'side_right' => 'Bên phải',
                    'back'       => 'Ngược sáng',
                ],
                'hint' => 'Hướng nguồn sáng chính.',
            ],
            'softness' => [
                'label'        => 'Độ mềm ánh sáng',
                'values'       => ['flat', 'soft', 'medium', 'hard'],
                'value_labels' => [
                    'flat'   => 'Phẳng đều',
                    'soft'   => 'Mềm dịu',
                    'medium' => 'Vừa',
                    'hard'   => 'Sắc gắt',
                ],
                'hint' => 'Độ chuyển giữa vùng sáng và tối.',
            ],
            'drop_shadow' => [
                'label'        => 'Bóng đổ nội tại',
                'values'       => ['none', 'subtle', 'soft', 'hard_offset'],
                'value_labels' => [
                    'none'        => 'Không bóng',
                    'subtle'      => 'Bóng nhẹ',
                    'soft'        => 'Bóng mềm',
                    'hard_offset' => 'Bóng cứng lệch (Retro)',
                ],
                'hint' => 'Chỉ tính bóng nội tại của thiết kế, bỏ phản chiếu nhựa từ ảnh chụp ly.',
            ],
            'specular' => [
                'label'        => 'Phản sáng / Highlight',
                'values'       => ['none', 'subtle', 'strong'],
                'value_labels' => [
                    'none'   => 'Không phản sáng',
                    'subtle' => 'Nhẹ',
                    'strong' => 'Mạnh',
                ],
                'hint' => 'Điểm bắt sáng trên đối tượng.',
            ],
            'emboss_depth' => [
                'label'        => 'Độ nổi / Chiều sâu',
                'values'       => ['flat', 'slight', 'deep'],
                'value_labels' => [
                    'flat'   => 'Phẳng hoàn toàn',
                    'slight' => 'Hơi nổi',
                    'deep'   => 'Khối sâu',
                ],
                'hint' => 'Cảm giác lớp nổi của chữ/biểu tượng.',
            ],
        ],
        'environment' => [
            'background_type' => [
                'label'        => 'Kiểu nền thiết kế',
                'values'       => ['transparent', 'solid', 'gradient', 'textured', 'pattern', 'scene'],
                'value_labels' => [
                    'transparent' => 'Trong suốt',
                    'solid'       => 'Màu đặc (Solid)',
                    'gradient'    => 'Chuyển sắc (Gradient)',
                    'textured'    => 'Có vân bề mặt',
                    'pattern'     => 'Nền lặp họa tiết',
                    'scene'       => 'Cảnh chụp thật',
                ],
                'hint' => 'Loại nền chuẩn của artwork (tách riêng với đường bế).',
            ],
            'texture_pattern' => [
                'label'  => 'Hoa văn chìm',
                'values' => [],
                'hint'   => 'Mô tả ngắn hoa văn chìm trong bề mặt, hướng và mật độ vân. Bỏ qua họa tiết rời, không ghi màu.',
            ],
            'gradient_style' => [
                'label'        => 'Chuyển màu',
                'values'       => ['none', 'linear', 'radial', 'vignette'],
                'value_labels' => [
                    'none'     => 'Không chuyển màu',
                    'linear'   => 'Tuyến tính',
                    'radial'   => 'Tỏa tròn',
                    'vignette' => 'Tối dần ở rìa',
                ],
                'hint' => 'Chọn kiểu chuyển sắc của nền, không mô tả màu cụ thể.',
            ],
            'text_safe_area' => [
                'label'  => 'Vùng trống đặt chữ',
                'values' => [],
                'hint'   => 'Nêu vị trí và độ rộng tương đối của vùng nền ít chi tiết, thuận tiện đặt chữ. Không chép chữ mẫu.',
            ],
            'layout_split' => [
                'label'        => 'Cách chia mảng nền',
                'values'       => ['none', 'horizontal_two_tone', 'vertical_two_tone', 'diagonal', 'arch', 'inset_box'],
                'value_labels' => [
                    'none'                => 'Không chia mảng',
                    'horizontal_two_tone' => 'Chia ngang 2 tông',
                    'vertical_two_tone'   => 'Chia dọc 2 tông',
                    'diagonal'            => 'Chia chéo',
                    'arch'                => 'Cổng vòm (Arch)',
                    'inset_box'           => 'Khung chữ nhật lồng giữa',
                ],
                'hint' => 'Bố cục chia mảng màu nền.',
            ],
            'frame_style' => [
                'label'        => 'Kiểu khung trang trí',
                'values'       => ['none', 'thin_line', 'double_line', 'dashed', 'vintage_ornate', 'blob', 'stamp_edge'],
                'value_labels' => [
                    'none'           => 'Không khung',
                    'thin_line'      => 'Viền nét mảnh',
                    'double_line'    => 'Viền đôi',
                    'dashed'         => 'Viền nét đứt',
                    'vintage_ornate' => 'Khung cổ điển hoa văn',
                    'blob'           => 'Mảng hữu cơ (Blob)',
                    'stamp_edge'     => 'Viền răng cưa tem',
                ],
                'hint' => 'Khung trang trí thị giác, tách biệt hoàn toàn với đường bế die-cut.',
            ],
            'corner_style' => [
                'label'        => 'Kiểu góc khung',
                'values'       => ['sharp', 'slightly_rounded', 'rounded', 'pill', 'none'],
                'value_labels' => [
                    'sharp'            => 'Vuông sắc (không bo góc)',
                    'slightly_rounded' => 'Bo nhẹ',
                    'rounded'          => 'Bo tròn rõ',
                    'pill'             => 'Con nhộng (Pill)',
                    'none'             => 'Không áp dụng',
                ],
                'hint' => 'Áp dụng cho đúng khung trang trí, không áp đặt lên đường bế.',
            ],
            'frame_details' => [
                'label' => 'Chi tiết viền',
                'values' => [],
                'type' => 'string_list',
                'max_items' => 4,
                'hint' => 'Tối đa 4 chi tiết cấu trúc viền như nét đôi cách đều, ngắt ở giữa cạnh trên. Không ghi màu hay chữ.',
            ],
            'subject_separation' => [
                'label'        => 'Mức tách chủ thể khỏi nền',
                'values'       => ['low', 'medium', 'high'],
                'value_labels' => [
                    'low'    => 'Hòa vào nền',
                    'medium' => 'Tách vừa',
                    'high'   => 'Tách nổi bật',
                ],
                'hint' => 'Độ rõ ràng phân tách giữa chủ thể và nền.',
            ],
        ],
        'color_mood' => [
            'color_roles' => [
                'label'  => 'Vai trò bảng màu',
                'values' => [],
                'type'   => 'color_roles',
                'roles'  => ['background', 'text', 'primary', 'secondary', 'accent'],
                'hint'   => 'Danh sách {role, hex, ratio, locked, allow_override} đo từ Python + LLM gán vai trò.',
            ],
            'saturation' => [
                'label'        => 'Độ bão hòa màu',
                'values'       => ['muted', 'balanced', 'vivid'],
                'value_labels' => [
                    'muted'    => 'Dịu / Nhạt',
                    'balanced' => 'Cân bằng',
                    'vivid'    => 'Rực rỡ',
                ],
                'hint' => 'Độ tươi của tổng thể bảng màu.',
            ],
            'mood_group' => [
                'label'        => 'Nhóm cảm xúc màu',
                'values'       => ['fresh', 'cozy', 'cute', 'luxury', 'rustic', 'festive', 'modern', 'minimal'],
                'value_labels' => [
                    'fresh'   => 'Tươi mát',
                    'cozy'    => 'Ấm áp',
                    'cute'    => 'Dễ thương',
                    'luxury'  => 'Sang trọng',
                    'rustic'  => 'Mộc mạc',
                    'festive' => 'Lễ hội / Tết',
                    'modern'  => 'Hiện đại',
                    'minimal' => 'Tối giản',
                ],
                'hint' => 'Cảm xúc chủ đạo của bảng màu.',
            ],
        ],
    ],

    /* ---------------------------------------------------------------------
     * 3 NHÓM DNA MỚI CHUYÊN CHO THIẾT KẾ IN ẤN (mặc định `unset` trên Style v1).
     * --------------------------------------------------------------------- */
    'new_sections' => [
        'typography' => [
            'label'  => 'Kiểu chữ (Typography)',
            'fields' => [
                'font_group' => [
                    'label'        => 'Nhóm font chủ đạo',
                    'values'       => ['handwritten', 'brush_script', 'rounded_sans', 'clean_sans', 'classic_serif', 'display_retro', 'calligraphy', 'custom_lettering'],
                    'value_labels' => [
                        'handwritten'      => 'Chữ viết tay',
                        'brush_script'     => 'Chữ cọ (Brush Script)',
                        'rounded_sans'     => 'Không chân bo tròn',
                        'clean_sans'       => 'Không chân hiện đại',
                        'classic_serif'    => 'Có chân cổ điển (Serif)',
                        'display_retro'    => 'Trưng bày / Retro',
                        'calligraphy'      => 'Thư pháp',
                        'custom_lettering' => 'Chữ vẽ / cách điệu riêng',
                    ],
                    'hint' => 'Nhóm phong cách chữ tổng quát. Chọn custom_lettering khi chữ được vẽ riêng (nét kéo dài, biến dạng thành hình, các chữ lồng vào nhau); chỉ chọn nhóm font khi trông như font có sẵn.',
                ],
                'pictorial_elements' => [
                    'label'  => 'Hình ẩn trong chữ',
                    'values' => [],
                    'type'   => 'string_list',
                    'hint'   => 'Hình vật do chính nét chữ tạo thành, gọi đúng tên vật và vị trí (vd: mái cổng cong ở trên cùng). Để null khi không thấy rõ; không ghi nội dung chữ.',
                ],
                'attached_ornaments' => [
                    'label'  => 'Chi tiết đi kèm chữ',
                    'values' => [],
                    'type'   => 'string_list',
                    'hint'   => 'Hình nhỏ vẽ quanh chữ nhưng tách khỏi nét chữ (vd: ngôi sao bốn cánh dưới cùng, đốm lửa hai bên). Để null khi không có.',
                ],
                'decorative_strokes' => [
                    'label'  => 'Nét trang trí của chữ',
                    'values' => [],
                    'type'   => 'string_list',
                    'hint'   => 'Tối đa 5 cụm tiếng Việt ngắn tả phần vẽ thêm gắn liền với chữ (vd: nét ngang tạo mái cổng, đuôi chữ lượn như ngọn lửa); chỉ tả hình dáng, không ghi nội dung chữ.',
                ],
                'letter_effects' => [
                    'label'  => 'Hiệu ứng chữ',
                    'values' => [],
                    'type'   => 'string_list',
                    'hint'   => 'Các hiệu ứng thị giác áp dụng lên chữ (vd: phát sáng viền, đổ bóng, chuyển màu, giả kim loại).',
                ],
                'line_arrangement' => [
                    'label'        => 'Cách xếp dòng',
                    'values'       => ['single_line', 'stacked', 'interlocked', 'shaped'],
                    'value_labels' => [
                        'single_line' => 'Một dòng',
                        'stacked'     => 'Xếp chồng nhiều dòng',
                        'interlocked' => 'Các dòng lồng vào nhau',
                        'shaped'      => 'Xếp theo hình khối',
                    ],
                    'hint' => 'Cách sắp xếp các dòng chữ trong cụm chữ.',
                ],
                'size_hierarchy' => [
                    'label'  => 'Phân cấp cỡ chữ',
                    'values' => [],
                    'hint'   => 'Một câu ngắn tả phần chữ to, phần chữ nhỏ và cách đặt cạnh nhau; không trích nội dung chữ.',
                ],
                'lettering_mood' => [
                    'label'  => 'Cảm xúc của chữ',
                    'values' => [],
                    'type'   => 'string_list',
                    'hint'   => 'Tối đa 4 từ tiếng Việt mô tả cảm xúc của chữ (vd: huyền bí, vui nhộn, trang nghiêm).',
                ],
                'stroke_contrast' => [
                    'label'        => 'Tương phản nét thanh đậm',
                    'values'       => ['low', 'medium', 'high'],
                    'value_labels' => [
                        'low'    => 'Nét đều',
                        'medium' => 'Vừa',
                        'high'   => 'Thanh đậm rõ',
                    ],
                    'hint' => 'Độ chênh lệch giữa nét thanh và nét đậm của chữ.',
                ],
                'diacritic_style' => [
                    'label'        => 'Dấu tiếng Việt',
                    'values'       => ['standard', 'stylized'],
                    'value_labels' => [
                        'standard' => 'Dấu chuẩn',
                        'stylized' => 'Dấu được cách điệu',
                    ],
                    'hint' => 'Phong cách thể hiện dấu tiếng Việt (nếu có).',
                ],
                'weight' => [
                    'label'        => 'Độ đậm nét',
                    'values'       => ['light', 'regular', 'medium', 'bold', 'heavy'],
                    'value_labels' => [
                        'light'   => 'Mảnh',
                        'regular' => 'Vừa (Regular)',
                        'medium'  => 'Hơi đậm',
                        'bold'    => 'Đậm (Bold)',
                        'heavy'   => 'Rất đậm',
                    ],
                    'hint' => 'Độ dày nét chữ chính.',
                ],
                'letter_shape' => [
                    'label'        => 'Hình dáng nét chữ',
                    'values'       => ['rounded', 'geometric', 'organic', 'sharp', 'bouncy'],
                    'value_labels' => [
                        'rounded'   => 'Đầu nét tròn mềm',
                        'geometric' => 'Hình học đều',
                        'organic'   => 'Tự nhiên phóng khoáng',
                        'sharp'     => 'Góc cạnh sắc',
                        'bouncy'    => 'Nhấp nhô vui nhộn',
                    ],
                    'hint' => 'Đặc trưng nét chữ giúp nhận diện cùng phong cách dù khác sản phẩm.',
                ],
                'case_style' => [
                    'label'        => 'Hoa / Thường',
                    'values'       => ['uppercase', 'lowercase', 'title_case', 'mixed'],
                    'value_labels' => [
                        'uppercase'  => 'CHỮ IN HOA',
                        'lowercase'  => 'chữ thường',
                        'title_case' => 'Viết Hoa Đầu Từ',
                        'mixed'      => 'Kết hợp linh hoạt',
                    ],
                    'hint' => 'Cách viết hoa thường cho tiêu đề chính.',
                ],
                'letter_spacing' => [
                    'label'        => 'Giãn chữ',
                    'values'       => ['tight', 'normal', 'wide'],
                    'value_labels' => [
                        'tight'  => 'Khít',
                        'normal' => 'Bình thường',
                        'wide'   => 'Thoáng rộng',
                    ],
                    'hint' => 'Khoảng cách giữa các ký tự.',
                ],
                'path_style' => [
                    'label'        => 'Đường dẫn chữ',
                    'values'       => ['straight', 'arc_up', 'arc_down', 'circle_wrap', 'wavy'],
                    'value_labels' => [
                        'straight'    => 'Thẳng ngang',
                        'arc_up'      => 'Cong vòm lên',
                        'arc_down'    => 'Cong võng xuống',
                        'circle_wrap' => 'Ôm viền tròn',
                        'wavy'        => 'Lượn sóng',
                    ],
                    'hint' => 'Hình dáng đường cơ sở của dòng chữ chính.',
                ],
                'stroke_style' => [
                    'label'        => 'Viền chữ',
                    'values'       => ['none', 'thin_outline', 'thick_sticker', 'double_outline'],
                    'value_labels' => [
                        'none'           => 'Không viền',
                        'thin_outline'   => 'Viền mảnh',
                        'thick_sticker'  => 'Viền trắng dày kiểu sticker',
                        'double_outline' => 'Viền đôi',
                    ],
                    'hint' => 'Hiệu ứng viền quanh chữ.',
                ],
                'roles' => [
                    'label'  => 'Cấu hình chi tiết theo vai trò chữ',
                    'values' => [],
                    'type'   => 'typography_roles',
                    'roles'  => ['brand', 'product_name', 'subtitle', 'hotline', 'body'],
                    'hint'   => 'Từng vai trò có {font_group, weight, letter_shape, case_style, relative_scale, verified_font_id, path_style, stroke_style, shadow_style}.',
                ],
            ],
        ],
        'illustration' => [
            'label'  => 'Minh họa & tạo hình',
            'fields' => [
                'technique' => [
                    'label'        => 'Kỹ thuật vẽ',
                    'values'       => ['none', 'watercolor', 'line_art', 'flat_vector', 'hand_drawn', 'ink_wash', 'chalk_pastel', 'woodcut'],
                    'value_labels' => [
                        'none'         => 'Không minh họa',
                        'watercolor'   => 'Màu nước',
                        'line_art'     => 'Nét mảnh (Line Art)',
                        'flat_vector'  => 'Vector phẳng',
                        'hand_drawn'   => 'Vẽ tay (Sketch)',
                        'ink_wash'     => 'Thủy mặc',
                        'chalk_pastel' => 'Phấn sáp / Pastel',
                        'woodcut'      => 'Khắc gỗ cổ điển',
                    ],
                    'hint' => 'Tách rõ kỹ thuật vẽ với kiểu tạo hình nhân vật.',
                ],
                'stylization' => [
                    'label'        => 'Phong cách tạo hình',
                    'values'       => ['none', 'chibi', 'minimal_stylized', 'semi_realistic', 'realistic', 'cartoon_retro'],
                    'value_labels' => [
                        'none'             => 'Không áp dụng',
                        'chibi'            => 'Chibi dễ thương',
                        'minimal_stylized' => 'Cách điệu tối giản',
                        'semi_realistic'   => 'Bán tả thực',
                        'realistic'        => 'Tả thực',
                        'cartoon_retro'    => 'Hoạt hình retro',
                    ],
                    'hint' => 'Mức độ cách điệu hình khối và tỷ lệ.',
                ],
                'stroke_width' => [
                    'label'        => 'Độ dày nét vẽ',
                    'values'       => ['none', 'hairline', 'thin', 'medium', 'bold'],
                    'value_labels' => [
                        'none'     => 'Không viền nét',
                        'hairline' => 'Rất mảnh',
                        'thin'     => 'Mảnh',
                        'medium'   => 'Vừa',
                        'bold'     => 'Đậm rõ',
                    ],
                    'hint' => 'Độ dày đường viền minh họa (quan trọng với in lụa 1 màu).',
                ],
                'stroke_variation' => [
                    'label'        => 'Độ biến thiên nét',
                    'values'       => ['uniform', 'tapered', 'rough_brush'],
                    'value_labels' => [
                        'uniform'     => 'Đều nét (Vector)',
                        'tapered'     => 'Thanh đậm mượt',
                        'rough_brush' => 'Xước nhẹ đầu cọ',
                    ],
                    'hint' => 'Tính chất biến thiên của nét cọ.',
                ],
                'fill_style' => [
                    'label'        => 'Kiểu tô màu',
                    'values'       => ['none', 'solid_flat', 'watercolor_wash', 'soft_gradient', 'hatching', 'textured_fill'],
                    'value_labels' => [
                        'none'            => 'Không tô màu (chỉ nét)',
                        'solid_flat'      => 'Mảng đặc phẳng',
                        'watercolor_wash' => 'Loang màu nước',
                        'soft_gradient'   => 'Chuyển sắc mềm',
                        'hatching'        => 'Gạch bóng (Hatching)',
                        'textured_fill'   => 'Tô có vân hạt',
                    ],
                    'hint' => 'Cách đổ mảng màu trong minh họa.',
                ],
                'detail_level' => [
                    'label'        => 'Mức độ chi tiết nét vẽ',
                    'values'       => ['minimal', 'balanced', 'rich'],
                    'value_labels' => [
                        'minimal'  => 'Tối giản',
                        'balanced' => 'Cân bằng',
                        'rich'     => 'Chi tiết cao',
                    ],
                    'hint' => 'Lượng chi tiết trên mỗi hình minh họa.',
                ],
                'head_body_ratio' => [
                    'label'  => 'Tỷ lệ đầu / thân (nếu có nhân vật)',
                    'values' => [],
                    'type'   => 'string',
                    'hint'   => 'Ví dụ: 1:1.5 (chibi), 1:2, hoặc null nếu không có nhân vật.',
                ],
                'stroke_color' => [
                    'label'  => 'Màu nét chính (#RRGGBB)',
                    'values' => [],
                    'type'   => 'hex',
                    'hint'   => 'Mã màu nét vẽ chủ đạo nếu có.',
                ],
            ],
        ],
        'decoration' => [
            'label'  => 'Họa tiết & trang trí',
            'fields' => [
                'disable_all' => [
                    'label'  => 'Tắt toàn bộ họa tiết phụ',
                    'values' => [],
                    'type'   => 'boolean',
                    'hint'   => 'Bật để giữ bố cục sạch tuyệt đối, không tự thêm họa tiết lấp chỗ trống.',
                ],
                'density' => [
                    'label'        => 'Mật độ họa tiết',
                    'values'       => ['none', 'sparse', 'balanced', 'dense'],
                    'value_labels' => [
                        'none'     => 'Không có',
                        'sparse'   => 'Thưa thoáng',
                        'balanced' => 'Vừa phải',
                        'dense'    => 'Dày đặc',
                    ],
                    'hint' => 'Số lượng họa tiết trang trí xung quanh chủ thể.',
                ],
                'scale_ratio' => [
                    'label'        => 'Tỷ lệ kích thước họa tiết',
                    'values'       => ['tiny', 'small', 'medium', 'large'],
                    'value_labels' => [
                        'tiny'   => 'Rất nhỏ (điểm xuyết)',
                        'small'  => 'Nhỏ',
                        'medium' => 'Trung bình',
                        'large'  => 'Lớn nổi bật',
                    ],
                    'hint' => 'Kích thước tương đối của họa tiết so với chủ thể.',
                ],
                'placement' => [
                    'label'        => 'Vị trí đặt họa tiết',
                    'values'       => ['around_subject', 'corners', 'border', 'background_pattern', 'scattered'],
                    'value_labels' => [
                        'around_subject'     => 'Quanh chủ thể',
                        'corners'            => 'Bốn góc',
                        'border'             => 'Dọc viền khung',
                        'background_pattern' => 'Lặp trên nền',
                        'scattered'          => 'Rải nhẹ ngẫu nhiên',
                    ],
                    'hint' => 'Khu vực phân bổ họa tiết phụ.',
                ],
                'repeat_mode' => [
                    'label' => 'Cách lặp',
                    'values' => ['single', 'scattered', 'border_repeat', 'tile_pattern', 'mirrored'],
                    'value_labels' => [
                        'single' => 'Đơn lẻ',
                        'scattered' => 'Rải rác',
                        'border_repeat' => 'Lặp dọc viền',
                        'tile_pattern' => 'Lặp theo ô',
                        'mirrored' => 'Đối xứng qua gương',
                    ],
                    'hint' => 'Cách một họa tiết phụ được lặp lại, chọn single khi chỉ xuất hiện một lần.',
                ],
                'motif_groups' => [
                    'label'  => 'Nhóm họa tiết',
                    'values' => [],
                    'type'   => 'string_list',
                    'hint'   => 'Vd: floral, leaves, sparkles, water_splash, tet_blossom, clouds, dots.',
                ],
                'allowed_motifs' => [
                    'label'  => 'Họa tiết được phép',
                    'values' => [],
                    'type'   => 'string_list',
                    'hint'   => 'Danh sách họa tiết cho phép dùng linh hoạt.',
                ],
                'required_motifs' => [
                    'label'  => 'Họa tiết bắt buộc',
                    'values' => [],
                    'type'   => 'string_list',
                    'hint'   => 'Các họa tiết phải có (nếu trùng excluded_motifs sẽ báo xung đột).',
                ],
                'excluded_motifs' => [
                    'label'  => 'Họa tiết loại trừ',
                    'values' => [],
                    'type'   => 'string_list',
                    'hint'   => 'Ví dụ: trái tim, dấu bắn nước (bị cấm cho bản phối hiện tại).',
                ],
            ],
        ],
    ],

    /* ---------------------------------------------------------------------
     * 6 PRESET LOẠI THIẾT KẾ (chỉ điều khiển thứ tự & ẩn/hiện, KHÔNG xóa dữ liệu).
     * --------------------------------------------------------------------- */
    'design_type_presets' => [
        'print_label' => [
            'label'               => 'Tem nhãn 2D',
            'is_flat_2d'          => true,
            'prompt_strip_camera' => true,
            'open_sections'       => ['composition', 'typography', 'color_mood', 'illustration', 'environment', 'decoration'],
            'optional_sections'   => ['camera', 'lighting'],
            'hidden_fields'       => [
                'composition.depth_of_field',
                'composition.camera_angle',
                'camera.lens_type',
                'camera.photography_style',
                'camera.perspective',
            ],
        ],
        'logo' => [
            'label'               => 'Logo / Biểu tượng',
            'is_flat_2d'          => true,
            'prompt_strip_camera' => true,
            'open_sections'       => ['typography', 'illustration', 'composition', 'color_mood'],
            'optional_sections'   => ['environment', 'decoration'],
            'hidden_fields'       => [
                'composition.depth_of_field',
                'composition.camera_angle',
                'camera.lens_type',
                'camera.photography_style',
                'camera.perspective',
                'environment.atmosphere',
            ],
        ],
        'cup_screen_print' => [
            'label'               => 'In lụa ly',
            'is_flat_2d'          => true,
            'prompt_strip_camera' => true,
            'open_sections'       => ['composition', 'typography', 'illustration', 'color_mood'],
            'optional_sections'   => ['decoration', 'environment'],
            'hidden_fields'       => [
                'composition.depth_of_field',
                'composition.camera_angle',
                'camera.lens_type',
                'camera.photography_style',
                'camera.perspective',
                'lighting.key_light',
                'environment.atmosphere',
            ],
        ],
        'illustration' => [
            'label'               => 'Minh họa / Tạo hình',
            'is_flat_2d'          => true,
            'prompt_strip_camera' => true,
            'open_sections'       => ['illustration', 'color_mood', 'camera', 'composition'],
            'optional_sections'   => ['typography', 'environment', 'decoration', 'lighting'],
            'hidden_fields'       => [
                'camera.lens_type',
                'camera.photography_style',
            ],
        ],
        'packaging_menu' => [
            'label'               => 'Bao bì / Menu',
            'is_flat_2d'          => true,
            'prompt_strip_camera' => true,
            'open_sections'       => ['composition', 'typography', 'color_mood', 'environment', 'decoration'],
            'optional_sections'   => ['illustration', 'camera', 'lighting'],
            'hidden_fields'       => [
                'composition.depth_of_field',
                'camera.lens_type',
                'camera.photography_style',
            ],
        ],
        'product_photo' => [
            'label'               => 'Ảnh sản phẩm / Mockup',
            'is_flat_2d'          => false,
            'prompt_strip_camera' => false,
            'open_sections'       => ['composition', 'camera', 'lighting', 'environment', 'color_mood'],
            'optional_sections'   => ['typography', 'illustration', 'decoration'],
            'hidden_fields'       => [],
        ],
    ],

    /* ---------------------------------------------------------------------
     * VAI TRÒ QUY TẮC CHỦ THỂ (`subject_rules.roles` — ĐỘC LẬP, không phải DNA thứ 9).
     * --------------------------------------------------------------------- */
    'subject_rule_roles' => [
        'logo' => [
            'label'         => 'Logo thương hiệu',
            'allow_replace' => false,
            'allow_crop'    => false,
            'allow_recolor' => false,
            'preserve_ratio'=> true,
        ],
        'product' => [
            'label'         => 'Sản phẩm chính',
            'allow_replace' => true,
            'allow_crop'    => true,
            'allow_recolor' => false,
            'preserve_ratio'=> true,
        ],
        'mascot' => [
            'label'         => 'Nhân vật / Mascot',
            'allow_replace' => true,
            'allow_crop'    => false,
            'allow_recolor' => true,
            'preserve_ratio'=> true,
        ],
        'hero_artwork' => [
            'label'         => 'Hình minh họa chính',
            'allow_replace' => true,
            'allow_crop'    => true,
            'allow_recolor' => true,
            'preserve_ratio'=> true,
        ],
    ],
];
