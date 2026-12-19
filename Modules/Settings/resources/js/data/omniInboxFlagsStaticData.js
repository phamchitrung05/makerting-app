/*
 * =====================================================================
 * CHỨC NĂNG FILE: Danh mục metadata các cờ (Flags) của module OmniInbox
 * phục vụ tab "Danh mục Cờ" trong Cài đặt hệ thống (`OmniInboxFlagsTab.vue`).
 * =====================================================================
 *
 * Phân tách rõ 3 nhóm cờ để lập trình viên dễ tra cứu:
 * 1. POLICY_FLAG_ITEMS  : Cờ công tắc chính sách — cho phép bật/tắt trên UI.
 * 2. OUTPUT_FLAG_ITEMS  : Cờ đầu ra JSON (Output Contract) — chỉ xem (disabled).
 * 3. RUNTIME_FLAG_ITEMS : Cờ trạng thái & ngữ cảnh chạy — chỉ xem (disabled).
 * =====================================================================
 */

export const POLICY_FLAG_ITEMS = [
  {
    key: 'allow_ai_silence',
    label: 'Cho phép AI chủ động im lặng',
    description: 'Bật để AI được đặt should_reply = false khi khách chỉ nhắn xác nhận ngắn ("ok", "dạ", cảm ơn, sticker) hoặc câu trả lời sắp lặp ý cũ. Tắt để luôn giữ phản hồi / nháp.',
    scope: 'Global → Kênh',
    source: 'OmniInboxSettings · ConversationClosureRule · ConversationAiOrchestrator',
  },
  {
    key: 'reply_quote_enabled',
    label: 'Cho phép trích dẫn tin gốc (Reply Quote)',
    description: 'Chèn hướng dẫn để AI gọi tool omni_inbox.reply_quote kèm [#ID] khi cần trả lời đúng từng ý/ảnh khách gửi.',
    scope: 'Global',
    source: 'OmniInboxSettings · ReplyQuoteRule',
    hasConfig: true,
  },
  {
    key: 'ai_auto_generate_image',
    label: 'Cho phép AI tự sinh ảnh mockup',
    description: 'Cho phép Agent gọi media.generate_image kèm Visual Style khi khách yêu cầu xem mẫu/concept minh họa.',
    scope: 'Global → Kênh',
    source: 'OmniInboxSettings · ConversationAiOrchestrator',
  },
  {
    key: 'rolling_summary_enabled',
    label: 'Bật Tóm tắt cuốn chiếu dài hạn (Rolling Summary)',
    description: 'Tự động nén lịch sử cũ chạy nền bằng Model Phân tích để AI giữ ngữ cảnh giá báo & quy cách xuyên suốt hội thoại dài.',
    scope: 'Global',
    source: 'OmniInboxSettings · ConversationRollingSummaryService',
    hasConfig: true,
  },
  {
    key: 'escalate_notify_enabled',
    label: 'Gửi cảnh báo TaskCenter khi chuyển giao nhân viên',
    description: 'Tạo thông báo/task trên TaskCenter khi AI gọi tool omni_inbox.escalate_to_staff.',
    scope: 'Global',
    source: 'OmniInboxSettings · EscalateToStaffTool',
  },
  {
    key: 'double_check_after_llm',
    label: 'Kiểm tra chốt chặn A2 sau Vision & sau LLM',
    description: 'Kiểm tra lại debounce_token và trạng thái nhân viên trước khi gọi LLM/gửi tin để không gửi đè câu lỗi thời.',
    scope: 'Global',
    source: 'OmniInboxSettings · ConversationAiOrchestrator',
  },
  {
    key: 'single_worker_per_conversation',
    label: 'Khóa 1 worker / 1 ô chat (WithoutOverlapping)',
    description: 'Mỗi hội thoại chỉ chạy tối đa 1 tiến trình AI tại một thời điểm để an toàn tool và tiết kiệm token.',
    scope: 'Global',
    source: 'OmniInboxSettings · ProcessInboundDebounceJob',
  },
]

export const OUTPUT_FLAG_ITEMS = [
  {
    key: 'should_reply',
    layer: 'chat_envelope',
    layerLabel: 'Khung chat chung',
    layerColor: 'primary',
    type: 'boolean',
    label: 'Có trả lời khách hay chủ động im lặng',
    description: 'true = gửi tin (hoặc lưu nháp). false = im lặng kết thúc lượt (không gửi tin, không tạo nháp rỗng, vẫn lưu phân tích).',
    source: 'SalesConsultantPreset::chatEnvelopeProperties()',
  },
  {
    key: 'silence_reason',
    layer: 'chat_envelope',
    layerLabel: 'Khung chat chung',
    layerColor: 'primary',
    type: 'string',
    label: 'Lý do chủ động im lặng',
    description: 'Chuỗi tiếng Việt ghi lý do khi should_reply = false (phục vụ log/trace); để rỗng "" khi trả lời bình thường.',
    source: 'SalesConsultantPreset::chatEnvelopeProperties()',
  },
  {
    key: 'reply_text',
    layer: 'chat_envelope',
    layerLabel: 'Khung chat chung',
    layerColor: 'primary',
    type: 'string',
    label: 'Nội dung tin nhắn gửi khách',
    description: 'Văn bản tiếng Việt trả lời trực tiếp cho khách hàng; bắt buộc rỗng "" khi should_reply = false hoặc analysis_only = true.',
    source: 'SalesConsultantPreset::chatEnvelopeProperties()',
  },
  {
    key: 'summary',
    layer: 'chat_envelope',
    layerLabel: 'Khung chat chung',
    layerColor: 'primary',
    type: 'string',
    label: 'Tóm tắt diễn biến mới',
    description: 'Tóm tắt 2–4 câu phần tin mới phát sinh sau mốc nhân viên đã xem (lưu vào ai_insights_json). Ô chat nào cũng cần ghi nhớ.',
    source: 'SalesConsultantPreset::chatEnvelopeProperties()',
  },
  {
    key: 'stage_updates',
    layer: 'sales_business',
    layerLabel: 'Nghiệp vụ bán hàng',
    layerColor: 'info',
    type: 'object',
    label: 'Cập nhật Bộ sườn Công việc 3 chặng',
    description: '3 cờ boolean: collect_customer_info (thông tin/nhu cầu), consult_and_close (tư vấn & chốt đơn), after_sales_care (hậu mãi).',
    source: 'SalesConsultantPreset::salesBusinessProperties()',
  },
  {
    key: 'next_actions',
    layer: 'sales_business',
    layerLabel: 'Nghiệp vụ bán hàng',
    layerColor: 'info',
    type: 'array',
    label: 'Đề xuất hành động tiếp theo',
    description: 'Danh sách 1–3 việc cụ thể cho nhân viên kèm stage_key, category (sales|crm|ops) và priority (high|normal).',
    source: 'SalesConsultantPreset::salesBusinessProperties()',
  },
  {
    key: 'structured',
    layer: 'post_processor',
    layerLabel: 'Hậu xử lý nội bộ',
    layerColor: 'secondary',
    type: 'boolean',
    label: 'Đã parse JSON cấu trúc thành công',
    description: 'Cờ do AiReplyPostProcessor gắn để biết phản hồi từ LLM có khớp JSON chuẩn hay fallback về text thuần.',
    source: 'AiReplyPostProcessor::parseAgentOutput()',
  },
  {
    key: 'malformed_json_blocked',
    layer: 'post_processor',
    layerLabel: 'Hậu xử lý nội bộ',
    layerColor: 'secondary',
    type: 'boolean',
    label: 'Chặn gửi JSON lỗi cú pháp',
    description: 'true khi LLM/proxy trả JSON cụt/lỗi mà không trích xuất được reply_text hợp lệ — hệ thống chặn gửi thẳng cho khách.',
    source: 'AiReplyPostProcessor::recoverFromMalformedStructuredJson()',
  },
]

export const RUNTIME_FLAG_ITEMS = [
  {
    key: 'ai_mode',
    type: 'enum',
    values: 'ai_auto | ai_draft | human_takeover',
    label: 'Chế độ điều phối AI của hội thoại',
    description: 'Quyết định AI tự động gửi 24/7, chỉ soạn nháp chờ duyệt hay tạm giao toàn quyền cho nhân viên.',
    source: 'InboxConversation · ConversationAiMode',
  },
  {
    key: 'ai_paused_until',
    type: 'datetime|null',
    values: 'Mốc giờ ISO',
    label: 'Hạn tạm dừng AI',
    description: 'Tự đặt khi nhân viên/chủ shop nhắn tay; AI không tự trả lời cho tới khi quá mốc giờ này.',
    source: 'InboxConversation · ConversationMessageController',
  },
  {
    key: 'needs_human_attention',
    type: 'boolean',
    values: 'true | false',
    label: 'Cảnh báo cần nhân viên xử lý',
    description: 'Được tool omni_inbox.escalate_to_staff bật kèm escalation_reason khi khách khiếu nại hoặc vượt thẩm quyền AI.',
    source: 'InboxConversation · EscalateToStaffTool',
  },
  {
    key: 'analysis_only',
    type: 'boolean',
    values: 'true | false',
    label: 'Chế độ chỉ phân tích ngầm',
    description: 'Bật khi hội thoại đang human_takeover/tạm dừng hoặc nhóm không cho phép trả lời; chỉ cập nhật summary/checklist, cấm gửi tin.',
    source: 'ScheduleInboundAiDebounce · AgentRuleContextDto',
  },
  {
    key: 'force_draft_only',
    type: 'boolean',
    values: 'true | false',
    label: 'Tạo nháp thủ công bởi nhân viên',
    description: 'Bỏ qua tạm dừng/human_takeover và tắt luật im lặng để luôn trả về gợi ý nháp cho nhân viên duyệt.',
    source: 'ConversationAiOrchestrator · AgentRuleContextDto',
  },
  {
    key: 'is_training',
    type: 'boolean',
    values: 'true | false',
    label: 'Đánh dấu Phòng Train AI',
    description: 'Cô lập hoàn toàn khỏi luồng AI tư vấn bán hàng & chặn escalate_to_staff.',
    source: 'InboxConversation::isInternalAssistantRoom()',
  },
  {
    key: 'is_executive_room',
    type: 'boolean',
    values: 'true | false',
    label: 'Đánh dấu Phòng Điều hành Center Agent',
    description: 'Chuyển sang luồng riêng ExecutiveZaloBridgeService, không đi qua ConversationAiOrchestrator.',
    source: 'InboxConversation::isInternalAssistantRoom()',
  },
  {
    key: 'isGroup',
    type: 'boolean',
    values: 'thread_type === "group"',
    label: 'Ngữ cảnh Nhóm chat 3 bên',
    description: 'Kích hoạt GroupChatBehaviorRule, bảo vệ SĐT Chủ shop/Nhân viên và nhánh nhóm khi im lặng.',
    source: 'AgentRuleContextDto',
  },
  {
    key: 'isFirstOutboundReply',
    type: 'boolean',
    values: 'true | false',
    label: 'Lượt phản hồi đầu tiên của shop',
    description: 'Quyết định FirstReplyGreetingRule có chèn lời chào mở đầu hay tiếp mạch tự nhiên.',
    source: 'AgentMemoryAssembler · FirstReplyGreetingRule',
  },
  {
    key: 'latestSenderRole',
    type: 'string|null',
    values: 'customer | owner | staff | assistant',
    label: 'Vai trò người nhắn gần nhất',
    description: 'Giúp GroupChatBehaviorRule nhận biết khi Chủ shop vừa @tag gọi AI trực tiếp trong nhóm.',
    source: 'AgentRuleContextDto · ZaloPersonalWebhookParser',
  },
  {
    key: 'replyWindowOpen',
    type: 'boolean',
    values: 'true | false',
    label: 'Cửa sổ gửi tin miễn phí nền tảng',
    description: 'Kiểm tra giới hạn 24h/48h của Facebook/Zalo OA; nếu đóng thì hạ về lưu nháp thay vì tự gửi.',
    source: 'ConversationAiOrchestrator · driver->checkReplyWindow()',
  },
  {
    key: 'debounce_token',
    type: 'string|null',
    values: 'UUID',
    label: 'Mã phiên gom tin nhắn chống chạy đè',
    description: 'Mỗi tin khách mới tạo token mới; worker cũ thấy lệch token sẽ tự hủy.',
    source: 'InboxConversation · ConversationAiOrchestrator',
  },
  {
    key: 'customer_typing_active',
    type: 'cache (TTL 6s)',
    values: 'active | expired',
    label: 'Khách đang nhập tin (Adaptive Debounce)',
    description: 'Nhận xung typing từ Zalo Cá nhân (zca-bridge), giữ TTL 6s trong Cache để Job gom tin tự gia hạn +4s liên tục (tối đa 120s) và hiển thị real-time trên Live Chat.',
    source: 'ConversationTypingStateService · ProcessInboundDebounceJob',
  },
  {
    key: 'isCaptionlessImage',
    type: 'boolean',
    values: 'true | false',
    label: 'Khách gửi ảnh không kèm chữ',
    description: 'Áp dụng thời gian chờ debounce tối thiểu (image_only_min_debounce_seconds) để khách kịp gõ giải thích.',
    source: 'ScheduleInboundAiDebounce',
  },
  {
    key: 'ai_vision_skipped',
    type: 'string|null',
    values: 'bulk_album | null',
    label: 'Bỏ qua đọc Vision (trên attachment)',
    description: 'Gắn trên phần tử attachments_json khi ảnh outbound nằm trong chùm album liên tiếp để tiết kiệm token Vision.',
    source: 'VisionBulkAlbumFilter',
  },
]

export const REPLY_QUOTE_MODE_ITEMS = [
  {
    title: 'Thông minh — Khi khách hỏi nhiều ý hoặc có tin cũ chồng chéo',
    value: 'multi_topic',
  },
  {
    title: 'Chỉ trong Nhóm chat nhiều người (Group Zalo)',
    value: 'group_only',
  },
  {
    title: 'Tất cả cuộc hội thoại (cả chat 1-1 lẫn Nhóm)',
    value: 'all',
  },
]

/* eslint-disable camelcase -- enum keys khớp backend OmniInboxSettings::reply_quote_mode */
export const REPLY_QUOTE_MODE_LABELS = {
  multi_topic: 'Thông minh',
  group_only: 'Chỉ nhóm chat',
  all: 'Tất cả 1-1 & Nhóm',
}
/* eslint-enable camelcase */

export const SAMPLE_REPLY_QUOTE_INSTRUCTIONS = [
  '1. Chỉ dùng Reply Quote khi khách gửi nhiều tin nhắn hỏi các ý khác nhau liên tiếp, hoặc khi trả lời câu hỏi nằm cách tin mới nhất từ 2 tin trở lên.',
  '2. Trong Nhóm chat nhiều người, ưu tiên trích dẫn đúng tin nhắn của khách hàng đang hỏi hoặc ảnh sản phẩm khách vừa gửi để tránh nhầm với hội thoại của người khác.',
  '3. Với chat 1-1 trao đổi liền mạch ngay tin phía trên, trả lời trực tiếp bình thường để giữ nhịp tự nhiên, không trích dẫn máy móc.',
].join('\n')
