<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Overlay cấu hình DNA chuyên biệt cho loại nội dung
 * `video_script` (Kịch bản Video: TikTok, Reels, Shorts, YouTube).
 * =====================================================================
 *
 * Kế thừa các trục lõi (Vai vế, Giọng điệu, Nhịp nói, Từ vựng, Lập luận,
 * Ranh giới) và thay `discourse_structure` bằng trục `video_production_flow`
 * chuyên giải mã Hook 3 giây đầu, văn nói khi đọc thành tiếng và chỉ dẫn hình ảnh.
 * =====================================================================
 */

return [
    'remove_sections' => ['discourse_structure'],

    'section_order' => [
        'persona_stance',
        'tone_emotion',
        'syntax_cadence',
        'lexicon_mechanics',
        'rhetoric_reasoning',
        'video_production_flow',
        'guardrails_anchors',
    ],

    'sections' => [
        'persona_stance' => [
            'description' => 'Vai vế người dẫn (Host) trước ống kính và cách xưng hô giao tiếp trực tiếp với khán giả.',
        ],
        'syntax_cadence' => [
            'description' => 'Nhịp đọc thành tiếng (văn nói): câu ngắn dễ lấy hơi, ít mệnh đề lồng nhau, có nhịp dừng nhấn.',
        ],
        'video_production_flow' => [
            'label'       => '6. Cấu trúc Kịch bản Video & Nhịp hình',
            'tab_label'   => 'Kịch bản Video',
            'icon'        => 'tabler-video',
            'description' => 'Hook 3 giây giữ chân người xem, phong cách văn nói, chỉ dẫn cảnh quay/text và CTA cuối video.',
            'fields'      => [
                'video_hook_3s' => [
                    'type'             => 'enum',
                    'enabled'          => true,
                    'label'            => 'Hook giữ chân 3–5 giây đầu',
                    'supports_state'   => true,
                    'options'          => ['visual_shock_statement', 'provocative_question', 'mistake_warning', 'result_first', 'relatable_pov'],
                    'option_labels'    => [
                        'visual_shock_statement' => 'Phát ngôn gây tò mò / Lật ngược nhận thức ngay giây đầu',
                        'provocative_question'   => 'Đặt câu hỏi trực diện chạm đúng thắc mắc người xem',
                        'mistake_warning'        => 'Cảnh báo sai lầm / Điều cần tránh ("Đừng làm X nếu...")',
                        'result_first'           => 'Khoe kết quả / Thành phẩm trước rồi mới giải thích cách làm',
                        'relatable_pov'          => 'Tình huống POV / Kể chuyện nhập vai gần gũi',
                    ],
                    'ai_instruction'   => 'Phân tích câu mở đầu 3–5 giây đầu tiên trong kịch bản video mẫu.',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Hook 3–5 giây đầu video: {{value}}.',
                    'ui'               => ['widget' => 'select', 'cols' => 6],
                ],
                'spoken_cadence' => [
                    'type'             => 'enum',
                    'enabled'          => true,
                    'label'            => 'Tính văn nói & Nhịp đọc thoại',
                    'supports_state'   => true,
                    'options'          => ['high_energy_fast', 'conversational_natural', 'calm_storyteller', 'punchy_educational'],
                    'option_labels'    => [
                        'high_energy_fast'       => 'Năng lượng cao, nhịp nhanh, câu gãy gọn liên hoàn',
                        'conversational_natural' => 'Tự nhiên như nói chuyện 1–1 với người xem',
                        'calm_storyteller'       => 'Trầm ấm, chậm rãi, nhấn nhá có khoảng lặng',
                        'punchy_educational'     => 'Rõ ràng, dứt khoát, nhấn mạnh từng từ khóa',
                    ],
                    'ai_instruction'   => 'Đánh giá nhịp lời thoại khi đọc thành tiếng trong mẫu kịch bản.',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Nhịp đọc thoại video: {{value}}.',
                    'ui'               => ['widget' => 'select', 'cols' => 6],
                ],
                'visual_broll_cues' => [
                    'type'             => 'enum',
                    'enabled'          => true,
                    'label'            => 'Chỉ dẫn Cảnh quay / B-Roll / Text',
                    'supports_state'   => true,
                    'options'          => ['talking_head_pure', 'script_with_visual_tags', 'detailed_storyboard', 'voiceover_with_broll'],
                    'option_labels'    => [
                        'talking_head_pure'       => 'Thuần lời thoại Talking-head (không ghi chú cảnh quay)',
                        'script_with_visual_tags' => 'Lời thoại kèm ghi chú ngắn [Cảnh/Text] ở điểm nhấn',
                        'detailed_storyboard'     => 'Chia cột/phân cảnh chi tiết (Hình ảnh + Lời thoại + Text)',
                        'voiceover_with_broll'    => 'Giọng đọc Voice-over khớp chuỗi cảnh B-roll minh họa',
                    ],
                    'ai_instruction'   => 'Kiểm tra mẫu kịch bản có ghi chú hướng dẫn cảnh quay, chữ trên màn hình hay thuần lời thoại.',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Hình thức trình bày cảnh quay/chỉ dẫn: {{value}}.',
                    'ui'               => ['widget' => 'select', 'cols' => 6],
                ],
                'video_cta_pattern' => [
                    'type'             => 'enum',
                    'enabled'          => true,
                    'label'            => 'CTA Cuối video',
                    'supports_state'   => true,
                    'options'          => ['follow_for_part2', 'comment_question_or_keyword', 'soft_profile_link', 'loop_back_ending', 'no_hard_cta'],
                    'option_labels'    => [
                        'follow_for_part2'            => 'Kêu gọi Follow / Lưu video đón phần tiếp theo',
                        'comment_question_or_keyword' => 'Hỏi mở / Nhắn từ khóa xuống phần bình luận',
                        'soft_profile_link'           => 'Điều hướng nhẹ sang giỏ hàng / bio / inbox',
                        'loop_back_ending'            => 'Kết nối vòng lặp quay lại câu đầu video',
                        'no_hard_cta'                 => 'Kết dứt khoát theo nội dung, không ép CTA',
                    ],
                    'ai_instruction'   => 'Phân tích câu kết của kịch bản video mẫu.',
                    'compile_mode'     => 'include',
                    'compile_template' => 'CTA kết video mặc định: {{value}}.',
                    'ui'               => ['widget' => 'select', 'cols' => 6],
                ],
                'retention_devices' => [
                    'type'             => 'tags',
                    'enabled'          => true,
                    'label'            => 'Thủ pháp giữ chân giữa video',
                    'supports_state'   => true,
                    'max_items'        => 8,
                    'ai_instruction'   => 'Ghi nhận cụm chuyển nhịp giữ người xem (vd: "Khoan đã...", "Điểm số 2 mới quan trọng nè", "Bí mật nằm ở đoạn cuối").',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Thủ pháp giữ chân giữa video: {{value}}.',
                    'ui'               => ['widget' => 'chip-input', 'placeholder' => 'vd: Khoan đã, điểm thứ 2 mới bất ngờ...', 'cols' => 12],
                ],
                'script_beat_formula' => [
                    'type'             => 'textarea',
                    'enabled'          => true,
                    'label'            => 'Công thức các nhịp Kịch bản (Hook → Twist → Kết)',
                    'supports_state'   => true,
                    'max_length'       => 500,
                    'ai_instruction'   => 'Mô tả chuỗi nhịp kịch bản video từ giây đầu đến kết thúc.',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Cấu trúc nhịp kịch bản video: {{value}}',
                    'ui'               => ['widget' => 'textarea', 'rows' => 2, 'cols' => 12],
                ],
            ],
        ],
    ],

    'extra_fields' => [
        'channel_adaptations' => [
            'ai_instruction' => 'Gợi ý tối đa 4 biến thể chuyển thể kịch bản video này sang TikTok, Facebook Reels, YouTube Shorts hoặc YouTube dài.',
        ],
    ],
];
