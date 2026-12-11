<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Overlay cấu hình DNA chuyên biệt cho loại nội dung
 * `sales_consultation` (Văn phong tư vấn bán hàng / CSKH Inbox).
 * =====================================================================
 *
 * Loại bỏ 2 trục bài viết dài (`rhetoric_reasoning`, `discourse_structure`) và
 * thay bằng 2 trục chuyên biệt cho hội thoại bán hàng:
 * - `sales_consultation_flow`: Kỹ thuật mở lời, hỏi nhu cầu, trình bày giá trị & chốt bước tiếp.
 * - `objection_and_trust`    : Cách xử lý từ chối (giá/chần chừ), dẫn chứng & tạo niềm tin.
 * =====================================================================
 */

return [
    'remove_sections' => ['rhetoric_reasoning', 'discourse_structure'],

    'section_order' => [
        'persona_stance',
        'tone_emotion',
        'syntax_cadence',
        'lexicon_mechanics',
        'sales_consultation_flow',
        'objection_and_trust',
        'guardrails_anchors',
    ],

    'sections' => [
        'persona_stance' => [
            'label'       => '1. Vai vế Tư vấn viên & Xưng hô với Khách',
            'tab_label'   => 'Vai vế & Xưng hô',
            'description' => 'Vị thế nhân viên tư vấn (lễ phép, thân thiện hay chuyên gia) và cặp xưng hô cố định với khách hàng.',
            'fields'      => [
                'author_role' => [
                    'options'       => ['brand_host', 'trusted_expert', 'peer_storyteller', 'mentor_advisor'],
                    'option_labels' => [
                        'brand_host'       => 'Tư vấn viên / Chủ shop gần gũi, chu đáo',
                        'trusted_expert'   => 'Chuyên viên tư vấn am hiểu kỹ thuật/chuyên môn',
                        'peer_storyteller' => 'Người bạn đồng hành gợi ý chọn lựa phù hợp',
                        'mentor_advisor'   => 'Cố vấn giải pháp giàu kinh nghiệm',
                    ],
                    'ai_instruction' => 'Xác định vai vế của nhân viên tư vấn khi nhắn tin với khách hàng từ mẫu tin nhắn Sale.',
                ],
                'self_pronouns' => [
                    'ai_instruction' => 'Trích nguyên văn cách Sale tự xưng với khách (vd: "mình", "bên mình", "em", "bên em", "shop"). Không tự bịa nếu không xuất hiện.',
                ],
                'audience_pronouns' => [
                    'ai_instruction' => 'Trích nguyên văn danh xưng chung Sale gọi khách hàng (vd: "bạn", "anh/chị", "anh", "chị", "em"). KHÔNG đưa tên riêng của khách (vd: "chị Thùy") vào danh sách này.',
                ],
                'pronoun_pairing_rules' => [
                    'type'             => 'object_list',
                    'enabled'          => true,
                    'label'            => 'Quy tắc ghép cặp xưng hô tương xứng',
                    'supports_state'   => true,
                    'max_items'        => 8,
                    'item_fields'      => [
                        'self_pronoun'     => ['type' => 'string', 'label' => 'Tự xưng (vd: mình, em)'],
                        'audience_pronoun' => ['type' => 'string', 'label' => 'Gọi khách (vd: bạn, anh/chị)'],
                        'context'          => ['type' => 'string', 'label' => 'Ngữ cảnh áp dụng'],
                    ],
                    'ai_instruction'   => 'Lập bảng ghép cặp 1-1 tương xứng giữa cách Sale tự xưng và cách gọi khách theo từng ngữ cảnh quan sát được (vd: tự xưng "mình" ↔ gọi "bạn" với khách mới; tự xưng "em" ↔ gọi "anh/chị" khi khách xưng anh/chị). KHÔNG bao giờ ghép lệch vai như "em" ↔ "bạn" hoặc "chị" ↔ "bạn".',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Cặp xưng hô bắt buộc ({{context}}): tự xưng "{{self_pronoun}}" ↔ gọi khách "{{audience_pronoun}}".',
                    'ui'               => ['widget' => 'object-list', 'cols' => 12],
                ],
            ],
        ],
        'syntax_cadence' => [
            'label'       => '3. Nhịp Chat & Độ gọn tin nhắn',
            'tab_label'   => 'Nhịp Chat',
            'description' => 'Độ dài mỗi lượt phản hồi trên Messenger/Zalo, cách chia ý ngắn gọn dễ đọc trên màn hình điện thoại.',
            'fields'      => [
                'bubble_split_strategy' => [
                    'type'             => 'enum',
                    'enabled'          => true,
                    'label'            => 'Nhịp chia bong bóng chat',
                    'supports_state'   => true,
                    'options'          => ['single_message', 'natural_by_intent', 'quick_chat_bubbles'],
                    'option_labels'    => [
                        'single_message'     => 'Gọn 1 tin duy nhất (không tách thành nhiều bong bóng)',
                        'natural_by_intent'  => 'Linh hoạt tự nhiên (câu ngắn giữ 1 tin; chỉ tách 2–3 đoạn khi có nhiều ý rõ)',
                        'quick_chat_bubbles' => 'Thoáng kiểu chat nhanh (ưu tiên tách 2–3 tin ngắn 1–2 câu theo từng ý)',
                    ],
                    'ai_instruction'   => 'Quan sát thói quen nhắn tin của Sale trong mẫu: gom hết vào 1 tin nhắn duy nhất, linh hoạt giữ 1 tin khi ngắn và tách 2–3 đoạn khi có nhiều ý rõ, hay thường nhắn nhiều tin rất ngắn nối tiếp nhau.',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Nhịp chia bong bóng chat: {{value}}.',
                    'ui'               => ['widget' => 'select', 'cols' => 6],
                ],
            ],
        ],
        'lexicon_mechanics' => [
            'label'       => '4. Ngôn từ Chăm sóc khách & Kính ngữ',
            'tab_label'   => 'Ngôn từ & Kính ngữ',
            'description' => 'Cách dùng kính ngữ/trợ từ tạo thiện cảm (dạ, vâng, ạ, nhé, nha), cụm cửa miệng và mật độ emoji.',
            'fields'      => [
                'particles_and_fillers' => [
                    'label'          => 'Kính ngữ & trợ từ thiện cảm',
                    'ai_instruction' => 'Trích đúng các kính ngữ/trợ từ Sale dùng trong mẫu (vd: "dạ", "vâng", "ạ", "nhé", "nha", "liền").',
                ],
            ],
        ],
        'sales_consultation_flow' => [
            'label'       => '5. Kỹ thuật Tư vấn & Điều hướng Chốt đơn',
            'tab_label'   => 'Tư vấn & Chốt đơn',
            'icon'        => 'tabler-message-chatbot',
            'description' => 'Nhịp chào hỏi, cách hỏi khai thác nhu cầu, trình bày lợi ích sản phẩm và chốt bước tiếp theo.',
            'fields'      => [
                'chat_opening_warmth' => [
                    'type'             => 'enum',
                    'enabled'          => true,
                    'label'            => 'Cách mở lời chào & Tạo thiện cảm',
                    'supports_state'   => true,
                    'options'          => ['warm_polite_greeting', 'confirm_need_immediately', 'compliment_and_welcome', 'direct_concise_answer'],
                    'option_labels'    => [
                        'warm_polite_greeting'     => 'Chào hỏi lễ phép, xưng tên/shop nhẹ nhàng trước khi vào ý',
                        'confirm_need_immediately' => 'Chào ngắn + xác nhận ngay sản phẩm/nhu cầu khách vừa hỏi',
                        'compliment_and_welcome'   => 'Thân thiện, khen khéo gu/lựa chọn của khách rồi tư vấn',
                        'direct_concise_answer'    => 'Đi thẳng vào câu trả lời ngay, không rào đón',
                    ],
                    'ai_instruction'   => 'Quan sát câu mở đầu của tư vấn viên trong các mẫu phản hồi khách hàng.',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Cách mở lời tư vấn: {{value}}.',
                    'ui'               => ['widget' => 'select', 'cols' => 6],
                ],
                'discovery_questioning' => [
                    'type'             => 'enum',
                    'enabled'          => true,
                    'label'            => 'Kỹ thuật hỏi khai thác nhu cầu',
                    'supports_state'   => true,
                    'options'          => ['single_gentle_question', 'guided_2_3_choices', 'answer_first_then_ask', 'minimal_questions'],
                    'option_labels'    => [
                        'single_gentle_question' => 'Hỏi 1 câu ngắn dễ trả lời để không làm khách ngại',
                        'guided_2_3_choices'     => 'Đưa 2–3 lựa chọn gợi ý sẵn để khách chọn nhanh',
                        'answer_first_then_ask'  => 'Trả lời đầy đủ ý khách hỏi trước rồi mới hỏi thêm nhu cầu',
                        'minimal_questions'      => 'Ít hỏi lại, tập trung cung cấp thông tin trọn vẹn',
                    ],
                    'ai_instruction'   => 'Phân tích cách Sale đặt câu hỏi tìm hiểu nhu cầu/ngân sách/tình trạng của khách.',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Cách hỏi khai thác nhu cầu: {{value}}.',
                    'ui'               => ['widget' => 'select', 'cols' => 6],
                ],
                'value_framing' => [
                    'type'             => 'enum',
                    'enabled'          => true,
                    'label'            => 'Cách trình bày Giá trị & Giải pháp',
                    'supports_state'   => true,
                    'options'          => ['benefit_matched_to_need', 'concise_bullet_specs', 'price_with_value_anchor', 'comparison_guidance'],
                    'option_labels'    => [
                        'benefit_matched_to_need' => 'Gắn lợi ích sản phẩm đúng với nhu cầu khách vừa nêu',
                        'concise_bullet_specs'    => 'Tách gạch đầu dòng ngắn 2–3 điểm nổi bật dễ quét',
                        'price_with_value_anchor' => 'Nêu giá đi kèm giá trị/ưu đãi/bảo hành nhận được',
                        'comparison_guidance'     => 'So sánh giúp khách dễ chọn giữa các phân khúc/mẫu',
                    ],
                    'ai_instruction'   => 'Quan sát cách Sale giới thiệu sản phẩm/dịch vụ để thuyết phục khách.',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Cách trình bày giải pháp/sản phẩm: {{value}}.',
                    'ui'               => ['widget' => 'select', 'cols' => 6],
                ],
                'closing_conversion_cta' => [
                    'type'             => 'enum',
                    'enabled'          => true,
                    'label'            => 'Cách điều hướng Chốt đơn / Bước tiếp',
                    'supports_state'   => true,
                    'options'          => ['soft_option_close', 'ask_contact_info_gently', 'offer_demo_or_sample', 'urgency_with_politeness'],
                    'option_labels'    => [
                        'soft_option_close'       => 'Chốt mềm bằng lựa chọn ("Anh/chị lấy mẫu A hay B để em giữ...")',
                        'ask_contact_info_gently' => 'Xin nhẹ SĐT/địa chỉ hoặc hẹn gọi tư vấn chi tiết',
                        'offer_demo_or_sample'    => 'Mời gửi ảnh thật/mẫu thử/báo giá chi tiết trước khi chốt',
                        'urgency_with_politeness' => 'Nhắc nhẹ ưu đãi/tồn kho có hạn nhưng giữ thái độ tôn trọng',
                    ],
                    'ai_instruction'   => 'Phân tích câu chốt cuối lượt tin nhắn của tư vấn viên.',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Cách điều hướng chốt bước tiếp theo: {{value}}.',
                    'ui'               => ['widget' => 'select', 'cols' => 6],
                ],
                'consultation_flow_notes' => [
                    'type'             => 'textarea',
                    'enabled'          => true,
                    'label'            => 'Kịch bản dẫn dắt 1 lượt trả lời chuẩn',
                    'supports_state'   => true,
                    'max_length'       => 500,
                    'ai_instruction'   => 'Tóm tắt công thức sắp xếp 1 tin nhắn tư vấn chuẩn của mẫu (Chào & Đồng cảm → Giải đáp/Gợi ý → Câu hỏi chốt).',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Công thức cấu trúc tin nhắn tư vấn: {{value}}',
                    'ui'               => ['widget' => 'textarea', 'rows' => 2, 'cols' => 12],
                ],
            ],
        ],
        'objection_and_trust' => [
            'label'       => '6. Xử lý Từ chối & Tạo Niềm tin',
            'tab_label'   => 'Xử lý Từ chối',
            'icon'        => 'tabler-shield-heart',
            'description' => 'Cách Sale đồng cảm giải tỏa khi khách chê đắt/do dự, đưa bảo chứng tin cậy và giữ nguyên tắc trung thực.',
            'fields'      => [
                'objection_handling_style' => [
                    'type'             => 'enum',
                    'enabled'          => true,
                    'label'            => 'Chiến lược xử lý Từ chối / Do dự',
                    'supports_state'   => true,
                    'options'          => ['empathy_then_reframe_value', 'offer_lower_tier_alternative', 'social_proof_and_guarantee', 'no_pressure_keep_door_open'],
                    'option_labels'    => [
                        'empathy_then_reframe_value'   => 'Đồng cảm trước rồi giải thích lại giá trị/độ bền tương xứng',
                        'offer_lower_tier_alternative' => 'Linh hoạt gợi ý phương án/gói phù hợp ngân sách hơn',
                        'social_proof_and_guarantee'   => 'Nhấn mạnh chính sách bảo hành/đổi trả/phản hồi khách cũ',
                        'no_pressure_keep_door_open'   => 'Tôn trọng quyết định khách, không chèo kéo, giữ kết nối nhẹ',
                    ],
                    'ai_instruction'   => 'Quan sát cách tư vấn viên phản hồi khi khách băn khoăn về giá, chất lượng hoặc cần thời gian cân nhắc.',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Chiến lược xử lý từ chối: {{value}}.',
                    'ui'               => ['widget' => 'select', 'cols' => 6],
                ],
                'trust_signals' => [
                    'type'             => 'multi_enum',
                    'enabled'          => true,
                    'label'            => 'Yếu tố tạo Niềm tin hay dùng',
                    'supports_state'   => true,
                    'max_items'        => 4,
                    'options'          => ['warranty_or_return_policy', 'real_photo_or_video_offer', 'transparent_pricing', 'customer_feedback_mention', 'expert_explanation'],
                    'option_labels'    => [
                        'warranty_or_return_policy' => 'Nhắc rõ cam kết bảo hành / đổi trả',
                        'real_photo_or_video_offer' => 'Chủ động gửi ảnh thật / video quay cận',
                        'transparent_pricing'       => 'Báo giá minh bạch, không phí ẩn',
                        'customer_feedback_mention' => 'Chia sẻ trải nghiệm khách hàng đã dùng',
                        'expert_explanation'        => 'Giải thích cặn kẽ thông số/chất liệu để khách yên tâm',
                    ],
                    'ai_instruction'   => 'Chọn 1–3 cách tạo uy tín xuất hiện thực tế trong các mẫu tư vấn.',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Điểm tựa tạo niềm tin ưu tiên: {{value}}.',
                    'ui'               => ['widget' => 'multi-select', 'cols' => 6],
                ],
                'sales_guardrail_notes' => [
                    'type'             => 'textarea',
                    'enabled'          => true,
                    'label'            => 'Nguyên tắc giữ chuẩn mực Tư vấn viên',
                    'supports_state'   => true,
                    'max_length'       => 450,
                    'ai_instruction'   => 'Ghi chú thái độ kiên nhẫn, trung thực về giá/tồn kho hoặc lúc nào nên hẹn nhân viên chuyên sâu hỗ trợ thêm.',
                    'compile_mode'     => 'include',
                    'compile_template' => 'Nguyên tắc tư vấn viên: {{value}}',
                    'ui'               => ['widget' => 'textarea', 'rows' => 2, 'cols' => 12],
                ],
            ],
        ],
    ],

    'extra_fields' => [
        'channel_adaptations' => [
            'ai_instruction' => 'Gợi ý tối đa 4 cách áp dụng giọng tư vấn này trên Facebook Messenger, Zalo OA, TikTok/Shopee Chat hoặc Tin nhắn SMS/CSKH.',
        ],
    ],
];
