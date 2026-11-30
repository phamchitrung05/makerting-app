<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Định nghĩa chi tiết 5 phân vùng DNA ảnh (VisualStyle).
 * =====================================================================
 *
 * Khai báo toàn bộ field của 5 nhóm DNA (`composition`, `camera`,
 * `lighting`, `environment`, `color_mood`) gồm: nhãn tiếng Việt (`label`),
 * danh sách enum cho phép (`values`), nhãn hiển thị (`value_labels`) và
 * mô tả gợi ý cho JSON Schema (`hint`).
 *
 * Tự động nạp bởi `ModuleServiceProvider::registerConfig()` vào khóa
 * `config('visualstyle.dna_field')`. Code đọc thống nhất qua
 * `VisualPromptPack::dnaFields()` / `VisualPromptPack::dict('dna_fields')`.
 * =====================================================================
 */

return [
    'composition' => [
        'label' => 'Bố cục mặc định',
        'fields' => [
            'camera_angle' => [
                'label'        => 'Góc máy mặc định',
                'values'       => ['low_angle', 'eye_level', 'high_angle', 'overhead', 'dutch_angle', 'macro'],
                'value_labels' => [
                    'low_angle'   => 'Góc thấp (Low angle)',
                    'eye_level'   => 'Ngang tầm mắt (Eye level)',
                    'high_angle'  => 'Góc cao (High angle)',
                    'overhead'    => 'Từ trên xuống (Overhead)',
                    'dutch_angle' => 'Góc nghiêng (Dutch angle)',
                    'macro'       => 'Siêu cận (Macro)',
                ],
                'hint'         => 'low_angle: chụp từ thấp nâng chủ thể | eye_level: ngang mắt | overhead: từ trên xuống | dutch_angle: nghiêng tạo căng thẳng',
            ],
            'framing_rule' => [
                'label'        => 'Quy tắc khung hình',
                'values'       => ['rule_of_thirds', 'golden_ratio', 'centered', 'diagonal', 'frame_within_frame'],
                'value_labels' => [
                    'rule_of_thirds'     => 'Quy tắc 1/3',
                    'golden_ratio'       => 'Tỷ lệ vàng',
                    'centered'           => 'Đối xứng trung tâm',
                    'diagonal'           => 'Đường chéo dẫn mắt',
                    'frame_within_frame' => 'Khung lồng khung',
                ],
                'hint'         => 'rule_of_thirds: chủ thể ở 1/3 khung | centered: đối xứng tâm | frame_within_frame: có khung lồng khung',
            ],
            'depth_of_field' => [
                'label'        => 'Độ sâu trường ảnh',
                'values'       => ['shallow_dof', 'deep', 'bokeh', 'tilt_shift'],
                'value_labels' => [
                    'shallow_dof' => 'Xóa phông (Shallow DOF)',
                    'deep'        => 'Sắc nét toàn khung',
                    'bokeh'       => 'Bokeh hậu cảnh',
                    'tilt_shift'  => 'Thu nhỏ (Tilt-shift)',
                ],
                'hint'         => 'shallow_dof: xóa phông hậu cảnh | deep: sắc nét toàn khung | bokeh: vòng tròn sáng hậu cảnh',
            ],
            'negative_space' => [
                'label'        => 'Khoảng trống bố cục',
                'values'       => ['tight', 'balanced', 'generous'],
                'value_labels' => [
                    'tight'    => 'Chặt / đầy khung hình',
                    'balanced' => 'Cân bằng',
                    'generous' => 'Thoáng rộng (chừa chỗ chữ)',
                ],
                'hint'         => 'tight: chủ thể chiếm gần kín khung | balanced: khoảng thở vừa phải | generous: nhiều khoảng trống sạch để đặt chữ tiêu đề',
            ],
        ],
    ],
    'camera' => [
        'label' => 'Ống kính & Chất ảnh',
        'fields' => [
            'lens_type' => [
                'label'        => 'Ống kính / Tiêu cự',
                'values'       => ['24mm', '35mm', '50mm', '85mm', '135mm', 'macro', 'fisheye', 'none'],
                'value_labels' => [
                    '24mm'    => '24mm (Góc rộng)',
                    '35mm'    => '35mm (Tự nhiên)',
                    '50mm'    => '50mm (Tiêu chuẩn)',
                    '85mm'    => '85mm (Chân dung)',
                    '135mm'   => '135mm (Tele nén nền)',
                    'macro'   => 'Ống kính Macro',
                    'fisheye' => 'Ống kính Fisheye',
                    'none'    => 'Không áp dụng (đồ họa/2D)',
                ],
                'hint'         => '35mm: nhìn tự nhiên | 85mm: chân dung nén hậu cảnh | macro: siêu gần | none: dùng cho đồ họa 2D/minh họa không có ống kính quang học',
            ],
            'shot_medium' => [
                'label'        => 'Chất liệu ảnh',
                'values'       => ['photograph', 'digital', 'film', 'editorial', '3d_render', 'illustration'],
                'value_labels' => [
                    'photograph'   => 'Ảnh chụp thật',
                    'digital'      => 'Kỹ thuật số (Digital)',
                    'film'         => 'Phim analog có hạt',
                    'editorial'    => 'Ảnh tạp chí (Editorial)',
                    '3d_render'    => 'Đồ họa 3D (3D Render)',
                    'illustration' => 'Minh họa 2D (Illustration)',
                ],
                'hint'         => 'photograph: ảnh thật | film: giấy ảnh analog hạt | editorial: ảnh tạp chí | 3d_render: dựng hình 3D | illustration: vẽ minh họa 2D',
            ],
            'photography_style' => [
                'label'        => 'Thể loại nhiếp ảnh',
                'values'       => ['travel_heritage', 'street_documentary', 'architectural', 'commercial_product', 'fashion_editorial', 'lifestyle_candid', 'portrait_art', 'landscape_nature', 'fine_art'],
                'value_labels' => [
                    'travel_heritage'    => 'Du lịch & Di sản cổ kính',
                    'street_documentary' => 'Đường phố / Đời thường',
                    'architectural'      => 'Kiến trúc & Không gian',
                    'commercial_product' => 'Thương mại & Sản phẩm',
                    'fashion_editorial'  => 'Thời trang tạp chí (Editorial)',
                    'lifestyle_candid'   => 'Đời sống tự nhiên (Lifestyle)',
                    'portrait_art'       => 'Chân dung nghệ thuật',
                    'landscape_nature'   => 'Phong cảnh thiên nhiên',
                    'fine_art'           => 'Nghệ thuật tạo hình (Fine Art)',
                ],
                'hint'         => 'travel_heritage: phố cổ/di sản/du lịch văn hóa | street_documentary: đời thường phố xá | architectural: công trình kiến trúc | commercial_product: chụp sản phẩm quảng cáo | fashion_editorial: thời trang tạp chí',
            ],
            'perspective' => [
                'label'        => 'Khoảng cách chụp mặc định',
                'values'       => ['extreme_close_up', 'close_up', 'medium', 'wide', 'extreme_wide'],
                'value_labels' => [
                    'extreme_close_up' => 'Siêu cận cảnh',
                    'close_up'         => 'Cận cảnh',
                    'medium'           => 'Trung cảnh',
                    'wide'             => 'Toàn cảnh',
                    'extreme_wide'     => 'Đại cảnh',
                ],
                'hint'         => 'close_up: chi tiết khuôn mặt/sản phẩm | wide: toàn cảnh bối cảnh',
            ],
        ],
    ],
    'lighting' => [
        'label' => 'Ánh sáng',
        'fields' => [
            'tone' => [
                'label'        => 'Tông ánh sáng',
                'values'       => ['warm_golden', 'moody_cinematic', 'neon', 'studio_clean', 'soft_diffused', 'high_key', 'low_key'],
                'value_labels' => [
                    'warm_golden'     => 'Vàng ấm giờ vàng',
                    'moody_cinematic' => 'Điện ảnh trầm',
                    'neon'            => 'Neon / Công nghệ',
                    'studio_clean'    => 'Studio sắc nét',
                    'soft_diffused'   => 'Khuếch tán dịu nhẹ',
                    'high_key'        => 'Sáng cao (High-key)',
                    'low_key'         => 'Tối sâu (Low-key)',
                ],
                'hint'         => 'warm_golden: vàng ấm giờ hoàng hôn | moody_cinematic: u tối điện ảnh | studio_clean: sạch phòng thu',
            ],
            'key_light' => [
                'label'        => 'Nguồn sáng chính',
                'values'       => ['rim_light', 'backlight', 'softbox', 'natural', 'split_light', 'rembrandt'],
                'value_labels' => [
                    'rim_light'   => 'Ánh sáng viền (Rim light)',
                    'backlight'   => 'Ngược sáng (Backlight)',
                    'softbox'     => 'Softbox khuếch tán đều',
                    'natural'     => 'Ánh sáng tự nhiên',
                    'split_light' => 'Ánh sáng chia đôi',
                    'rembrandt'   => 'Ánh sáng Rembrandt',
                ],
                'hint'         => 'rim_light: viền sáng tách chủ thể | backlight: ngược sáng | softbox: khuếch tán đều',
            ],
            'shadow_style' => [
                'label'        => 'Kiểu bóng đổ',
                'values'       => ['soft', 'hard_dramatic', 'minimal', 'long_cast'],
                'value_labels' => [
                    'soft'          => 'Bóng mềm dịu',
                    'hard_dramatic' => 'Bóng sắc nét kịch tính',
                    'minimal'       => 'Ít bóng / phẳng sáng',
                    'long_cast'     => 'Bóng đổ dài',
                ],
                'hint'         => 'soft: chuyển bóng mượt nhẹ | hard_dramatic: ranh giới bóng gắt tương phản mạnh | minimal: ánh sáng phẳng ít bóng | long_cast: bóng kéo dài tạo chiều sâu',
            ],
        ],
    ],
    'environment' => [
        'label' => 'Bối cảnh',
        'fields' => [
            'setting' => [
                'label'        => 'Môi trường bối cảnh',
                'values'       => ['studio', 'outdoor', 'interior', 'abstract', 'urban', 'heritage', 'nature'],
                'value_labels' => [
                    'studio'   => 'Phòng thu (Studio)',
                    'outdoor'  => 'Ngoài trời',
                    'interior' => 'Trong nhà',
                    'abstract' => 'Trừu tượng',
                    'urban'    => 'Đô thị / Phố hiện đại',
                    'heritage' => 'Phố cổ / Di sản',
                    'nature'   => 'Thiên nhiên',
                ],
                'hint'         => 'studio: nền phẳng kiểm soát | urban: phố thị hiện đại | heritage: phố cổ, kiến trúc di sản cổ kính | outdoor: ngoài trời | interior: trong nhà',
            ],
            'backdrop' => [
                'label'   => 'Mô tả hậu cảnh',
                'values'  => [], // chuỗi tự do — mô tả của analyzer
                'hint'    => 'mô tả nền phía sau chủ thể (màu sắc, vật thể, không gian)',
            ],
            'atmosphere' => [
                'label'        => 'Bầu không khí',
                'values'       => ['volumetric_fog', 'haze', 'clean', 'smoke', 'dust_particles', 'rain'],
                'value_labels' => [
                    'volumetric_fog' => 'Sương khối tia sáng',
                    'haze'           => 'Sương mờ nhẹ',
                    'clean'          => 'Trong trẻo',
                    'smoke'          => 'Khói nghệ thuật',
                    'dust_particles' => 'Hạt bụi bắt sáng',
                    'rain'           => 'Mưa / Bề mặt ướt',
                ],
                'hint'         => 'volumetric_fog: sương khối có tia sáng | clean: không khí trong trẻo',
            ],
        ],
    ],
    'color_mood' => [
        'label' => 'Màu sắc & Hơi hướng ảnh',
        'fields' => [
            'palette_hex' => [
                'label'   => 'Bảng màu',
                'values'  => [], // mảng mã hex ['#...', ...] 3–6 màu
                'hint'    => '3–6 mã màu chủ đạo dạng #RRGGBB trích từ ảnh',
            ],
            'temperature' => [
                'label'        => 'Nhiệt độ màu',
                'values'       => ['warm', 'cool', 'neutral'],
                'value_labels' => [
                    'warm'    => 'Tông ấm',
                    'cool'    => 'Tông lạnh',
                    'neutral' => 'Trung tính',
                ],
                'hint'         => 'warm: vàng/cam | cool: xanh/lam | neutral: cân bằng',
            ],
            'contrast' => [
                'label'        => 'Độ tương phản',
                'values'       => ['high', 'low', 'muted'],
                'value_labels' => [
                    'high'  => 'Tương phản cao',
                    'low'   => 'Tương phản thấp',
                    'muted' => 'Dịu / Muted',
                ],
                'hint'         => 'high: tương phản gắt nổi bật | muted: dịu, xám trung tính',
            ],
            'grade' => [
                'label'        => 'Grade màu',
                'values'       => ['teal_orange', 'desaturated', 'vivid', 'pastel', 'monochrome', 'sepia'],
                'value_labels' => [
                    'teal_orange' => 'Xanh cam điện ảnh',
                    'desaturated' => 'Giảm bão hòa',
                    'vivid'       => 'Rực rỡ sống động',
                    'pastel'      => 'Pastel dịu nhẹ',
                    'monochrome'  => 'Đơn sắc (Monochrome)',
                    'sepia'       => 'Nâu cổ điển (Sepia)',
                ],
                'hint'         => 'teal_orange: xanh cam điện ảnh | desaturated: bão hòa thấp | vivid: rực rỡ',
            ],
            'color_aesthetic' => [
                'label'        => 'Hơi hướng màu ảnh',
                'values'       => ['ancient_nostalgic', 'vintage_film', 'earthy_rustic', 'cinematic_moody', 'modern_crisp', 'airy_pastel', 'cyber_neon', 'classic_mono'],
                'value_labels' => [
                    'ancient_nostalgic' => 'Cổ kính / Hoài niệm (Á Đông)',
                    'vintage_film'      => 'Phim cổ điển (Vintage film)',
                    'earthy_rustic'     => 'Tông đất / Mộc mạc rêu phong',
                    'cinematic_moody'   => 'Điện ảnh trầm / Đêm sâu',
                    'modern_crisp'      => 'Hiện đại sắc nét / Thương mại',
                    'airy_pastel'       => 'Nhẹ nhàng trong trẻo (Pastel)',
                    'cyber_neon'        => 'Đêm đô thị / Neon rực rỡ',
                    'classic_mono'      => 'Đen trắng nghệ thuật cổ điển',
                ],
                'hint'         => 'ancient_nostalgic: phố cổ đèn lồng/tường vàng cũ/cổ kính hoài niệm | vintage_film: màu phim analog cổ điển | earthy_rustic: mộc mạc tông đất | cinematic_moody: điện ảnh đêm sâu | modern_crisp: sạch sắc nét hiện đại',
            ],
        ],
    ],
];
