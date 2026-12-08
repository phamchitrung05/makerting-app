<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Overlay cấu hình DNA chuyên biệt cho loại nội dung
 * `article` (Bài viết Blog / SEO / Chuyên sâu).
 * =====================================================================
 *
 * Kế thừa các trục lõi từ `config/dna_blueprint.php` (`persona_stance`,
 * `tone_emotion`, `syntax_cadence`, `lexicon_mechanics`, `rhetoric_reasoning`,
 * `guardrails_anchors`), đồng thời thay thế `discourse_structure` bằng trục
 * chuyên sâu `article_architecture` để AI giải mã đúng cấu trúc bài viết dài.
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
        'article_architecture',
        'guardrails_anchors',
    ],

    'sections' => [
        'persona_stance' => [
            'description' => 'Vị thế người viết bài (chuyên gia, biên tập viên, người kể chuyện) và hệ xưng hô xuyên suốt bài viết dài.',
        ],
        'rhetoric_reasoning' => [
            'description' => 'Mạch lập luận bài viết dài, cách dẫn chứng số liệu/case study và xử lý góc nhìn trái chiều.',
        ],
        'article_architecture' => [
            'label'       => '6. Kiến trúc Bài viết (Blog / Chuyên sâu)',
            'tab_label'   => 'Kiến trúc Bài viết',
            'icon'        => 'tabler-article',
            'description' => 'Cách mở bài (Sapo), tổ chức đề mục H2/H3, độ sâu phân tích và cách kết bài viết dài.',
            'fields'      => [
                'sapo_lead_style' => [
                    'type'             => 'enum',
                    'enabled'          => true,
                    'label'            => 'Mô thức Mở bài & Sapo',
                    'supports_state'   => true,
                    'options'          => ['problem_mirror', 'thesis_summary', 'story_scene', 'stat_highlight', 'curiosity_question'],
                    'option_labels'    => [
                        'problem_mirror'     => 'Gọi thẳng vấn đề / Nỗi đau người đọc',
                        'thesis_summary'     => 'Tóm tắt luận điểm chính ngay đoạn Sapo',
                        'story_scene'        => 'Dẫn nhập bằng tình huống / câu chuyện mở màn',
                        'stat_highlight'     => 'Mở bằng số liệu / Nghiên cứu gây chú ý',
                        'curiosity_question' => 'Đặt câu hỏi gợi mở vấn đề bài viết',
                    ],
                    'ai_instruction'   => 'Phân tích cách tác giả viết đoạn Sapo/mở bài đầu tiên để kéo người đọc vào bài viết dài.',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Kiểu mở bài (Sapo): {{value}}.',
                    'ui'               => ['widget' => 'select', 'cols' => 6],
                ],
                'heading_hierarchy' => [
                    'type'             => 'enum',
                    'enabled'          => true,
                    'label'            => 'Cấu trúc Đề mục (H2/H3)',
                    'supports_state'   => true,
                    'options'          => ['step_by_step_h2', 'thematic_sections', 'problem_cause_solution', 'narrative_minimal_headings'],
                    'option_labels'    => [
                        'step_by_step_h2'            => 'Chia bước tuần tự (1, 2, 3...) rõ ràng',
                        'thematic_sections'          => 'Chia luận điểm theo cụm chủ đề H2/H3',
                        'problem_cause_solution'     => 'Theo mạch Vấn đề → Nguyên nhân → Giải pháp',
                        'narrative_minimal_headings' => 'Bài tự sự liền mạch, ít hoặc không chia heading',
                    ],
                    'ai_instruction'   => 'Xác định cách tác giả chia khối ý và tiêu đề phụ trong thân bài.',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Tổ chức đề mục thân bài: {{value}}.',
                    'ui'               => ['widget' => 'select', 'cols' => 6],
                ],
                'depth_and_citation' => [
                    'type'             => 'enum',
                    'enabled'          => true,
                    'label'            => 'Độ sâu phân tích & Dẫn chứng',
                    'supports_state'   => true,
                    'options'          => ['data_and_research', 'practical_case_study', 'experiential_reflection', 'actionable_checklist'],
                    'option_labels'    => [
                        'data_and_research'       => 'Chuyên sâu — dẫn chứng số liệu, phân tích cơ chế',
                        'practical_case_study'    => 'Thực chiến — lấy ví dụ tình huống/case cụ thể',
                        'experiential_reflection' => 'Chiêm nghiệm — đúc kết từ trải nghiệm cá nhân',
                        'actionable_checklist'    => 'Hướng dẫn áp dụng — checklist, tiêu chí dễ làm theo',
                    ],
                    'ai_instruction'   => 'Quan sát cách bài viết chứng minh luận điểm bằng dữ kiện, case thực tế hay chiêm nghiệm.',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Độ sâu nội dung & dẫn chứng ưu tiên: {{value}}.',
                    'ui'               => ['widget' => 'select', 'cols' => 6],
                ],
                'closing_and_cta' => [
                    'type'             => 'enum',
                    'enabled'          => true,
                    'label'            => 'Cách Kết bài & CTA',
                    'supports_state'   => true,
                    'options'          => ['summary_takeaway', 'open_reflection', 'soft_invite_inbox', 'clear_action_cta'],
                    'option_labels'    => [
                        'summary_takeaway'  => 'Tóm tắt thông điệp cốt lõi & bước áp dụng',
                        'open_reflection'   => 'Chốt bằng câu hỏi mở hoặc suy ngẫm lắng đọng',
                        'soft_invite_inbox' => 'Gợi mở nhẹ nhàng liên hệ / để lại bình luận',
                        'clear_action_cta'  => 'Kêu gọi hành động rõ ràng ở cuối bài',
                    ],
                    'ai_instruction'   => 'Phân tích cách khép bài viết mẫu (nếu brief mới có CTA riêng thì ưu tiên brief).',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Cách kết bài viết mặc định: {{value}}.',
                    'ui'               => ['widget' => 'select', 'cols' => 6],
                ],
                'formatting_habits' => [
                    'type'             => 'multi_enum',
                    'enabled'          => true,
                    'label'            => 'Thói quen trình bày bài dài',
                    'supports_state'   => true,
                    'max_items'        => 6,
                    'options'          => ['subheadings', 'clean_paragraphs', 'bullet_lists', 'numbered_steps', 'bold_key_phrases', 'quote_callouts'],
                    'option_labels'    => [
                        'subheadings'      => 'Chia mục bằng tiêu đề con (H2/H3)',
                        'clean_paragraphs' => 'Đoạn văn xuôi rõ ràng',
                        'bullet_lists'     => 'Gạch đầu dòng liệt kê ý',
                        'numbered_steps'   => 'Đánh số thứ tự bước',
                        'bold_key_phrases' => 'In đậm ý chốt quan trọng',
                        'quote_callouts'   => 'Trích dẫn câu nhấn nổi bật',
                    ],
                    'ai_instruction'   => 'Chỉ chọn những kiểu định dạng xuất hiện thật trong bài mẫu.',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Định dạng bài viết ưu tiên: {{value}}.',
                    'ui'               => ['widget' => 'multi-select', 'cols' => 12],
                ],
                'article_flow_notes' => [
                    'type'             => 'textarea',
                    'enabled'          => true,
                    'label'            => 'Công thức dẫn dắt toàn bài viết',
                    'supports_state'   => true,
                    'max_length'       => 500,
                    'ai_instruction'   => 'Mô tả chuỗi mạch bài viết từ Sapo → các phần thân bài → Kết bài.',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Mạch triển khai bài viết: {{value}}',
                    'ui'               => ['widget' => 'textarea', 'rows' => 2, 'cols' => 12],
                ],
            ],
        ],
    ],

    'extra_fields' => [
        'channel_adaptations' => [
            'ai_instruction' => 'Gợi ý tối đa 4 cách chuyển thể bài viết dài này (Blog SEO, Facebook Post tóm tắt, Carousel/Slides, Video Script ngắn).',
        ],
    ],
];
