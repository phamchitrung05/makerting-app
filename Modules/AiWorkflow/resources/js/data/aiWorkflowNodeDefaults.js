/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cấu hình chín node lõi; Trigger mới mặc định bật AI đọc ý định.
 * CÁC HÀM/METHOD TRONG FILE: Không có; chỉ xuất hằng số.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Không có input; xuất dữ liệu mặc định; caller sao chép sâu trước khi dùng.
 * =====================================================================
 */
/* eslint-disable camelcase */
export const AI_WORKFLOW_NODE_DEFAULTS = {
  trigger: {
    label: 'Điểm bắt đầu quy trình',
    trigger_type: 'inbox_message',
    entry_mode: 'always',
    buying_keywords: [],
    allow_attachment_entry: true,
    ai_entry_fallback: true,
    entry_instruction: '',
  },
  ai_router: {
    label: 'Phân loại ý định khách',
    enable_keyword_fast_path: true,
    instruction: '',
    branches: [
      { key: 'ask_price', label: 'Hỏi báo giá', keywords: ['giá', 'bao nhiêu', 'báo giá'] },
      { key: 'other_support', label: 'Hỗ trợ khác', keywords: [] },
    ],
  },
  collect_brief: {
    label: 'Gom thông số bắt buộc',
    max_questions_per_turn: 2,
    timeout_seconds: 7200,
    writing_profile_id: null,
    inherit_channel_persona: true,
    answer_side_questions: true,
    instruction: 'Hỏi khách nhẹ nhàng, tự nhiên để lấy đủ các thông tin còn thiếu.',
    slots: [
      { key: 'qty', label: 'Số lượng cần đặt', type: 'number', required: true, min_value: 1, enum: [], require_explicit_confirm: false, hint: 'Số lượng sản phẩm dự kiến' },
    ],
  },
  tool_action: {
    label: 'Tra cứu dữ liệu hệ thống',
    tool_key: 'studio.query_data',
    output_key: 'lookup_result',
    extract_first_item: true,
    idempotency_mode: 'none',
    queue_attachments_for_channel: false,
    arguments: {
      entity: 'product',
      keyword: '{{ message }}',
      limit: 5,
    },
  },
  ai_tool_action: {
    label: 'Chạy công cụ AI', tool_key: '', output_key: 'ai_tool_result',
    extract_first_item: false, idempotency_mode: 'per_brief_version',
    queue_attachments_for_channel: true, arguments: {},
  },
  condition: {
    label: 'Kiểm tra điều kiện',
    expression: 'state.lookup_result_first != null and (state.lookup_result_first.price ?? 0) > 0',
    cases: [],
  },
  agent_step: {
    label: 'AI Agent xử lý chặng',
    agent_source: 'channel',
    agent_code: '',
    fallback_agent_code: 'omni_inbox.sales_consultant',
    collaboration_mode: 'reply_customer',
    consume_pending_attachments: true,
    output_key: 'last_agent',
    skill_codes: [],
    tool_keys: [],
    prompt_template: '{{ message }}',
    wait_for_reply: false,
    confirmation_context: '',
    watched_slots: [],
    invalidate_state_keys: [],
    response_routes: [],
    timeout_seconds: 7200,
  },
  followup_wait: {
    label: 'Nhắc khách khi quá giờ',
    max_reminders: 1,
    next_timeout_seconds: 7200,
    delivery_mode: 'auto_send',
    use_llm: false,
    writing_profile_id: null,
    message_template: 'Dạ anh/chị ơi, mình đã xem qua thông tin {{ missing_slots_text }} chưa ạ để em hỗ trợ tiếp cho mình nhé!',
  },
  handoff_escalate: {
    label: 'Chuyển nhân viên hỗ trợ',
    mode: 'escalate',
    reason: 'Cần nhân viên kiểm tra và tư vấn chuyên sâu.',
    reply_text: '',
    approval_message: '',
    timeout_seconds: null,
  },
}
