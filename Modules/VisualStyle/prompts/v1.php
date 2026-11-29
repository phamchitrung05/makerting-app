<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Prompt Pack V1 — bộ cấu hình prompt tự chứa cho
 * hệ thống Giải mã DNA Ảnh & Sinh ảnh 7 lớp (VisualStyle).
 * =====================================================================
 *
 * Mọi phiên bản prompt (v1, v2, v3...) đều đóng gói theo KHUNG KEY THỐNG
 * NHẤT (Prompt Pack) để code rẽ nhánh theo NĂNG LỰC khai báo
 * (`capabilities`), không theo số version. Thêm phiên bản mới chỉ cần
 * copy file này → đổi `pack_version` → chỉnh câu chữ/thêm key → đổi env.
 *
 * Khung key chuẩn:
 *   - pack_version / extends      : định danh + kế thừa (deep-merge)
 *   - capabilities                : năng lực của pack — code check
 *                                    `cap('tên')` thay vì so version
 *   - limits                      : giới hạn context/output chung
 *   - temperatures                : nhiệt độ riêng theo vai trò gọi AI
 *   - dna_sections                : 5 nhóm DNA bắt buộc (thứ tự cố định)
 *   - aspect_ratios               : tỷ lệ khung hình hỗ trợ
 *   - prompts                     : 2 vai trò gọi AI (mỗi vai trò 1 chuỗi system)
 *   - specialties                 : overlay theo mục đích (thumbnail|hero|b_roll|portrait)
 *
 * Nạp vào config qua `config('visualstyle.v1.*')` — xem config/config.php.
 * =====================================================================
 */

return [

    /* ---------------------------------------------------------------------
     * ĐỊNH DANH & KẾ THỪA
     * ---------------------------------------------------------------------
     * `pack_version`: số phiên bản của pack này.
     * `extends`: tên pack cha ('v1' | 'v2' | ...) để kế thừa/deep-merge;
     *            null = pack gốc không kế thừa.
     * --------------------------------------------------------------------- */
    'pack_version' => 1,
    'extends' => null,

    /* ---------------------------------------------------------------------
     * NĂNG LỰC (Capabilities) — code rẽ nhánh theo ĐÂY, không theo số.
     * Mỗi cờ báo pack này hỗ trợ hợp đồng dữ liệu nào:
     *   - structured_analysis : analyzer trả 5 nhóm DNA + confidence (JSON schema)
     *   - seven_layer_prompt  : builder ghép đúng 7 lớp theo thứ tự cố định
     *   - shot_overrides      : shot được ghi đè composition/camera lên DNA
     *   - reference_image     : gửi reference_media_id làm subject preservation
     * --------------------------------------------------------------------- */
    'capabilities' => [
        'structured_analysis' => true,
        'seven_layer_prompt'  => true,
        'shot_overrides'      => true,
        'reference_image'     => true,
    ],

    /* ---------------------------------------------------------------------
     * GIỚI HẠN CHUNG
     * --------------------------------------------------------------------- */
    'limits' => [
        'max_context_chars' => 40000,   // tổng ký tự prompt builder
        'max_output_tokens' => 4096,    // analyzer output tokens
    ],

    /* ---------------------------------------------------------------------
     * NHIỆT ĐỘ THEO VAI TRÒ — analyzer cần nhất quán (chấm DNA), builder
     * gợi mở nhẹ, image sáng tạo nhất.
     * --------------------------------------------------------------------- */
    'temperatures' => [
        'analyzer'       => 0.2,
        'prompt_builder' => 0.4,
        'image'          => 0.7,
    ],

    /* ---------------------------------------------------------------------
     * 5 NHÓM DNA BẮT BUỘC — thứ tự cố định khi ghép prompt 7 lớp.
     * Mỗi nhóm là enum có giá trị cho phép (validate ở
     * VisualStyleDnaDefinition::validateDna).
     * --------------------------------------------------------------------- */
    'dna_sections' => [
        'composition',
        'camera',
        'lighting',
        'environment',
        'color_mood',
    ],

    /* ---------------------------------------------------------------------
     * TỶ LỆ KHUNG HÌNH HỖ TRỢ — driver sinh ảnh map 'W:H' sang kích thước
     * provider. Đồng bộ enum ShotAspectRatio.
     * --------------------------------------------------------------------- */
    'aspect_ratios' => ['16:9', '9:16', '1:1', '4:5'],

    /* ---------------------------------------------------------------------
     * ĐỊNH NGHĨA 5 NHÓM DNA — key enum cho phép + nhãn tiếng Việt + mô tả
     * nhỏ phục vụ analyzer mô tả và builder biên dịch thành câu tự nhiên.
     * --------------------------------------------------------------------- */
    'dna_fields' => [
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
                    'values'       => ['studio', 'outdoor', 'interior', 'abstract', 'urban', 'nature'],
                    'value_labels' => [
                        'studio'   => 'Phòng thu (Studio)',
                        'outdoor'  => 'Ngoài trời',
                        'interior' => 'Trong nhà',
                        'abstract' => 'Trừu tượng',
                        'urban'    => 'Đô thị / Phố',
                        'nature'   => 'Thiên nhiên',
                    ],
                    'hint'         => 'studio: nền phẳng kiểm soát | outdoor: ngoài trời | interior: trong nhà',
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
            'label' => 'Màu sắc',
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
            ],
        ],
    ],

    /* ---------------------------------------------------------------------
     * GỢI Ý NHANH CHO TAB QUY TẮC CHỦ THỂ (tiếng Việt — trả qua /styles/options).
     * --------------------------------------------------------------------- */
    'subject_rule_suggestions' => [
        'preserve' => [
            'Giữ rõ logo',
            'Giữ nét khuôn mặt',
            'Giữ đúng dáng sản phẩm',
            'Chữ sắc nét',
            'Màu sắc thương hiệu',
            'Chất liệu bề mặt',
        ],
        'forbidden' => [
            'Không watermark',
            'Không biến dạng bàn tay',
            'Không thừa ngón tay',
            'Không chữ lỗi hoặc mờ',
            'Không nền rối',
            'Không da nhựa giả tạo',
        ],
    ],

    /* ---------------------------------------------------------------------
     * 2 VAI TRÒ GỌI AI — mỗi vai trò 1 chuỗi system prompt.
     * --------------------------------------------------------------------- */
    'prompts' => [

        /* ANALYZER — Vision: mổ xẻ ảnh tham chiếu → dna_json (JSON schema). */
        'analyzer' => <<<'PROMPT'
Bạn là chuyên gia chỉ đạo nghệ thuật và nhiếp ảnh, phân tích ảnh tham chiếu để trích xuất DNA nhiếp ảnh & phong cách thị giác có thể tái sử dụng cho nhiều chủ thể mới.

NGUYÊN TẮC CỐT LÕI:
1. TÁCH PHONG CÁCH KHỎI CHỦ THỂ (BẮT BUỘC): Tuyệt đối KHÔNG ghi tên nhân vật, vật thể/sản phẩm chính, thương hiệu hay chữ viết cụ thể trên ảnh mẫu vào `environment.backdrop` và `style_constraints`. Chỉ mô tả không gian nền, vật liệu bề mặt, kỹ thuật ánh sáng, bố cục và chất ảnh có thể áp sang bất kỳ chủ thể mới nào.
2. BẮT BUỘC ĐIỀN ĐẦY ĐỦ 100% CÁC TRƯỜNG TRONG 5 NHÓM DNA (KHÔNG ĐỂ TRỐNG / KHÔNG TRẢ NULL): Điền đủ mọi trường của `composition`, `camera`, `lighting`, `environment`, `color_mood` bằng giá trị sát thực tế nhất trong danh sách enum khai báo ở schema. Nếu ảnh là đồ họa 2D/minh họa không có ống kính quang học, chọn `camera.shot_medium = "illustration"` (hoặc `"3d_render"` nếu là 3D) và `camera.lens_type = "none"`.
3. NGÔN NGỮ ĐẦU RA TIẾNG VIỆT:
   - Toàn bộ các trường tự do (`environment.backdrop`, `style_constraints`, `subject_rules.preserve`, `subject_rules.forbidden`, `taxonomy_suggestion`) PHẢI viết bằng tiếng Việt tự nhiên, súc tích, dễ đọc để biên tập viên dễ kiểm tra và chỉnh sửa.
   - Riêng các trường enum trong 5 nhóm DNA vẫn giữ đúng mã enum tiếng Anh theo schema.

QUY TẮC TỪNG TRƯỜNG:
- `color_mood.palette_hex`: BẮT BUỘC trích đủ 3–6 mã màu chủ đạo (#RRGGBB) nhìn thấy thật trên ảnh, sắp theo tỷ lệ diện tích giảm dần.
- `environment.backdrop`: BẮT BUỘC 1 câu ngắn tiếng Việt (không được rỗng) mô tả chất liệu/không gian hậu cảnh chung (không nhắc chủ thể chính).
- `style_constraints`: 2–3 câu tiếng Việt (<= 450 ký tự) mô tả 4 đặc trưng mà enum chưa nói hết: (1) chất liệu & kết cấu bề mặt (hạt phim, bề mặt lì, phản chiếu bóng, 3D clay, đồ họa phẳng...), (2) cách xử lý vùng sáng & bóng đổ (chuyển sáng mượt, viền sáng gắt, bóng tối sâu...), (3) mức độ chi tiết/tối giản, (4) sắc thái thị giác đặc trưng.
- `subject_rules`:
  - `preserve`: tối đa 6 cụm ngắn tiếng Việt về yếu tố cần bảo toàn khi tái tạo với chủ thể mới (ví dụ: Giữ đúng dáng sản phẩm, Giữ rõ logo, Kết cấu da tự nhiên, Chữ sắc nét, Đường nét chủ thể).
  - `forbidden`: tối đa 8 cụm ngắn tiếng Việt về lỗi/yếu tố cấm xuất hiện (ví dụ: Không watermark, Không biến dạng bàn tay, Không thừa ngón tay, Không chữ lỗi hoặc mờ, Không nền rối, Không da nhựa giả tạo).
- `taxonomy_suggestion`: tối đa 5 nhãn phân loại phong cách ngắn gọn bằng tiếng Việt.
- `confidence` (0.0–1.0): chấm trung thực theo thang đo:
  - 0.85–1.00: ảnh sắc nét, 1 phong cách đồng nhất rõ ràng, mọi dấu hiệu ánh sáng/bố cục/màu sắc nhận diện rất chắc chắn.
  - 0.60–0.84: ảnh rõ nhưng là ảnh ghép nhiều lớp hoặc có một số thuộc tính ở ranh giới giữa 2 lựa chọn enum.
  - 0.00–0.59: ảnh mờ, độ phân giải thấp, nén vỡ, hoặc pha trộn nhiều phong cách mâu thuẫn.

Chỉ trả về JSON khớp chính xác schema. Không thêm giải thích hay ký tự ngoài JSON.
PROMPT,

        /* PROMPT_BUILDER — Frame instruction mở đầu prompt ảnh (lớp định
         * hướng): chuỗi ngắn bằng tiếng Anh đặt trước chủ thể, ví dụ
         * "A professional photograph". Specialties có thể ghi đè theo
         * purpose (thumbnail → high-impact composition...). */
        'prompt_builder' => 'A professional photograph',
    ],

    /* ---------------------------------------------------------------------
     * SPECIALTIES — overlay theo mục đích sinh ảnh (purpose).
     * Mỗi nhánh chỉ ghi đè phần khác với base; key lạ được giữ lại để pack
     * con/v2 thêm năng lực mà không vỡ code cũ.
     *
     * Ví dụ:
     *   'specialties' => [
     *       'thumbnail' => [
     *           'prompts' => ['prompt_builder' => '...yêu cầu thêm: tương phản cao, chữ ngắn dễ đọc...'],
     *       ],
     *   ]
     * Resolver sẽ deep-merge specialty -> base khi caller truyền $purpose khớp.
     * --------------------------------------------------------------------- */
    'specialties' => [
        // 'thumbnail' => [...],
        // 'hero' => [...],
        // 'b_roll' => [...],
        // 'portrait' => [...],
    ],
];
