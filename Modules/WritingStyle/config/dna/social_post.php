<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Overlay cấu hình DNA chuyên biệt cho loại nội dung
 * `social_post` (Status mạng xã hội: Facebook, Threads, LinkedIn...).
 * =====================================================================
 *
 * Kế thừa các trục lõi từ `config/dna_blueprint.php` và thay `discourse_structure`
 * bằng trục chuyên biệt `social_engagement` tập trung vào hook 3 dòng đầu,
 * ngắt dòng mobile, thói quen hashtag và CTA kéo tương tác.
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
        'social_engagement',
        'guardrails_anchors',
    ],

    'sections' => [
        'syntax_cadence' => [
            'description' => 'Nhịp đọc lướt trên di động: câu ngắn–dài đan xen, cách ngắt dòng thoáng mắt và nhịp dừng.',
        ],
        'social_engagement' => [
            'label'       => '6. Kiến trúc Status & Kéo tương tác',
            'tab_label'   => 'Status & Tương tác',
            'icon'        => 'tabler-brand-facebook',
            'description' => 'Hook 3 dòng đầu giữ người lướt, nhịp trình bày trên mobile, CTA tương tác và hashtag.',
            'fields'      => [
                'scroll_stop_hook' => [
                    'type'             => 'enum',
                    'enabled'          => true,
                    'label'            => 'Kiểu Hook 3 dòng đầu (Chặn lướt)',
                    'supports_state'   => true,
                    'options'          => ['slice_of_life', 'bold_claim', 'pain_mirror', 'curiosity_question', 'direct_greeting', 'data_shock'],
                    'option_labels'    => [
                        'slice_of_life'      => 'Tình huống đời thường / Hậu trường gần gũi',
                        'bold_claim'         => 'Phát ngôn thẳng / Ngược số đông gây chú ý',
                        'pain_mirror'        => 'Chạm đúng nỗi đau ngay dòng đầu tiên',
                        'curiosity_question' => 'Câu hỏi ngắn khơi gợi tò mò',
                        'direct_greeting'    => 'Chào gọi thân mật đúng tệp người đọc',
                        'data_shock'         => 'Con số / Sự thật bất ngờ ngay đầu status',
                    ],
                    'ai_instruction'   => 'Phân tích 1–2 dòng đầu tiên trước nút "Xem thêm" trong bài mẫu mạng xã hội.',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Hook 3 dòng đầu status: {{value}}.',
                    'ui'               => ['widget' => 'select', 'cols' => 6],
                ],
                'comment_cta_style' => [
                    'type'             => 'enum',
                    'enabled'          => true,
                    'label'            => 'Kiểu CTA Kéo tương tác',
                    'supports_state'   => true,
                    'options'          => ['open_question', 'keyword_comment_trigger', 'soft_invite_inbox', 'signature_motto', 'no_explicit_cta'],
                    'option_labels'    => [
                        'open_question'           => 'Hỏi mở mời bình luận quan điểm/trải nghiệm',
                        'keyword_comment_trigger' => 'Kêu gọi bình luận từ khóa để nhận tài liệu/ưu đãi',
                        'soft_invite_inbox'       => 'Gợi mở nhẹ nhàng nhắn tin/inbox tìm hiểu thêm',
                        'signature_motto'         => 'Chốt bằng một câu đúc kết nhẹ nhàng (không ép CTA)',
                        'no_explicit_cta'         => 'Không kèm lời kêu gọi hành động ở cuối',
                    ],
                    'ai_instruction'   => 'Quan sát câu cuối cùng của status trong bài mẫu để xác định kiểu CTA.',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Kiểu CTA cuối status: {{value}}.',
                    'ui'               => ['widget' => 'select', 'cols' => 6],
                ],
                'mobile_whitespace' => [
                    'type'             => 'enum',
                    'enabled'          => true,
                    'label'            => 'Bố cục hiển thị trên Mobile',
                    'supports_state'   => true,
                    'options'          => ['airy_1_2_lines', 'short_blocks_with_bullets', 'storytelling_paragraphs', 'ultra_short_caption'],
                    'option_labels'    => [
                        'airy_1_2_lines'            => 'Thoáng mắt — xuống dòng mỗi 1–2 câu',
                        'short_blocks_with_bullets' => 'Đoạn ngắn kết hợp bullet/icon đầu dòng',
                        'storytelling_paragraphs'   => 'Đoạn tự sự ngắn vừa, liền mạch',
                        'ultra_short_caption'       => 'Caption siêu gọn dưới 5 dòng',
                    ],
                    'ai_instruction'   => 'Quan sát cách ngắt dòng và khoảng trắng của status mẫu.',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Trình bày status trên mobile: {{value}}.',
                    'ui'               => ['widget' => 'select', 'cols' => 6],
                ],
                'hashtag_habit' => [
                    'type'             => 'enum',
                    'enabled'          => true,
                    'label'            => 'Thói quen dùng Hashtag',
                    'supports_state'   => true,
                    'options'          => ['none_used', 'minimal_1_3_brand', 'moderate_4_6_topic', 'unknown_from_sample'],
                    'option_labels'    => [
                        'none_used'           => 'Không dùng hashtag cuối bài',
                        'minimal_1_3_brand'   => 'Ít (1–3 hashtag chủ đề/thương hiệu cuối bài)',
                        'moderate_4_6_topic'  => 'Vừa phải (4–6 hashtag gom cụm cuối bài)',
                        'unknown_from_sample' => 'Chưa rõ từ mẫu',
                    ],
                    'ai_instruction'   => 'Đếm số lượng và vị trí hashtag xuất hiện trong mẫu status.',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Quy ước hashtag: {{value}}.',
                    'ui'               => ['widget' => 'select', 'cols' => 6],
                ],
                'social_flow_notes' => [
                    'type'             => 'textarea',
                    'enabled'          => true,
                    'label'            => 'Công thức nhịp Status từ Hook đến Kết',
                    'supports_state'   => true,
                    'max_length'       => 500,
                    'ai_instruction'   => 'Tóm tắt trình tự các nhịp của 1 bài đăng mạng xã hội (Hook → Mở rộng/Chuyện → Điểm rơi → CTA).',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Nhịp triển khai status: {{value}}',
                    'ui'               => ['widget' => 'textarea', 'rows' => 2, 'cols' => 12],
                ],
            ],
        ],
    ],

    'extra_fields' => [
        'channel_adaptations' => [
            'ai_instruction' => 'Gợi ý tối đa 4 biến thể chuyển thể status này sang Facebook Fanpage, Threads, LinkedIn hoặc Reel/TikTok caption.',
        ],
    ],
];
