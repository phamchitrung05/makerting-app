/**
 * =====================================================================
 * CHỨC NĂNG FILE: Danh mục tĩnh dự phòng cho giao diện AiWorkflow.
 * CÁC HÀM/METHOD TRONG FILE: Không có; chỉ xuất hằng số.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Không có input; xuất nhãn, nhóm, màu và cổng.
 * =====================================================================
 */
/* eslint-disable camelcase */
export const AI_WORKFLOW_MODULE_SCOPES = [
  { value: 'omni_inbox', label: 'OmniInbox (Tư vấn Chat)', icon: 'tabler-messages', color: 'primary' },
  { value: 'order', label: 'Đơn hàng & Báo giá', icon: 'tabler-shopping-cart', color: 'warning' },
  { value: 'content', label: 'Chiến dịch Nội dung', icon: 'tabler-calendar-event', color: 'info' },
  { value: 'blog', label: 'Blog & SEO', icon: 'tabler-article', color: 'success' },
  { value: 'social', label: 'Mạng xã hội', icon: 'tabler-brand-facebook', color: 'info' },
  { value: 'video', label: 'Video Studio', icon: 'tabler-video', color: 'error' },
  { value: 'writing_style', label: 'DNA Văn phong', icon: 'tabler-feather', color: 'secondary' },
  { value: 'visual_style', label: 'DNA Hình ảnh', icon: 'tabler-palette', color: 'secondary' },
  { value: 'youtube', label: 'YouTube Intelligence', icon: 'tabler-brand-youtube', color: 'error' },
  { value: 'general', label: 'Đa năng (Chung)', icon: 'tabler-layers-subtract', color: 'secondary' },
]

export const AI_WORKFLOW_TRIGGERS = [
  {
    value: 'inbox_message', label: 'Tin nhắn Inbox mới', description: 'Kích hoạt khi khách gửi tin nhắn vào kênh OmniInbox được gắn quy trình.',
    icon: 'tabler-message-bolt',
    color: 'primary',
  },
  {
    value: 'schedule_cron', label: 'Chạy theo lịch', description: 'Tự chạy theo giờ đã hẹn và gửi kết quả vào phòng Điều hành.',
    icon: 'tabler-clock-play',
    color: 'info',
  },
  {
    value: 'domain_event', label: 'Sự kiện hệ thống', description: 'Kích hoạt khi module nghiệp vụ phát sự kiện (đơn nháp treo, công nợ quá hạn...).',
    icon: 'tabler-bolt',
    color: 'warning',
  },
  {
    value: 'order.draft_unconfirmed_after_xh', label: 'Đơn nháp chưa xác nhận quá X giờ', description: 'Kích hoạt khi đơn hàng ở trạng thái nháp quá số giờ quy định chưa được chốt.',
    icon: 'tabler-file-alert',
    color: 'warning',
  },
  {
    value: 'order.completed_unpaid', label: 'Đơn hoàn thành còn công nợ', description: 'Kích hoạt khi đơn hàng hoàn thành nhưng số tiền đã thu nhỏ hơn tổng tiền.',
    icon: 'tabler-cash-banknote-off',
    color: 'error',
  },
  {
    value: 'payment.debt_report_scheduled', label: 'Báo cáo tổng hợp công nợ định kỳ', description: 'Kích hoạt định kỳ mỗi sáng để tổng hợp công nợ báo cáo Chủ shop.',
    icon: 'tabler-report-money',
    color: 'warning',
  },
  {
    value: 'payment.overdue_debt_alert', label: 'Cảnh báo công nợ quá hạn thanh toán', description: 'Kích hoạt khi đơn hàng hoàn thành quá số ngày quy định chưa thanh toán đủ.',
    icon: 'tabler-alert-triangle',
    color: 'error',
  },
  {
    value: 'content.campaign_scheduled', label: 'Lịch chiến dịch Nội dung (ContentPlanner)', description: 'Kích hoạt chuỗi Đa Agent: Nghiên cứu → Viết bài → Tạo ảnh → Duyệt → Đăng đa kênh.',
    icon: 'tabler-calendar-star',
    color: 'info',
  },
  {
    value: 'blog.post_draft_requested', label: 'Yêu cầu biên tập bài Blog SEO', description: 'Kích hoạt khi có yêu cầu viết bài Blog mới kèm từ khóa & DNA văn phong.',
    icon: 'tabler-article',
    color: 'success',
  },
  {
    value: 'social.campaign_publish_ready', label: 'Chiến dịch sẵn sàng đăng Đa kênh (Social)', description: 'Kích hoạt khi nội dung & ảnh đã qua Cổng duyệt để lên lịch đăng Facebook/YouTube/TikTok.',
    icon: 'tabler-share-3',
    color: 'primary',
  },
  {
    value: 'manual', label: 'Chạy thủ công / Sandbox', description: 'Khởi chạy trực tiếp bởi quản trị viên hoặc từ khung test Sandbox.',
    icon: 'tabler-player-play',
    color: 'secondary',
  },
]

export const AI_WORKFLOW_STATUS_META = {
  draft: {
    value: 'draft', label: 'Bản nháp', color: 'warning',
    icon: 'tabler-file-pencil',
  },
  published: {
    value: 'published', label: 'Đã xuất bản', color: 'success',
    icon: 'tabler-circle-check',
  },
  archived: {
    value: 'archived', label: 'Lưu trữ', color: 'secondary',
    icon: 'tabler-archive',
  },
}

export const AI_WORKFLOW_EXECUTION_MODE_META = {
  php: {
    value: 'php', label: 'PHP · 0 token', color: 'info',
    icon: 'tabler-cpu',
  },
  llm: {
    value: 'llm', label: 'AI Agent', color: 'success',
    icon: 'tabler-sparkles',
  },
  pause: {
    value: 'pause', label: 'Neo chờ', color: 'warning',
    icon: 'tabler-clock-pause',
  },
}

export const AI_WORKFLOW_NODE_META = {
  trigger: {
    value: 'trigger', label: 'Kích hoạt (Trigger)', shortLabel: 'Trigger',
    group: 'trigger', description: 'Điểm bắt đầu quy trình từ tin nhắn mới, lịch hẹn giờ hoặc sự kiện.', icon: 'tabler-bolt',
    color: 'primary',
    executionMode: 'php',
  },
  ai_router: {
    value: 'ai_router', label: 'Phân loại ý định (AI Router)', shortLabel: 'AI Router',
    group: 'ai', description: 'Phân loại tin nhắn sang các nhánh (ưu tiên từ khóa nhanh 0 token).', icon: 'tabler-arrows-split-2',
    color: 'success',
    executionMode: 'llm',
  },
  collect_brief: {
    value: 'collect_brief', label: 'Gom thông số (Collect Brief)', shortLabel: 'Gom thông số',
    group: 'flow_pause', description: 'Hỏi tự nhiên và neo chờ tới khi gom đủ toàn bộ thông số bắt buộc.', icon: 'tabler-clipboard-check',
    color: 'warning',
    executionMode: 'pause',
  },
  tool_action: {
    value: 'tool_action', label: 'Chạy công cụ (PHP Tool)', shortLabel: 'PHP Tool',
    group: 'php_logic', description: 'Chủ động gọi Tool hệ thống bằng PHP thuần với tham số nội suy.', icon: 'tabler-tool',
    color: 'info',
    executionMode: 'php',
  },
  ai_tool_action: {
    value: 'ai_tool_action', label: 'Chạy công cụ AI (AI Tool)', shortLabel: 'AI Tool', group: 'ai', icon: 'tabler-sparkles', color: 'success', executionMode: 'llm', description: 'Chủ động gọi công cụ có dùng AI / sinh ảnh với form tham số động và tự thử lại khi lỗi mạng.',
  },
  condition: {
    value: 'condition', label: 'Điều kiện rẽ nhánh (If/Else)', shortLabel: 'Điều kiện',
    group: 'php_logic', description: 'Đánh giá biểu thức điều kiện an toàn để rẽ nhánh (chặn giá 0đ).', icon: 'tabler-git-branch',
    color: 'primary',
    executionMode: 'php',
  },
  agent_step: {
    value: 'agent_step', label: 'Bước AI Agent', shortLabel: 'AI Agent',
    group: 'ai', description: 'Giao nhiệm vụ cho AI Agent với bộ Skill & Tool thu gọn riêng cho chặng.', icon: 'tabler-robot',
    color: 'success',
    executionMode: 'llm',
  },
  followup_wait: {
    value: 'followup_wait', label: 'Nhắc khách (Follow-up)', shortLabel: 'Nhắc khách',
    group: 'flow_pause', description: 'Tự nhắc khách khi quá hạn phản hồi và tự dời qua khung giờ đêm.', icon: 'tabler-clock-pause',
    color: 'warning',
    executionMode: 'pause',
  },
  handoff_escalate: {
    value: 'handoff_escalate', label: 'Chuyển giao / Chờ duyệt', shortLabel: 'Chuyển giao',
    group: 'flow_pause', description: 'Chuyển nhân viên hỗ trợ hoặc dừng xin phê duyệt từ chủ shop.', icon: 'tabler-user-share',
    color: 'secondary',
    executionMode: 'php',
  },
}

export const AI_WORKFLOW_PALETTE_GROUPS = [
  {
    key: 'trigger', title: 'Kích hoạt', types: ['trigger'],
  },
  {
    key: 'ai', title: 'Trí tuệ AI', types: ['ai_router', 'agent_step', 'ai_tool_action'],
  },
  {
    key: 'php_logic', title: 'Công cụ & Logic PHP', types: ['tool_action', 'condition'],
  },
  {
    key: 'flow_pause', title: 'Chờ & Chuyển giao', types: ['collect_brief', 'followup_wait', 'handoff_escalate'],
  },
]

export const AI_WORKFLOW_HANDLE_META = {
  out: { label: 'Tiếp theo', color: 'primary' }, complete: { label: 'Đủ thông tin', color: 'success' }, deferred: { label: 'Tạm hoãn / Ngừng nhắc', color: 'secondary' },
  timeout: { label: 'Quá giờ (Timeout)', color: 'warning' }, escalate: { label: 'Gặp nhân viên', color: 'error' }, success: { label: 'Thành công', color: 'success' },
  error: { label: 'Lỗi / Rỗng', color: 'error' }, true: { label: 'Đúng (True)', color: 'success' }, false: { label: 'Sai (False)', color: 'error' },
  next: { label: 'Hoàn tất chặng', color: 'success' }, slot_changed: { label: 'Đổi thông số', color: 'info' }, waiting: { label: 'Đang chờ khách', color: 'warning' },
  reminded: { label: 'Đã nhắc khách', color: 'info' }, max_reached: { label: 'Hết lượt nhắc', color: 'error' }, approved: { label: 'Đã duyệt', color: 'success' },
  rejected: { label: 'Từ chối', color: 'error' },
  fallback: { label: 'Mặc định (Khác)', color: 'secondary' },
}

export const AI_WORKFLOW_LIST_HEADERS = [
  { key: 'name', title: 'Quy trình & Mã', sortable: true, default_visible: true, locked: true },
  { key: 'module_scope', title: 'Phạm vi', sortable: true, default_visible: true, locked: false },
  { key: 'trigger_type', title: 'Nguồn kích hoạt', sortable: true, default_visible: true, locked: false },
  { key: 'schedule_summary', title: 'Lịch chạy', sortable: false, default_visible: true, locked: false },
  { key: 'graph_summary', title: 'Cấu trúc Sơ đồ', sortable: false, default_visible: true, locked: false },
  { key: 'status', title: 'Xuất bản', sortable: true, default_visible: true, locked: false },
  { key: 'waiting_runs_count', title: 'Phiên đang chờ', sortable: true, align: 'center', default_visible: true, locked: false },
  { key: 'is_active', title: 'Kích hoạt', sortable: true, align: 'center', default_visible: true, locked: false },
  { key: 'updated_at', title: 'Cập nhật gần nhất', sortable: true, default_visible: true, locked: false },
  { key: 'actions', title: 'Thao tác', sortable: false, align: 'end', default_visible: true, locked: true },
]

