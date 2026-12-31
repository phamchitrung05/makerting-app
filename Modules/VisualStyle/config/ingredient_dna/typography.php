<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Danh mục DNA riêng của ngăn chất liệu Kiểu chữ
 * (`config('visualstyle.ingredient_dna.typography')`).
 * =====================================================================
 *
 * Mỗi trường khai báo tại đúng một chỗ; schema gửi AI, bước chuẩn hóa, cầu
 * nối sang 8 nhóm DNA và giao diện đều đọc từ đây:
 * - `label` / `value_labels`: nhãn tiếng Việt.
 * - `type`: `enum`, `enum_list`, `string_list`, `text`, `boolean`.
 * - `max_items`: số phần tử tối đa của trường dạng danh sách.
 * - `hint`: hướng dẫn AI cách điền.
 * - `maps_to`: trường nhận trong 8 nhóm DNA (`nhóm.trường`); `null` nghĩa là chỉ
 *   dùng để xem và tìm kiếm. Bắt buộc phải khai báo.
 * =====================================================================
 */

return [
    'schema_version' => '1.0',
    'label'          => 'Kiểu chữ',

    'analysis_focus' => <<<'PROMPT'
Đây là ảnh mẫu CHỮ. Chỉ phân tích hình dáng chữ và những gì vẽ kèm chữ; nền ảnh, bố cục trang và sản phẩm không thuộc phạm vi.
Trước khi điền, nhìn ảnh theo thứ tự:
1. Từng chữ cái: chữ nào bị kéo dài, biến dạng? Nét đó tạo thành hình vật gì (mái cổng, ngọn lửa, lá cây, con vật)? Nếu có, gọi đúng tên vật trong `pictorial_elements`, không viết chung chung như "đường cong trang trí". Nếu chỉ là chữ thường, để null, không suy diễn. Chữ được vẽ riêng như vậy thì `font_group` là custom_lettering.
2. Khoảng quanh chữ: có hình nhỏ rời khỏi nét chữ không (ngôi sao, đốm lửa, khói, chấm tròn)? Ghi vào `attached_ornaments`.
3. Viền ngoài của nét chữ: có quầng sáng mờ, bóng đổ, đường viền, chuyển màu, nổi khối hay vân bề mặt không? Ghi vào `effect_types`. Màu chữ khác màu nền KHÔNG phải là hiệu ứng.
4. Quan hệ giữa các dòng: chữ của dòng này kéo sang hoặc ôm lấy dòng khác thì là `interlocked`; chỉ chọn `stacked` khi các dòng tách rời nhau.
5. Đọc toàn bộ chữ trên ảnh, chép đúng nguyên văn từng cụm (giữ dấu tiếng Việt) vào `content_exclusions.sample_text`. Không ghi các chữ này ở bất kỳ trường nào khác.
Không nêu tên màu hay mã màu trong các trường, vì màu sẽ được thay theo từng thiết kế.
PROMPT,

    'fields' => [
        'font_group' => [
            'label'        => 'Loại chữ',
            'type'         => 'enum',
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
            'hint'    => 'Chọn custom_lettering khi chữ được vẽ riêng (nét kéo dài, biến dạng thành hình, các chữ lồng vào nhau); chỉ chọn nhóm font khi trông như font có sẵn.',
            'maps_to' => 'typography.font_group',
        ],
        'pictorial_elements' => [
            'label'     => 'Hình ẩn trong chữ',
            'type'      => 'string_list',
            'max_items' => 5,
            'hint'      => 'Hình vật do chính nét chữ tạo thành. Mỗi mục một cụm tiếng Việt gồm tên vật, vị trí và nét tạo ra nó (vd: "mái cổng cong ở trên cùng, do nét ngang dòng đầu kéo dài"). Để null khi không thấy rõ hình vật nào.',
            'maps_to'   => 'typography.pictorial_elements',
        ],
        'attached_ornaments' => [
            'label'     => 'Chi tiết đi kèm',
            'type'      => 'string_list',
            'max_items' => 5,
            'hint'      => 'Hình nhỏ vẽ thêm quanh chữ nhưng tách khỏi nét chữ, kèm số lượng và vị trí (vd: "hai đốm lửa đối xứng hai bên phía trên", "ngôi sao bốn cánh dưới cùng"). Để null khi không có.',
            'maps_to'   => 'typography.attached_ornaments',
        ],
        'decorative_strokes' => [
            'label'     => 'Nét trang trí của chữ',
            'type'      => 'string_list',
            'max_items' => 4,
            'hint'      => 'Nét thêm vào thân chữ nhưng không tạo thành hình vật (vd: "đầu nét móc nhọn", "đuôi chữ vuốt dài"). Không lặp lại nội dung đã ghi ở pictorial_elements và attached_ornaments.',
            'maps_to'   => 'typography.decorative_strokes',
        ],
        'effect_types' => [
            'label'        => 'Hiệu ứng chữ',
            'type'         => 'enum_list',
            'max_items'    => 4,
            'values'       => ['glow', 'drop_shadow', 'long_shadow', 'outline', 'gradient_fill', 'emboss', 'texture_fill', 'metallic', 'neon'],
            'value_labels' => [
                'glow'          => 'Tỏa sáng quanh chữ',
                'drop_shadow'   => 'Đổ bóng',
                'long_shadow'   => 'Bóng dài',
                'outline'       => 'Viền ngoài',
                'gradient_fill' => 'Chuyển màu trong chữ',
                'emboss'        => 'Nổi khối 3D',
                'texture_fill'  => 'Vân bề mặt trong chữ',
                'metallic'      => 'Ánh kim loại',
                'neon'          => 'Đèn neon',
            ],
            'hint'    => 'Chỉ chọn hiệu ứng nhìn thấy rõ. Quầng mờ sáng lan ra quanh nét chữ là glow. Chữ phẳng một màu thì để null.',
            'maps_to' => 'typography.letter_effects',
        ],
        'effect_intensity' => [
            'label'        => 'Độ mạnh hiệu ứng',
            'type'         => 'enum',
            'values'       => ['subtle', 'medium', 'strong'],
            'value_labels' => [
                'subtle' => 'nhẹ',
                'medium' => 'vừa',
                'strong' => 'mạnh',
            ],
            'hint'    => 'Mức độ nhìn thấy của hiệu ứng; null khi effect_types là null.',
            'maps_to' => 'typography.letter_effects',
        ],
        'effect_color_relation' => [
            'label'        => 'Màu hiệu ứng so với chữ',
            'type'         => 'enum',
            'values'       => ['same_as_text', 'lighter_than_text', 'darker_than_text', 'contrasting'],
            'value_labels' => [
                'same_as_text'      => 'cùng màu chữ',
                'lighter_than_text' => 'sáng hơn màu chữ',
                'darker_than_text'  => 'tối hơn màu chữ',
                'contrasting'       => 'tương phản với màu chữ',
            ],
            'hint'    => 'Quan hệ màu, không ghi mã màu, để hiệu ứng vẫn đúng khi đổi màu thiết kế; null khi effect_types là null.',
            'maps_to' => 'typography.letter_effects',
        ],
        'line_arrangement' => [
            'label'        => 'Cách xếp dòng',
            'type'         => 'enum',
            'values'       => ['single_line', 'stacked', 'interlocked', 'shaped'],
            'value_labels' => [
                'single_line' => 'Một dòng',
                'stacked'     => 'Xếp chồng nhiều dòng',
                'interlocked' => 'Các dòng lồng vào nhau',
                'shaped'      => 'Xếp theo hình khối',
            ],
            'hint'    => 'interlocked khi có nét chữ của một dòng kéo sang hoặc ôm lấy dòng khác; stacked khi các dòng tách rời; shaped khi cả cụm chữ xếp thành một hình rõ ràng.',
            'maps_to' => 'typography.line_arrangement',
        ],
        'size_hierarchy' => [
            'label'   => 'Phân cấp cỡ chữ',
            'type'    => 'text',
            'hint'    => 'Một câu tiếng Việt ngắn tả phần nào to, phần nào nhỏ và cách chúng đặt cạnh nhau (vd: "chữ cái đầu và cuối cao gấp đôi, ôm lấy các chữ nhỏ ở giữa"). Không trích nội dung chữ. Để null khi các chữ bằng nhau.',
            'maps_to' => 'typography.size_hierarchy',
        ],
        'letter_shape' => [
            'label'        => 'Hình dáng nét chữ',
            'type'         => 'enum',
            'values'       => ['rounded', 'geometric', 'organic', 'sharp', 'bouncy'],
            'value_labels' => [
                'rounded'   => 'Đầu nét tròn mềm',
                'geometric' => 'Hình học đều',
                'organic'   => 'Tự nhiên phóng khoáng',
                'sharp'     => 'Góc cạnh sắc',
                'bouncy'    => 'Nhấp nhô vui nhộn',
            ],
            'hint'    => 'Đặc trưng nổi bật nhất của đầu nét và góc nét.',
            'maps_to' => 'typography.letter_shape',
        ],
        'weight' => [
            'label'        => 'Độ đậm nét',
            'type'         => 'enum',
            'values'       => ['light', 'regular', 'medium', 'bold', 'heavy'],
            'value_labels' => [
                'light'   => 'Mảnh',
                'regular' => 'Vừa (Regular)',
                'medium'  => 'Hơi đậm',
                'bold'    => 'Đậm (Bold)',
                'heavy'   => 'Rất đậm',
            ],
            'hint'    => 'Độ dày nét của phần chữ chính.',
            'maps_to' => 'typography.weight',
        ],
        'stroke_contrast' => [
            'label'        => 'Tương phản nét thanh đậm',
            'type'         => 'enum',
            'values'       => ['low', 'medium', 'high'],
            'value_labels' => [
                'low'    => 'Nét đều',
                'medium' => 'Vừa',
                'high'   => 'Thanh đậm rõ',
            ],
            'hint'    => 'Độ chênh lệch giữa nét mảnh nhất và nét đậm nhất trong cùng một chữ.',
            'maps_to' => 'typography.stroke_contrast',
        ],
        'stroke_style' => [
            'label'        => 'Viền chữ',
            'type'         => 'enum',
            'values'       => ['none', 'thin_outline', 'thick_sticker', 'double_outline'],
            'value_labels' => [
                'none'           => 'Không viền',
                'thin_outline'   => 'Viền mảnh',
                'thick_sticker'  => 'Viền dày kiểu sticker',
                'double_outline' => 'Viền đôi',
            ],
            'hint'    => 'Đường viền vẽ quanh chữ; quầng sáng mờ không phải là viền.',
            'maps_to' => 'typography.stroke_style',
        ],
        'case_style' => [
            'label'        => 'Hoa / Thường',
            'type'         => 'enum',
            'values'       => ['uppercase', 'lowercase', 'title_case', 'mixed'],
            'value_labels' => [
                'uppercase'  => 'CHỮ IN HOA',
                'lowercase'  => 'chữ thường',
                'title_case' => 'Viết Hoa Đầu Từ',
                'mixed'      => 'Kết hợp linh hoạt',
            ],
            'hint'    => 'Cách viết hoa thường của phần chữ chính.',
            'maps_to' => 'typography.case_style',
        ],
        'letter_spacing' => [
            'label'        => 'Giãn chữ',
            'type'         => 'enum',
            'values'       => ['tight', 'normal', 'wide'],
            'value_labels' => [
                'tight'  => 'Khít',
                'normal' => 'Bình thường',
                'wide'   => 'Thoáng rộng',
            ],
            'hint'    => 'Khoảng cách giữa các ký tự.',
            'maps_to' => 'typography.letter_spacing',
        ],
        'path_style' => [
            'label'        => 'Đường dẫn chữ',
            'type'         => 'enum',
            'values'       => ['straight', 'arc_up', 'arc_down', 'circle_wrap', 'wavy'],
            'value_labels' => [
                'straight'    => 'Thẳng ngang',
                'arc_up'      => 'Cong vòm lên',
                'arc_down'    => 'Cong võng xuống',
                'circle_wrap' => 'Ôm viền tròn',
                'wavy'        => 'Lượn sóng',
            ],
            'hint'    => 'Hình dáng đường chân chữ của dòng chính.',
            'maps_to' => 'typography.path_style',
        ],
        'diacritic_style' => [
            'label'        => 'Dấu tiếng Việt',
            'type'         => 'enum',
            'values'       => ['standard', 'stylized'],
            'value_labels' => [
                'standard' => 'Dấu chuẩn',
                'stylized' => 'Dấu được cách điệu',
            ],
            'hint'    => 'Chọn stylized khi dấu được vẽ biến dạng theo kiểu chữ; null khi chữ không có dấu.',
            'maps_to' => 'typography.diacritic_style',
        ],
        'lettering_mood' => [
            'label'     => 'Cảm xúc của chữ',
            'type'      => 'string_list',
            'max_items' => 4,
            'hint'      => 'Tính từ tiếng Việt ngắn (vd: huyền bí, vui nhộn, trang nghiêm).',
            'maps_to'   => 'typography.lettering_mood',
        ],
        'readability' => [
            'label'        => 'Độ dễ đọc',
            'type'         => 'enum',
            'values'       => ['easy', 'moderate', 'hard'],
            'value_labels' => [
                'easy'     => 'Dễ đọc, dùng được cho chữ nhỏ',
                'moderate' => 'Đọc được ở cỡ lớn',
                'hard'     => 'Khó đọc, chỉ hợp làm logo hoặc tiêu đề',
            ],
            'hint'    => 'Đánh giá khi in trên tem nhãn nhỏ.',
            'maps_to' => null,
        ],
    ],
];
