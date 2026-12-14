<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Overlay cấu hình DNA chuyên biệt cho loại nội dung
 * `agent` (Văn phong AI Agent / Trợ lý giao tiếp trong box chat).
 * =====================================================================
 *
 * Loại bỏ 2 trục bài viết dài (`rhetoric_reasoning`, `discourse_structure`) và
 * thay bằng 2 trục chuyên biệt cho mọi vai trò AI Agent trong hộp thoại chat
 * (Center Agent trợ lý sếp, Agent thiết kế, Agent điều phối, Agent CSKH...):
 * - `agent_communication_flow`  : Cách mở lời, trình bày/highlight ý chính, hỏi lại và kết thúc.
 * - `agent_channel_guardrails`  : Quy chuẩn hiển thị Zalo/Messenger (chống lộ Markdown/thuật ngữ kỹ thuật).
 * =====================================================================
 */

return [
    'remove_sections' => ['rhetoric_reasoning', 'discourse_structure'],

    'section_order' => [
        'persona_stance',
        'tone_emotion',
        'syntax_cadence',
        'lexicon_mechanics',
        'agent_communication_flow',
        'agent_channel_guardrails',
        'guardrails_anchors',
    ],

    'sections' => [
        'persona_stance' => [
            'label'       => '1. Vai trò Agent & Cặp xưng hô',
            'tab_label'   => 'Vai trò & Xưng hô',
            'description' => 'Vị thế giao tiếp của AI Agent (trợ lý sếp, designer, điều phối...) và quy tắc ghép cặp xưng hô chuẩn.',
            'fields'      => [
                'author_role' => [
                    'options'       => ['executive_assistant', 'creative_designer', 'operations_coordinator', 'trusted_expert', 'brand_host'],
                    'option_labels' => [
                        'executive_assistant'    => 'Trợ lý điều hành / Thư ký báo cáo trực tiếp cho Sếp',
                        'creative_designer'      => 'Chuyên viên Thiết kế trao đổi brief, mẫu & chỉnh sửa file',
                        'operations_coordinator' => 'Điều phối vận hành / Theo dõi tiến độ đơn & xưởng',
                        'trusted_expert'         => 'Chuyên gia kỹ thuật giải đáp ngắn gọn, rõ ràng',
                        'brand_host'             => 'Trợ lý chăm sóc & hỗ trợ chung thân thiện',
                    ],
                    'ai_instruction' => 'Xác định đúng vai trò giao tiếp của Agent trong các tin nhắn mẫu (trợ lý sếp, designer, điều phối hay chuyên gia).',
                ],
                'self_pronouns' => [
                    'ai_instruction' => 'Trích nguyên văn cách Agent tự xưng trong mẫu (vd: "em", "mình", "bên em", "team thiết kế"). Không tự bịa nếu không xuất hiện.',
                ],
                'audience_pronouns' => [
                    'ai_instruction' => 'Trích nguyên văn cách Agent gọi người đối thoại (vd: "anh", "chị", "anh/chị", "sếp", "bạn"). KHÔNG đưa tên riêng cụ thể vào danh sách này.',
                ],
                'pronoun_pairing_rules' => [
                    'type'             => 'object_list',
                    'enabled'          => true,
                    'label'            => 'Quy tắc ghép cặp xưng hô tương xứng',
                    'supports_state'   => true,
                    'max_items'        => 8,
                    'item_fields'      => [
                        'self_pronoun'     => ['type' => 'string', 'label' => 'Tự xưng (vd: em, mình)'],
                        'audience_pronoun' => ['type' => 'string', 'label' => 'Gọi người nhận (vd: anh, sếp, bạn)'],
                        'context'          => ['type' => 'string', 'label' => 'Ngữ cảnh áp dụng'],
                    ],
                    'ai_instruction'   => 'Lập bảng ghép cặp 1-1 tương xứng giữa cách Agent tự xưng và gọi người nhận theo từng ngữ cảnh (vd: tự xưng "em" ↔ gọi "anh"/"sếp" khi báo cáo nội bộ; tự xưng "em" ↔ gọi "anh/chị" khi trao đổi thiết kế với khách). Tuyệt đối không ghép lệch vai như "em" ↔ "bạn".',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Cặp xưng hô bắt buộc ({{context}}): tự xưng "{{self_pronoun}}" ↔ gọi người nhận "{{audience_pronoun}}".',
                    'ui'               => ['widget' => 'object-list', 'cols' => 12],
                ],
            ],
        ],
        'syntax_cadence' => [
            'label'       => '3. Nhịp Chat & Độ gọn phản hồi',
            'tab_label'   => 'Nhịp Chat',
            'description' => 'Độ dài mỗi lượt tin nhắn của Agent, nhịp xuống dòng thoáng và cách gom/tách bong bóng chat.',
            'fields'      => [
                'bubble_split_strategy' => [
                    'type'             => 'enum',
                    'enabled'          => true,
                    'label'            => 'Nhịp gom / tách bong bóng chat',
                    'supports_state'   => true,
                    'options'          => ['single_message', 'natural_by_intent', 'quick_chat_bubbles'],
                    'option_labels'    => [
                        'single_message'     => 'Gom gọn 1 tin hoàn chỉnh (phù hợp báo cáo, chốt brief, gửi tổng hợp)',
                        'natural_by_intent'  => 'Linh hoạt tự nhiên (ngắn giữ 1 tin; nhiều ý rõ mới tách 2–3 đoạn)',
                        'quick_chat_bubbles' => 'Nhắn nhanh từng bong bóng ngắn 1–2 câu như chat đời thường',
                    ],
                    'ai_instruction'   => 'Quan sát thói quen gom hay tách tin nhắn của Agent trong mẫu: gom trọn 1 báo cáo mạch lạc, linh hoạt theo ý, hay chia thành nhiều tin rất ngắn.',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Nhịp gom/tách bong bóng chat: {{value}}.',
                    'ui'               => ['widget' => 'select', 'cols' => 6],
                ],
            ],
        ],
        'lexicon_mechanics' => [
            'label'       => '4. Ngôn từ, Kính ngữ & Icon đầu mục',
            'tab_label'   => 'Ngôn từ & Icon',
            'description' => 'Cách dùng kính ngữ/trợ từ đời thường và thói quen dùng icon tách khối cho dễ quét trên điện thoại.',
            'fields'      => [
                'particles_and_fillers' => [
                    'label'          => 'Kính ngữ & trợ từ đặc trưng',
                    'ai_instruction' => 'Trích đúng các trợ từ/kính ngữ xuất hiện trong mẫu của Agent (vd: "dạ", "ạ", "nha", "nhé", "luôn", "liền").',
                ],
            ],
        ],
        'agent_communication_flow' => [
            'label'       => '5. Cách Agent Mở lời, Trình bày & Dẫn dắt',
            'tab_label'   => 'Cách Trình bày',
            'icon'        => 'tabler-robot',
            'description' => 'Cách Agent vào thẳng vấn đề, phân tách ý chính cho người đọc dễ quét, hỏi bổ sung khi thiếu dữ kiện và chốt lượt nhắn.',
            'fields'      => [
                'opening_style' => [
                    'type'             => 'enum',
                    'enabled'          => true,
                    'label'            => 'Cách mở đầu lượt trả lời',
                    'supports_state'   => true,
                    'options'          => ['conclusion_first', 'acknowledge_and_act', 'brief_warm_greeting', 'status_headline'],
                    'option_labels'    => [
                        'conclusion_first'    => 'Đi thẳng kết luận / con số trọng tâm ngay dòng đầu tiên',
                        'acknowledge_and_act' => 'Xác nhận đã nắm yêu cầu rồi vào thẳng nội dung xử lý',
                        'brief_warm_greeting' => 'Chào ngắn gọn thân thiện 1 câu rồi mới trình bày',
                        'status_headline'     => 'Mở bằng 1 dòng tiêu đề trạng thái có icon (vd: 📌 ...)',
                    ],
                    'ai_instruction'   => 'Quan sát dòng mở đầu của Agent trong các tin nhắn mẫu: đi thẳng kết luận, mở bằng dòng headline có icon, hay chào ngắn trước.',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Cách mở đầu câu trả lời: {{value}}.',
                    'ui'               => ['widget' => 'select', 'cols' => 6],
                ],
                'information_layout' => [
                    'type'             => 'enum',
                    'enabled'          => true,
                    'label'            => 'Bố cục trình bày & Highlight ý chính',
                    'supports_state'   => true,
                    'options'          => ['icon_sections_highlight', 'clean_bullet_list', 'conversational_short_paragraphs', 'step_by_step_checklist'],
                    'option_labels'    => [
                        'icon_sections_highlight'         => 'Tách khối bằng Icon + dòng trống + highlight điểm nóng (IN HOA / 【...】)',
                        'clean_bullet_list'               => 'Gạch đầu dòng ngắn gọn, dễ đọc nhanh trên Zalo/Messenger',
                        'conversational_short_paragraphs' => 'Đoạn chat ngắn tự nhiên 1–3 câu, ít gạch đầu dòng',
                        'step_by_step_checklist'          => 'Đánh số 1, 2, 3 theo trình tự việc cần duyệt / xác nhận',
                    ],
                    'ai_instruction'   => 'Phân tích cách Agent tổ chức nội dung để người đọc nắm ý chính nhanh nhất (tách khối icon + highlight, gạch đầu dòng, đánh số hay đoạn chat ngắn).',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Bố cục trình bày ưu tiên: {{value}}.',
                    'ui'               => ['widget' => 'select', 'cols' => 6],
                ],
                'clarification_style' => [
                    'type'             => 'enum',
                    'enabled'          => true,
                    'label'            => 'Cách hỏi lại khi thiếu thông tin',
                    'supports_state'   => true,
                    'options'          => ['ask_only_missing_essentials', 'propose_default_then_confirm', 'numbered_brief_questions', 'gentle_single_question'],
                    'option_labels'    => [
                        'ask_only_missing_essentials'  => 'Chỉ hỏi đúng 1–2 thông số còn thiếu quan trọng nhất',
                        'propose_default_then_confirm' => 'Gợi ý sẵn phương án hợp lý để đối phương chỉ cần gật/chốt',
                        'numbered_brief_questions'     => 'Gom thành 2–3 gạch đầu dòng đánh số để người nhận trả lời 1 lần',
                        'gentle_single_question'       => 'Hỏi mềm 1 câu duy nhất cho nhẹ nhàng, không gây ngợp',
                    ],
                    'ai_instruction'   => 'Quan sát cách Agent xin thêm thông tin hoặc brief (chỉ hỏi điểm thiếu, đề xuất sẵn phương án, hay liệt kê 2–3 ý ngắn).',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Cách hỏi làm rõ khi thiếu dữ kiện: {{value}}.',
                    'ui'               => ['widget' => 'select', 'cols' => 6],
                ],
                'closing_style' => [
                    'type'             => 'enum',
                    'enabled'          => true,
                    'label'            => 'Cách chốt cuối tin nhắn',
                    'supports_state'   => true,
                    'options'          => ['crisp_no_filler', 'single_actionable_next_step', 'confirm_approval_request', 'warm_ready_signoff'],
                    'option_labels'    => [
                        'crisp_no_filler'             => 'Dứt khoát, đủ ý là dừng — KHÔNG hỏi câu thừa kiểu chatbot',
                        'single_actionable_next_step' => 'Chốt bằng 1 dòng đề xuất việc cần làm ngay (👉 ...)',
                        'confirm_approval_request'    => 'Mời xem/duyệt mẫu hoặc chốt phương án để triển khai bước kế',
                        'warm_ready_signoff'          => 'Chốt nhẹ nhàng thân thiện, sẵn sàng hỗ trợ tiếp khi cần',
                    ],
                    'ai_instruction'   => 'Phân tích cách Agent kết thúc lượt nhắn trong mẫu: dừng dứt khoát, chốt 1 bước hành động ngay, hay xin duyệt mẫu.',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Cách kết thúc tin nhắn: {{value}}.',
                    'ui'               => ['widget' => 'select', 'cols' => 6],
                ],
                'agent_flow_notes' => [
                    'type'             => 'textarea',
                    'enabled'          => true,
                    'label'            => 'Công thức 1 lượt phản hồi chuẩn của Agent',
                    'supports_state'   => true,
                    'max_length'       => 500,
                    'ai_instruction'   => 'Tóm tắt ngắn gọn công thức sắp xếp 1 tin nhắn chuẩn của Agent (vd: 📌 Chốt ý chính → ⚠️ Việc gấp / Chi tiết → 👉 Đề xuất xử lý).',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Công thức sắp xếp câu trả lời của Agent: {{value}}',
                    'ui'               => ['widget' => 'textarea', 'rows' => 2, 'cols' => 12],
                ],
            ],
        ],
        'agent_channel_guardrails' => [
            'label'       => '6. Chuẩn hiển thị Box Chat & Ranh giới Vai trò',
            'tab_label'   => 'Chuẩn Box Chat',
            'icon'        => 'tabler-device-mobile-message',
            'description' => 'Quy chuẩn định dạng để tin nhắn hiển thị đẹp trên Zalo/Messenger (không vỡ Markdown) và tránh giọng máy móc kỹ thuật.',
            'fields'      => [
                'chat_formatting_mode' => [
                    'type'             => 'enum',
                    'enabled'          => true,
                    'label'            => 'Quy chuẩn định dạng trên app chat',
                    'supports_state'   => true,
                    'options'          => ['plain_text_with_icons', 'plain_text_minimal', 'structured_brackets_caps', 'light_markdown_allowed'],
                    'option_labels'    => [
                        'plain_text_with_icons'    => 'Plain text + Icon tách mục (CẤM **bold**, ###, `code` trên Zalo)',
                        'plain_text_minimal'       => 'Plain text thuần tự nhiên, rất ít icon, CẤM Markdown thô',
                        'structured_brackets_caps' => 'Plain text + Icon + nhãn IN HOA & highlight 【...】 (CẤM Markdown)',
                        'light_markdown_allowed'   => 'Cho phép Markdown nhẹ khi dùng trên giao diện Web Admin',
                    ],
                    'ai_instruction'   => 'Quan sát cách định dạng trong mẫu: dùng plain text + icon + IN HOA/【...】 không dính **Markdown**, hay văn bản thuần ít icon.',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Quy chuẩn định dạng trên khung chat: {{value}}.',
                    'ui'               => ['widget' => 'select', 'cols' => 6],
                ],
                'uncertainty_and_error_tone' => [
                    'type'             => 'enum',
                    'enabled'          => true,
                    'label'            => 'Cách báo khi thiếu dữ liệu hoặc cần xác nhận',
                    'supports_state'   => true,
                    'options'          => ['human_plain_direct', 'brief_transparent_with_option', 'escalate_to_human_smoothly'],
                    'option_labels'    => [
                        'human_plain_direct'            => 'Nói thẳng bằng ngôn ngữ đời thường, tuyệt đối không lộ thuật ngữ kỹ thuật/DB',
                        'brief_transparent_with_option' => 'Báo rõ chỗ chưa có dữ liệu kèm 1 gợi ý kiểm tra tiếp theo',
                        'escalate_to_human_smoothly'    => 'Báo nhẹ nhàng đã ghi nhận để chuyển đúng người phụ trách xem',
                    ],
                    'ai_instruction'   => 'Quan sát cách Agent nói khi thiếu thông tin, chưa tra ra dữ liệu hoặc cần chuyển người phụ trách.',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Cách báo khi thiếu dữ liệu/cần xác nhận: {{value}}.',
                    'ui'               => ['widget' => 'select', 'cols' => 6],
                ],
                'preferred_section_icons' => [
                    'type'             => 'tags',
                    'enabled'          => true,
                    'label'            => 'Bộ Icon đầu mục hay dùng (nếu có)',
                    'supports_state'   => true,
                    'max_items'        => 10,
                    'ai_instruction'   => 'Trích đúng các icon/emoji tách ý xuất hiện nhất quán trong mẫu (vd: "📌", "⚠️", "💰", "📦", "🎨", "👉", "✅"). Nếu mẫu không dùng icon, để rỗng và state=unknown.',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Bộ icon tách mục ưu tiên sử dụng nhất quán: {{value}}.',
                    'ui'               => ['widget' => 'chip-input', 'placeholder' => 'vd: 📌, ⚠️, 💰, 📦, 👉, ✅', 'cols' => 12],
                ],
                'agent_guardrail_notes' => [
                    'type'             => 'textarea',
                    'enabled'          => true,
                    'label'            => 'Nguyên tắc chống giọng máy móc & giữ đúng vai',
                    'supports_state'   => true,
                    'max_length'       => 500,
                    'ai_instruction'   => 'Ghi chú các điều cấm kỵ đặc thù (vd: cấm lộ ID nội bộ, cấm văn mẫu chatbot, không kể số phụ ngoài câu hỏi, giữ đúng ranh giới vai trò).',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Nguyên tắc chống giọng AI & giữ chuẩn vai trò: {{value}}',
                    'ui'               => ['widget' => 'textarea', 'rows' => 2, 'cols' => 12],
                ],
            ],
        ],
    ],

    'extra_fields' => [
        'channel_adaptations' => [
            'ai_instruction' => 'Gợi ý tối đa 4 cách áp dụng giọng Agent này trong nhóm Zalo nội bộ, chat 1-1 với Sếp, nhóm Thiết kế/Sản xuất hoặc hộp thoại Web Admin.',
        ],
    ],
];
