<?php

namespace Modules\AiWorkflow\Services\Templates;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dựng mẫu WF #2 V2 độc lập với dump v21 và CSDL.
 * CÁC HÀM/METHOD TRONG FILE:
 * - buildGraph(): tạo node, dây nối và bố cục Canvas theo nghiệp vụ v21.
 * - buildSettings(): giữ cầu chì tick và giờ yên lặng.
 * - buildMetadata(): giữ mã quy trình, đặt tên phiên bản V2.
 * - node(), edge(): đóng gói cấu trúc node và cạnh.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Không có input; trả mảng, không I/O.
 * Có 19 node: 16 node v21 - 1 node trùng + 4 node mới theo đặc tả.
 * =====================================================================
 */
final class SalesConsultDesignV2GraphBuilder
{
    /** INPUT: Không có. OUTPUT: Graph V2; không đọc dump, không ghi CSDL. */
    public static function buildGraph(): array
    {
        return [
            'viewport' => ['x' => 40, 'y' => 100, 'zoom' => 0.26],
            'nodes' => [
                self::node('t1_entry_guard', 'trigger', [0, 220], [
                    'label' => 'Chào hỏi tự do · Lọc ý muốn lên đơn',
                    'trigger_type' => 'inbox_message',
                    'entry_mode' => 'buying_signal',
                    'allow_attachment_entry' => false,
                    'ai_entry_fallback' => true,
                    'buying_keywords' => ['đặt in', 'lên đơn', 'đặt hàng', 'chốt đơn', 'muốn đặt', 'muốn in', 'báo giá', 'in tem', 'decal', 'sticker', 'in ly', 'ly nhựa', 'menu', 'thiết kế', 'lên mẫu', 'mockup', 'vẽ logo'],
                    'entry_instruction' => 'Mở quy trình khi khách có ý muốn đặt in, hỏi báo giá, cần thiết kế để in, hoặc kể ý tưởng/nhu cầu làm bao bì, tem nhãn cho thương hiệu của mình, kể cả chưa chốt quy cách hay số lượng. Trả false khi: khách chào hỏi, hỏi giờ mở cửa, trò chuyện xã giao; khách gửi biên lai / ảnh chuyển khoản, báo đã thanh toán, hẹn giờ lấy hàng hoặc hỏi tình trạng đơn đã chốt. Khách chỉ gửi ảnh mà không rõ ý muốn in thì cũng trả false để Agent tư vấn hỏi tự nhiên.',
                ]),
                self::node('r1_intent_router', 'ai_router', [340, 220], [
                    'label' => 'Phân loại nhu cầu khách',
                    'enable_keyword_fast_path' => true,
                    'instruction' => 'Khách hỏi giá cụ thể, xin bảng giá / ảnh báo giá, hoặc nói rõ muốn đặt in / lên đơn -> bao_gia (luôn báo giá trước, chưa thiết kế ngay). Khiếu nại, xin chiết khấu sỉ hoặc đòi gặp nhân viên -> gap_nv. Khách mới hỏi tìm hiểu chung (chất liệu nào bền, dán ly đá dùng loại gì, in mấy ngày có, giao hàng ra sao, hỏi sản phẩm khác, còn phân vân, hoặc chỉ hẹn lấy hàng / thanh toán / cảm ơn cho đơn cũ) -> fallback (tư vấn tự do trước, không vội đẩy báo giá).',
                    'branches' => [
                        ['key' => 'bao_gia', 'label' => 'Hỏi giá / Đặt in / Cần thiết kế', 'description' => 'Khách hỏi giá, muốn đặt in, lên đơn, hoặc cần thiết kế mẫu để in.', 'keywords' => ['lên đơn', 'đặt hàng', 'đặt in', 'chốt đơn', 'muốn đặt', 'báo giá', 'thiết kế']],
                        ['key' => 'gap_nv', 'label' => 'Khiếu nại / Gặp nhân viên', 'description' => 'Khách khiếu nại, báo in lỗi, đòi gặp nhân viên hoặc xin giá sỉ.', 'keywords' => ['khiếu nại', 'in lỗi', 'gặp nhân viên', 'gặp chủ', 'giảm giá sỉ']],
                    ],
                ]),
                self::node('c_collect_order', 'collect_brief', [1360, 0], [
                    'label' => 'Gom thông số còn thiếu (sau chốt giá)',
                    'max_questions_per_turn' => 2,
                    'timeout_seconds' => 7200,
                    'inherit_channel_persona' => true,
                    'answer_side_questions' => true,
                    'instruction' => 'Khách đã biết giá sơ bộ và muốn làm tiếp. Lấy hết thông số đã có trong lịch sử chat, chỉ hỏi phần bắt buộc còn thiếu, hỏi ngắn và tự nhiên. Name card, card visit, danh thiếp: cỡ cố định, tự ghi size = "90x55mm", KHÔNG hỏi và không tự nhắc kích thước, cán mờ, 1 mặt hay 2 mặt với khách. KHÔNG hỏi số lượng: khách đã nói thì ghi, chưa nói thì để trống, shop hỏi sau khi khách duyệt mẫu. KHÔNG hỏi về file: chưa rõ hoặc khách gửi ảnh mẫu để làm theo thì tự ghi need_design = "Cần thiết kế mới"; chỉ ghi "Đã có file in" khi khách tự nói đã có file để in. KHÔNG hỏi gu, màu sắc hay phong cách ở bước này. Khách hỏi câu phụ thì trả lời tận tâm 1–2 câu trước rồi mới nhắc nhẹ phần còn thiếu, không hỏi lại nguyên văn câu vừa hỏi. Thông tin shop đã nói thì không tự nhắc lại.',
                    'slots' => [
                        ['key' => 'product_spec', 'label' => 'Sản phẩm & chất liệu/quy cách', 'type' => 'string', 'required' => true, 'hint' => 'Tem decal (ly đá/hộp khô), ly nhựa PP/PET hay menu?'],
                        ['key' => 'surface', 'label' => 'Dán lên sản phẩm gì (nếu là tem nhãn)', 'type' => 'string', 'required' => false, 'hint' => 'Chỉ dùng cho tem nhãn, VD ly trà sữa, hũ thủy tinh, hộp giấy'],
                        ['key' => 'print_color', 'label' => 'Màu in tem (nếu là tem nhãn)', 'type' => 'string', 'required' => false, 'hint' => 'Chỉ ghi nhận khi khách đặt tem nhãn (in màu hay trắng đen); mặc định in màu hoặc suy từ ảnh mẫu, KHÔNG bắt buộc hỏi nếu khách đặt ly/menu hoặc đã gửi mẫu màu'],
                        ['key' => 'size', 'label' => 'Kích thước / Dung tích', 'type' => 'string', 'required' => true, 'hint' => 'VD tem tròn 5cm, chữ nhật 4x6cm, ly 500ml, khổ A4. Tem nhãn thì ghi cả hình dáng. Name card, card visit, danh thiếp: tự ghi "90x55mm", KHÔNG hỏi khách.'],
                        ['key' => 'qty', 'label' => 'Số lượng đặt', 'type' => 'number', 'required' => false, 'min_value' => 1, 'hint' => 'Ghi lại nếu khách đã nói (vd 500, 1000). Chưa nói thì để trống, KHÔNG hỏi ở bước này'],
                        ['key' => 'need_design', 'label' => 'Tình trạng file thiết kế', 'type' => 'enum', 'enum' => ['Đã có file in', 'Cần thiết kế mới'], 'required' => true, 'hint' => 'KHÔNG hỏi khách. Chưa rõ hoặc khách gửi ảnh mẫu thì tự ghi "Cần thiết kế mới". Chỉ ghi "Đã có file in" khi khách tự nói đã có file để in.'],
                        ['key' => 'customer_phone', 'label' => 'Số điện thoại liên hệ', 'type' => 'phone', 'required' => false, 'hint' => 'SĐT để bên em xác nhận đơn khi chốt'],
                        ['key' => 'region', 'label' => 'Khu vực giao hàng', 'type' => 'string', 'required' => false, 'hint' => 'Ghi lại nếu khách có nói, không bắt buộc hỏi'],
                    ],
                ]),
                self::node('a_side_consult', 'agent_step', [680, 440], [
                    'label' => 'Agent Kênh: Tư vấn tự do & dẫn về đơn',
                    'agent_source' => 'channel',
                    'fallback_agent_code' => 'omni_inbox.sales_consultant',
                    'collaboration_mode' => 'reply_customer',
                    'consume_pending_attachments' => true,
                    'output_key' => 'side_consult_reply',
                    'skill_codes' => [],
                    'tool_keys' => [],
                    'wait_for_reply' => true,
                    'timeout_seconds' => 7200,
                    'confirmation_context' => 'Shop đang tư vấn thêm. Nếu shop đã báo giá trước đó (thông số hiện tại đã có kích thước hoặc số lượng) mà khách nói chốt / lấy / đặt thì là ĐỒNG Ý GIÁ ĐÃ BÁO',
                    'prompt_template' => SalesConsultDesignV2Prompts::A_SIDE_CONSULT_PROMPT_TEMPLATE . "\n\n" . SalesConsultDesignV2Prompts::QUOTE_RULES,
                    'followup_prompt_template' => SalesConsultDesignV2Prompts::QUOTE_RULES . "\n\n" . SalesConsultDesignV2Prompts::A_SIDE_CONSULT_FOLLOWUP_PROMPT_TEMPLATE,
                    'response_routes' => [
                        ['key' => 'chot_gia', 'label' => 'Khách chốt giá đã báo', 'description' => 'Khách ĐỒNG Ý mức giá shop đã báo và muốn đặt in, ví dụ: "ok chốt", "chốt 400 con đó nha", "lấy mức đó", "đặt luôn đi em". Nhắc lại số lượng cũ khi chốt vẫn chọn nhánh này. KHÔNG chọn khi khách chỉ nói "ok", "dạ", "cảm ơn" để đáp lời tư vấn, còn hỏi giá, chê đắt, còn suy nghĩ, hoặc chưa từng được báo giá.', 'keywords' => []],
                        ['key' => 'quay_lai_bao_gia', 'label' => 'Hỏi tiếp về giá đã báo', 'description' => 'Thông số hiện tại ĐÃ CÓ kích thước hoặc số lượng, hoặc khách nhắc tới giá đã báo, và khách hỏi tiếp về giá, muốn tính lại, đổi mẫu mã, chê đắt. Khách đồng ý chốt thì chọn chot_gia, KHÔNG chọn nhánh này.', 'keywords' => []],
                        ['key' => 'bao_gia', 'label' => 'Báo giá mới / muốn đặt in', 'description' => 'LẦN ĐẦU khách xin giá: thông số hiện tại còn trống và khách bắt đầu xin bảng giá, hỏi giá, muốn đặt in hoặc cần thiết kế mẫu. Đã có báo giá trước đó thì KHÔNG chọn nhánh này.', 'keywords' => []],
                        ['key' => 'hoi_them', 'label' => 'Tiếp tục tư vấn tự do', 'description' => 'Khách tiếp tục hỏi thêm, tìm hiểu chất liệu/quy trình/giao hàng, hoặc nói để xem thêm / còn phân vân.', 'keywords' => [], 'stay_on_node' => true],
                        ['key' => 'escalate', 'label' => 'Gặp nhân viên', 'keywords' => ['gặp nhân viên', 'khiếu nại', 'gặp chủ'], 'description' => 'Khách khiếu nại hoặc đòi gặp nhân viên thật.'],
                    ],
                    'default_response_handle' => 'hoi_them',
                    'watched_slots' => ['size', 'qty'],
                    'slot_change_instruction' => 'size gồm cả hình dáng. Khách cho biết kích thước hoặc số lượng, hoặc đổi sang con số khác để hỏi giá thì tính là có thay đổi. Nhưng khách đang chốt đặt và chỉ nhắc lại thông số cũ (ví dụ "ok chốt 400 con đó", "lấy như em báo") thì has_slot_change = false và chọn chot_gia.',
                    'response_router_instruction' => 'TRẢ LỜI THẬT NGẮN: JSON viết liền một dòng, không giải thích ngoài JSON. "reason" và "revision_note" mỗi mục TỐI ĐA 8 từ (không có gì đổi thì revision_note để chuỗi rỗng). Giá trị trong updated_slots chỉ ghi đúng thông số, tối đa 6 từ, không chép lại câu của khách.',
                ]),
                self::node('f_followup', 'followup_wait', [1700, 880], [
                    'label' => 'Nhắc nhẹ 1 lần rồi dừng',
                    'max_reminders' => 1,
                    'next_timeout_seconds' => 64800,
                    'delivery_mode' => 'auto_send',
                    'use_llm' => true,
                    'message_template' => 'Dạ mình còn cần em hỗ trợ thêm gì không ạ? Mình cứ nhắn em, em làm tiếp cho mình nha!',
                ]),
                self::node('a_design_specialist', 'agent_step', [3400, 220], [
                    'label' => 'Agent Thiết kế (Hậu trường)',
                    'agent_source' => 'fixed',
                    'agent_code' => 'visual_style.art_director',
                    'collaboration_mode' => 'background_return',
                    'output_key' => 'design_prompt',
                    'send_reply' => false,
                    'wait_for_reply' => false,
                    'skill_codes' => [],
                    'tool_keys' => ['studio.query_data'],
                    'prompt_template' => SalesConsultDesignV2Prompts::A_DESIGN_SPECIALIST_PROMPT_TEMPLATE,
                ]),
                self::node('a_channel_send_design', 'agent_step', [4080, 220], [
                    'label' => 'Gửi mẫu & chờ khách duyệt',
                    'agent_source' => 'channel',
                    'fallback_agent_code' => 'omni_inbox.sales_consultant',
                    'collaboration_mode' => 'reply_customer',
                    'consume_pending_attachments' => true,
                    'output_key' => 'design_delivery',
                    'skill_codes' => [],
                    'tool_keys' => [],
                    'wait_for_reply' => true,
                    'timeout_seconds' => 64800,
                    'confirmation_context' => 'Khách đã duyệt mẫu thiết kế, đã có số lượng và đồng ý tổng tiền để shop lên đơn',
                    'watched_slots' => ['product_spec', 'size', 'qty'],
                    'invalidate_state_keys' => ['design_prompt', 'design_image'],
                    'prompt_template' => SalesConsultDesignV2Prompts::A_CHANNEL_SEND_DESIGN_PROMPT_TEMPLATE,
                    'followup_prompt_template' => SalesConsultDesignV2Prompts::A_CHANNEL_SEND_DESIGN_FOLLOWUP_PROMPT_TEMPLATE,
                    'response_routes' => [
                        ['key' => 'duyet_mau', 'label' => 'Duyệt mẫu', 'description' => 'Khách ưng mẫu và đồng ý in theo mẫu này, không yêu cầu sửa gì.', 'keywords' => []],
                        ['key' => 'sua_mau', 'label' => 'Sửa mẫu', 'description' => 'Khách muốn sửa chữ, màu, bố cục, hình ảnh trên mẫu hoặc làm lại mẫu.', 'keywords' => []],
                        ['key' => 'tu_van_them', 'label' => 'Hỏi thêm', 'description' => 'Khách hỏi thêm hoặc nhắn điều khác, chưa duyệt và cũng chưa yêu cầu sửa.', 'keywords' => [], 'stay_on_node' => true],
                        ['key' => 'escalate', 'label' => 'Gặp nhân viên', 'keywords' => ['gặp nhân viên', 'khiếu nại', 'gặp chủ'], 'description' => 'Khách khiếu nại, đòi gặp nhân viên hoặc nhờ người thiết kế thật.'],
                    ],
                    'default_response_handle' => 'tu_van_them',
                    'slot_change_instruction' => 'Chỉ tính khi khách đổi sản phẩm, kích thước hoặc số lượng của đơn. Sửa chữ, màu, bố cục trên mẫu KHÔNG phải đổi thông số: chọn sua_mau.',
                    'response_router_instruction' => 'TRẢ LỜI THẬT NGẮN: JSON viết liền một dòng, không giải thích ngoài JSON. "reason" và "revision_note" mỗi mục TỐI ĐA 8 từ (không có gì đổi thì revision_note để chuỗi rỗng). Giá trị trong updated_slots chỉ ghi đúng thông số, tối đa 6 từ, không chép lại câu của khách.',
                ]),
                self::node('k_need_design', 'condition', [2380, 0], [
                    'label' => 'Khách cần thiết kế?',
                    'expression' => 'slots.need_design != null and str_contains(slots.need_design, "Cần thiết kế")',
                ]),
                self::node('h_escalate_staff', 'handoff_escalate', [2720, 660], [
                    'label' => 'Báo & Chờ nhân viên tư vấn',
                    'mode' => 'escalate',
                    'reason' => 'Vấn đề ngoài dữ liệu AI / giá 0đ / không rõ cách xử lý / lỗi công cụ hoặc khách yêu cầu gặp nhân viên.',
                    'reply_text' => 'Dạ phần này em xin phép báo lại bạn chuyên viên phụ trách kiểm tra kỹ và tư vấn trực tiếp cho anh/chị ngay ạ!',
                ]),
                self::node('a_quote_and_confirm', 'agent_step', [680, 0], [
                    'label' => 'Báo giá lượt đầu',
                    'agent_source' => 'channel',
                    'fallback_agent_code' => 'omni_inbox.sales_consultant',
                    'collaboration_mode' => 'reply_customer',
                    'consume_pending_attachments' => true,
                    'output_key' => 'quote_first',
                    'skill_codes' => [],
                    'tool_keys' => [],
                    'wait_for_reply' => true,
                    'timeout_seconds' => 7200,
                    'confirmation_context' => 'Khách đã biết giá sơ bộ và muốn làm tiếp hoặc nhờ lên mẫu, kể cả khi chưa chốt số lượng',
                    'watched_slots' => ['product_spec', 'surface', 'size', 'qty', 'region'],
                    'invalidate_state_keys' => ['order_draft'],
                    'prompt_template' => SalesConsultDesignV2Prompts::QUOTE_RULES . "\n\n" . SalesConsultDesignV2Prompts::A_QUOTE_AND_CONFIRM_PROMPT_TEMPLATE,
                    'followup_prompt_template' => SalesConsultDesignV2Prompts::QUOTE_RULES . "\n\n" . SalesConsultDesignV2Prompts::A_QUOTE_AND_CONFIRM_FOLLOWUP_PROMPT_TEMPLATE,
                    'response_routes' => [
                        ['key' => 'chot_gia', 'label' => 'Khách chốt giá', 'description' => 'Khách đồng ý giá và muốn đặt in ngay, ví dụ: "ok chốt", "lấy mức đó", "đặt luôn". KHÔNG chọn nhánh này nếu khách chỉ hỏi thêm, chê đắt, còn suy nghĩ, HOẶC khi khách / chủ shop yêu cầu gửi hoặc gửi lại bảng giá / ảnh báo giá để xem thêm (vd "khách cũng oke rồi nhưng gửi lại bảng giá cho khách xem" -> chọn tu_van_them để gửi bảng giá trước).', 'keywords' => []],
                        ['key' => 'tu_van_xen_ke', 'label' => 'Tư vấn xen kẽ ngoài lề', 'description' => 'Khách hỏi sâu ngoài lề (chất liệu, độ bền, chống nước, thời gian in, giao hàng/ship, địa chỉ xưởng, sản phẩm khác), hoặc đang phân vân / nói "để xem thêm" / chưa muốn chốt -> rẽ sang Agent tư vấn tự do không thúc đơn.', 'keywords' => []],
                        ['key' => 'tu_van_them', 'label' => 'Hỏi thêm về giá / gửi lại ảnh báo giá', 'description' => 'Khách hỏi thêm trực tiếp về giá, số tem trên tờ, yêu cầu gửi hoặc gửi lại bảng giá / ảnh báo giá (kể cả khi nói "oke rồi nhưng gửi lại bảng giá"), chê đắt hoặc nhắc thiết kế khi chưa chốt đơn.', 'keywords' => [], 'stay_on_node' => true],
                        ['key' => 'escalate', 'label' => 'Gặp nhân viên', 'keywords' => ['gặp nhân viên', 'khiếu nại', 'gặp chủ'], 'description' => 'Khách khiếu nại, xin chiết khấu riêng hoặc đòi gặp nhân viên thật.'],
                    ],
                    'default_response_handle' => 'tu_van_them',
                    'slot_change_instruction' => 'surface = sản phẩm được dán tem (ví dụ ly, hũ, bì chả ram); product_spec = loại tem / hàng cần in và chất liệu; size gồm cả hình dáng; region = khu vực khách ở. Khách cho biết lần đầu hoặc đổi một trong các thông số này thì tính là có thay đổi. Nhưng nếu khách đang đồng ý giá / chốt đặt và chỉ nhắc lại thông số cũ thì has_slot_change = false và chọn chot_gia.',
                    'response_router_instruction' => 'TRẢ LỜI THẬT NGẮN: JSON viết liền một dòng, không giải thích ngoài JSON. "reason" và "revision_note" mỗi mục TỐI ĐA 8 từ (không có gì đổi thì revision_note để chuỗi rỗng). Giá trị trong updated_slots chỉ ghi đúng thông số, tối đa 6 từ, không chép lại câu của khách.',
                ]),
                self::node('h_approval_order', 'handoff_escalate', [4760, 0], [
                    'label' => 'Báo nhân viên duyệt đơn',
                    'mode' => 'escalate',
                    'reason' => 'Khách đã chốt, cần kiểm tra và duyệt đơn nháp: {{ slots.product_spec }} - {{ slots.size }} - SL {{ slots.qty }}.',
                    'reply_text' => null,
                ]),
                self::node('a_create_draft_order', 'agent_step', [4420, 0], [
                    'label' => 'Tạo đơn nháp & phiếu báo giá',
                    'agent_source' => 'channel',
                    'fallback_agent_code' => 'omni_inbox.sales_consultant',
                    'collaboration_mode' => 'reply_customer',
                    'consume_pending_attachments' => true,
                    'output_key' => 'order_draft_reply',
                    'skill_codes' => [],
                    'tool_keys' => [],
                    'wait_for_reply' => false,
                    'prompt_template' => SalesConsultDesignV2Prompts::A_CREATE_DRAFT_ORDER_PROMPT_TEMPLATE,
                ]),
                self::node('a_gu_brief', 'agent_step', [2720, 220], [
                    'label' => 'Khai thác gu khách',
                    'agent_source' => 'channel',
                    'fallback_agent_code' => 'omni_inbox.sales_consultant',
                    'collaboration_mode' => 'reply_customer',
                    'consume_pending_attachments' => true,
                    'output_key' => 'gu_reply',
                    'wait_for_reply' => true,
                    'timeout_seconds' => 7200,
                    'skill_codes' => [],
                    'tool_keys' => [],
                    'watched_slots' => [],
                    'invalidate_state_keys' => [],
                    'default_response_handle' => 'bo_sung',
                    'confirmation_context' => 'Khách xác nhận nội dung in và hướng thiết kế shop vừa gửi lại',
                    'prompt_template' => SalesConsultDesignV2Prompts::A_GU_BRIEF_PROMPT_TEMPLATE,
                    'followup_prompt_template' => SalesConsultDesignV2Prompts::A_GU_BRIEF_FOLLOWUP_PROMPT_TEMPLATE,
                    'response_routes' => [
                        ['key' => 'chot_brief', 'label' => 'Khách xác nhận brief', 'description' => 'Khách xác nhận brief là đúng hoặc bảo cứ làm đi, ví dụ: "đúng rồi", "ok làm đi em", "cứ theo mẫu đó". Tin còn bổ sung hoặc sửa nội dung in thì KHÔNG chọn nhánh này.', 'keywords' => []],
                        ['key' => 'bo_sung', 'label' => 'Bổ sung / hỏi thêm', 'description' => 'Khách gửi logo, nội dung in, ảnh mẫu, chọn hướng thiết kế, sửa brief hoặc hỏi thêm.', 'keywords' => [], 'stay_on_node' => true],
                        ['key' => 'escalate', 'label' => 'Gặp nhân viên', 'keywords' => ['gặp nhân viên', 'khiếu nại', 'gặp chủ'], 'description' => 'Khách khiếu nại hoặc đòi gặp nhân viên thật.'],
                    ],
                    'response_router_instruction' => 'TRẢ LỜI THẬT NGẮN: JSON viết liền một dòng, không giải thích ngoài JSON. "reason" và "revision_note" mỗi mục TỐI ĐA 8 từ (không có gì đổi thì revision_note để chuỗi rỗng). Giá trị trong updated_slots chỉ ghi đúng thông số, tối đa 6 từ, không chép lại câu của khách.',
                ]),
                self::node('c_design_brief', 'collect_brief', [3060, 220], [
                    'label' => 'Ghi brief thiết kế',
                    'inherit_channel_persona' => true,
                    'answer_side_questions' => true,
                    'max_questions_per_turn' => 1,
                    'timeout_seconds' => 64800,
                    'instruction' => 'Khách vừa xác nhận brief. Tóm tắt từ lịch sử chat vào 2 trường, không hỏi lại điều đã có. Khách nói thẳng hoặc đã xác nhận brief thì KHÔNG đưa vào inferred_slots. Không tự thêm ý khách chưa nói. KHÔNG hỏi thêm về logo, màu, kiểu chữ hay phong cách. Nhắn khách thì KHÔNG dùng chữ "brief", chỉ nói "thông tin cần in" để lên mẫu.',
                    'slots' => [
                        ['key' => 'design_brief', 'label' => 'Brief thiết kế', 'type' => 'string', 'required' => false, 'hint' => 'Hướng thiết kế: theo ảnh mẫu khách gửi (tả rõ bố cục, màu, chi tiết của mẫu) hoặc nhóm gu đã chọn; logo; màu hoặc điểm cần tránh'],
                        ['key' => 'print_content', 'label' => 'Nội dung in', 'type' => 'string', 'required' => true, 'hint' => 'Chép nguyên văn chữ và số điện thoại cần in; khách chỉ in logo thì ghi "Chỉ in logo"'],
                    ],
                ]),
                self::node('a_quote_update', 'agent_step', [1020, 220], [
                    'label' => 'Cập nhật giá',
                    'agent_source' => 'channel',
                    'fallback_agent_code' => 'omni_inbox.sales_consultant',
                    'collaboration_mode' => 'reply_customer',
                    'consume_pending_attachments' => true,
                    'output_key' => 'quote_reply',
                    'skill_codes' => [],
                    'tool_keys' => [],
                    'wait_for_reply' => true,
                    'timeout_seconds' => 64800,
                    'confirmation_context' => 'Khách đã biết giá sơ bộ và muốn làm tiếp hoặc nhờ lên mẫu, kể cả khi chưa chốt số lượng',
                    'watched_slots' => ['product_spec', 'surface', 'size', 'qty', 'region'],
                    'invalidate_state_keys' => ['order_draft'],
                    'prompt_template' => SalesConsultDesignV2Prompts::QUOTE_RULES . "\n\n" . SalesConsultDesignV2Prompts::A_QUOTE_UPDATE_PROMPT_TEMPLATE,
                    'followup_prompt_template' => SalesConsultDesignV2Prompts::QUOTE_RULES . "\n\n" . SalesConsultDesignV2Prompts::A_QUOTE_AND_CONFIRM_FOLLOWUP_PROMPT_TEMPLATE,
                    'response_routes' => [
                        ['key' => 'chot_gia', 'label' => 'Khách chốt giá', 'description' => 'Khách đồng ý giá và muốn đặt in ngay, ví dụ: "ok chốt", "lấy mức đó", "đặt luôn". KHÔNG chọn nhánh này nếu khách chỉ hỏi thêm, chê đắt, còn suy nghĩ, HOẶC khi khách / chủ shop yêu cầu gửi hoặc gửi lại bảng giá / ảnh báo giá để xem thêm (vd "khách cũng oke rồi nhưng gửi lại bảng giá cho khách xem" -> chọn tu_van_them để gửi bảng giá trước).', 'keywords' => []],
                        ['key' => 'tu_van_xen_ke', 'label' => 'Tư vấn xen kẽ ngoài lề', 'description' => 'Khách hỏi sâu ngoài lề (chất liệu, độ bền, chống nước, thời gian in, giao hàng/ship, địa chỉ xưởng, sản phẩm khác), hoặc đang phân vân / nói "để xem thêm" / chưa muốn chốt -> rẽ sang Agent tư vấn tự do không thúc đơn.', 'keywords' => []],
                        ['key' => 'tu_van_them', 'label' => 'Hỏi thêm về giá / gửi lại ảnh báo giá', 'description' => 'Khách hỏi thêm trực tiếp về giá, số tem trên tờ, yêu cầu gửi hoặc gửi lại bảng giá / ảnh báo giá (kể cả khi nói "oke rồi nhưng gửi lại bảng giá"), chê đắt hoặc nhắc thiết kế khi chưa chốt đơn.', 'keywords' => [], 'stay_on_node' => true],
                        ['key' => 'escalate', 'label' => 'Gặp nhân viên', 'keywords' => ['gặp nhân viên', 'khiếu nại', 'gặp chủ'], 'description' => 'Khách khiếu nại, xin chiết khấu riêng hoặc đòi gặp nhân viên thật.'],
                    ],
                    'default_response_handle' => 'tu_van_them',
                    'slot_change_instruction' => 'surface = sản phẩm được dán tem (ví dụ ly, hũ, bì chả ram); product_spec = loại tem / hàng cần in và chất liệu; size gồm cả hình dáng; region = khu vực khách ở. Khách cho biết lần đầu hoặc đổi một trong các thông số này thì tính là có thay đổi. Nhưng nếu khách đang đồng ý giá / chốt đặt và chỉ nhắc lại thông số cũ thì has_slot_change = false và chọn chot_gia.',
                    'response_router_instruction' => 'TRẢ LỜI THẬT NGẮN: JSON viết liền một dòng, không giải thích ngoài JSON. "reason" và "revision_note" mỗi mục TỐI ĐA 8 từ (không có gì đổi thì revision_note để chuỗi rỗng). Giá trị trong updated_slots chỉ ghi đúng thông số, tối đa 6 từ, không chép lại câu của khách.',
                ]),
                self::node('k_has_phone', 'condition', [1700, 0], [
                    'label' => 'Khách đã cho SĐT?',
                    'expression' => 'slots.customer_phone != null and slots.customer_phone != ""',
                ]),
                self::node('t_sync_contact_phone', 'tool_action', [2040, 0], [
                    'label' => 'Đồng bộ SĐT vào CRM',
                    'tool_key' => 'omni_inbox.update_contact_info',
                    'output_key' => 'contact_sync',
                    'idempotency_mode' => 'per_brief_version',
                    'queue_attachments_for_channel' => false,
                    'arguments' => ['phone' => '{{ slots.customer_phone }}'],
                ]),
                self::node('ai_generate_design', 'ai_tool_action', [3740, 220], [
                    'label' => 'Sinh ảnh mẫu thiết kế AI',
                    'tool_key' => 'media.generate_image',
                    'output_key' => 'design_image',
                    'idempotency_mode' => 'none',
                    'queue_attachments_for_channel' => true,
                    'arguments' => ['prompt' => '{{ state.design_prompt.text }}', 'aspect_ratio' => '1:1', 'folder' => 'ai-generated', 'visibility' => 'public', 'title' => 'Mẫu thiết kế {{ slots.product_spec }}'],
                ]),
                self::node('h_escalate_design', 'handoff_escalate', [4080, 440], [
                    'label' => 'Chuyển NV thiết kế lên mẫu',
                    'mode' => 'escalate',
                    'reason' => 'Cần nhân viên thiết kế lên mẫu – Brief: {{ slots.design_brief }} | Nội dung in: {{ slots.print_content }}',
                    'reply_text' => 'Dạ em đã chuyển đầy đủ thông tin và nội dung in cho bạn thiết kế lên mẫu cho mình rồi ạ, có mẫu bên em gửi mình xem ngay nha!',
                ]),
            ],
            'edges' => [
                self::edge('t1_entry_guard', 'out', 'r1_intent_router', 'Có ý muốn đặt'),
                self::edge('r1_intent_router', 'bao_gia', 'a_quote_and_confirm', 'Báo giá trước'),
                self::edge('r1_intent_router', 'gap_nv', 'h_escalate_staff', 'Báo NV'),
                self::edge('r1_intent_router', 'fallback', 'a_side_consult', 'Tư vấn thêm'),
                self::edge('a_side_consult', 'bao_gia', 'a_quote_and_confirm', 'Muốn báo giá'),
                self::edge('a_side_consult', 'timeout', 'f_followup', 'Im 2h'),
                self::edge('a_side_consult', 'escalate', 'h_escalate_staff', 'Báo NV'),
                self::edge('a_quote_and_confirm', 'chot_gia', 'c_collect_order', 'Chốt giá'),
                self::edge('a_quote_and_confirm', 'slot_changed', 'a_quote_update', 'Có thêm thông tin'),
                self::edge('a_quote_and_confirm', 'timeout', 'f_followup', 'Im 2h'),
                self::edge('a_quote_and_confirm', 'escalate', 'h_escalate_staff', 'Báo NV'),
                self::edge('c_collect_order', 'complete', 'k_has_phone', 'Đủ thông tin'),
                self::edge('c_collect_order', 'timeout', 'f_followup', 'Im 2h'),
                self::edge('c_collect_order', 'escalate', 'h_escalate_staff', 'Báo NV'),
                self::edge('k_need_design', 'true', 'a_gu_brief', 'Cần thiết kế'),
                self::edge('k_need_design', 'false', 'a_create_draft_order', 'Đã có file'),
                self::edge('a_gu_brief', 'chot_brief', 'c_design_brief', 'Chốt brief'),
                self::edge('a_gu_brief', 'timeout', 'f_followup', 'Im 2h'),
                self::edge('a_gu_brief', 'escalate', 'h_escalate_staff', 'Báo NV'),
                self::edge('c_design_brief', 'complete', 'a_design_specialist', 'Đủ brief'),
                self::edge('c_design_brief', 'timeout', 'f_followup', 'Im 2h'),
                self::edge('c_design_brief', 'escalate', 'h_escalate_staff', 'Báo NV'),
                self::edge('a_design_specialist', 'next', 'ai_generate_design', 'Tạo ảnh mẫu'),
                self::edge('a_channel_send_design', 'duyet_mau', 'a_create_draft_order', 'Duyệt mẫu'),
                self::edge('a_channel_send_design', 'sua_mau', 'a_design_specialist', 'Sửa mẫu'),
                self::edge('a_channel_send_design', 'slot_changed', 'a_quote_update', 'Đổi thông số: báo giá lại'),
                self::edge('a_channel_send_design', 'timeout', 'f_followup', 'Im 2h'),
                self::edge('a_channel_send_design', 'escalate', 'h_escalate_staff', 'Báo NV'),
                self::edge('a_create_draft_order', 'next', 'h_approval_order', 'Báo NV duyệt'),
                self::edge('a_create_draft_order', 'escalate', 'h_escalate_staff', 'Gặp nhân viên'),
                self::edge('a_quote_update', 'slot_changed', 'a_quote_update', 'Có thêm thông tin'),
                self::edge('a_quote_update', 'chot_gia', 'c_collect_order', 'Chốt giá'),
                self::edge('a_quote_update', 'timeout', 'f_followup', 'Im 2h'),
                self::edge('a_quote_update', 'escalate', 'h_escalate_staff', 'Báo NV'),
                self::edge('a_quote_and_confirm', 'tu_van_xen_ke', 'a_side_consult', 'Tư vấn xen kẽ'),
                self::edge('a_quote_update', 'tu_van_xen_ke', 'a_side_consult', 'Tư vấn xen kẽ'),
                self::edge('a_side_consult', 'quay_lai_bao_gia', 'a_quote_update', 'Quay lại báo giá'),
                self::edge('a_side_consult', 'chot_gia', 'c_collect_order', 'Chốt giá'),
                self::edge('a_side_consult', 'slot_changed', 'a_quote_update', 'Cho / đổi kích thước, số lượng'),
                self::edge('k_has_phone', 'true', 't_sync_contact_phone', 'Có SĐT'),
                self::edge('k_has_phone', 'false', 'k_need_design', 'Chưa có SĐT'),
                self::edge('t_sync_contact_phone', 'success', 'k_need_design', 'Đã đồng bộ'),
                self::edge('t_sync_contact_phone', 'error', 'k_need_design', 'Bỏ qua lỗi đồng bộ'),
                self::edge('ai_generate_design', 'success', 'a_channel_send_design', 'Có ảnh mẫu'),
                self::edge('ai_generate_design', 'error', 'h_escalate_design', 'Lỗi tạo ảnh: chuyển NV thiết kế'),
            ],
        ];
    }

    /** INPUT: Không có. OUTPUT: Cấu hình giữ nguyên v21. */
    public static function buildSettings(): array
    {
        return ['max_steps_per_tick' => 15, 'quiet_hours' => [
            'enabled' => true, 'start' => '22:00', 'end' => '08:00',
            'resume_after' => '08:05', 'timezone' => 'Asia/Ho_Chi_Minh',
        ]];
    }

    /** INPUT: Không có. OUTPUT: Mã ổn định, tên và mô tả V2; không xuất bản. */
    public static function buildMetadata(): array
    {
        return [
            'code' => 'sales_order_flex_consult_design_copy',
            'name' => 'Quy trình In KTS: Báo giá → Chốt giá → Khai thác gu → Thiết kế (V2)',
            'description' => 'Báo giá, chốt thông số, đồng bộ SĐT CRM; khai thác gu, tạo mẫu AI, duyệt mẫu và chuyển nhân viên duyệt đơn nháp.',
        ];
    }

    /** INPUT: ID, loại, tọa độ và cấu hình. OUTPUT: Node Canvas. */
    private static function node(string $id, string $type, array $position, array $data): array
    {
        return ['id' => $id, 'type' => $type, 'position' => ['x' => $position[0], 'y' => $position[1]], 'data' => $data];
    }

    /** INPUT: Nguồn, cổng, đích và nhãn. OUTPUT: Cạnh có ID ổn định và duy nhất. */
    private static function edge(string $source, string $handle, string $target, string $label): array
    {
        return ['id' => $source . '_' . $handle . '_' . $target, 'source' => $source,
            'sourceHandle' => $handle, 'target' => $target, 'label' => $label];
    }
}
