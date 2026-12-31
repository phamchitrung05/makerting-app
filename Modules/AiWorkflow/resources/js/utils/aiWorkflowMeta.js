/*
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ hằng số & hàm thuần chuẩn hóa màu sắc, icon `tabler-*`,
 * nhãn cổng nối (`Handle`), nhóm Palette, khởi tạo Node mặc định và kiểm tra
 * Readiness cho module AiWorkflow.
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
    value: 'inbox_message',
    label: 'Tin nhắn Inbox mới',
    description: 'Kích hoạt khi khách gửi tin nhắn vào kênh OmniInbox được gắn quy trình.',
    icon: 'tabler-message-bolt',
    color: 'primary',
  },
  {
    value: 'schedule_cron',
    label: 'Chạy theo lịch',
    description: 'Tự chạy theo giờ đã hẹn và gửi kết quả vào phòng Điều hành.',
    icon: 'tabler-clock-play',
    color: 'info',
  },
  {
    value: 'domain_event',
    label: 'Sự kiện hệ thống',
    description: 'Kích hoạt khi module nghiệp vụ phát sự kiện (đơn nháp treo, công nợ quá hạn...).',
    icon: 'tabler-bolt',
    color: 'warning',
  },
  {
    value: 'order.draft_unconfirmed_after_xh',
    label: 'Đơn nháp chưa xác nhận quá X giờ',
    description: 'Kích hoạt khi đơn hàng ở trạng thái nháp quá số giờ quy định chưa được chốt.',
    icon: 'tabler-file-alert',
    color: 'warning',
  },
  {
    value: 'order.completed_unpaid',
    label: 'Đơn hoàn thành còn công nợ',
    description: 'Kích hoạt khi đơn hàng hoàn thành nhưng số tiền đã thu nhỏ hơn tổng tiền.',
    icon: 'tabler-cash-banknote-off',
    color: 'error',
  },
  {
    value: 'payment.debt_report_scheduled',
    label: 'Báo cáo tổng hợp công nợ định kỳ',
    description: 'Kích hoạt định kỳ mỗi sáng để tổng hợp công nợ báo cáo Chủ shop.',
    icon: 'tabler-report-money',
    color: 'warning',
  },
  {
    value: 'payment.overdue_debt_alert',
    label: 'Cảnh báo công nợ quá hạn thanh toán',
    description: 'Kích hoạt khi đơn hàng hoàn thành quá số ngày quy định chưa thanh toán đủ.',
    icon: 'tabler-alert-triangle',
    color: 'error',
  },
  {
    value: 'content.campaign_scheduled',
    label: 'Lịch chiến dịch Nội dung (ContentPlanner)',
    description: 'Kích hoạt chuỗi Đa Agent: Nghiên cứu → Viết bài → Tạo ảnh → Duyệt → Đăng đa kênh.',
    icon: 'tabler-calendar-star',
    color: 'info',
  },
  {
    value: 'blog.post_draft_requested',
    label: 'Yêu cầu biên tập bài Blog SEO',
    description: 'Kích hoạt khi có yêu cầu viết bài Blog mới kèm từ khóa & DNA văn phong.',
    icon: 'tabler-article',
    color: 'success',
  },
  {
    value: 'social.campaign_publish_ready',
    label: 'Chiến dịch sẵn sàng đăng Đa kênh (Social)',
    description: 'Kích hoạt khi nội dung & ảnh đã qua Cổng duyệt để lên lịch đăng Facebook/YouTube/TikTok.',
    icon: 'tabler-share-3',
    color: 'primary',
  },
  {
    value: 'manual',
    label: 'Chạy thủ công / Sandbox',
    description: 'Khởi chạy trực tiếp bởi quản trị viên hoặc từ khung test Sandbox.',
    icon: 'tabler-player-play',
    color: 'secondary',
  },
]

export const AI_WORKFLOW_STATUS_META = {
  draft: {
    value: 'draft',
    label: 'Bản nháp',
    color: 'warning',
    icon: 'tabler-file-pencil',
  },
  published: {
    value: 'published',
    label: 'Đã xuất bản',
    color: 'success',
    icon: 'tabler-circle-check',
  },
  archived: {
    value: 'archived',
    label: 'Lưu trữ',
    color: 'secondary',
    icon: 'tabler-archive',
  },
}

export const AI_WORKFLOW_EXECUTION_MODE_META = {
  php: {
    value: 'php',
    label: 'PHP · 0 token',
    color: 'info',
    icon: 'tabler-cpu',
  },
  llm: {
    value: 'llm',
    label: 'AI Agent',
    color: 'success',
    icon: 'tabler-sparkles',
  },
  pause: {
    value: 'pause',
    label: 'Neo chờ',
    color: 'warning',
    icon: 'tabler-clock-pause',
  },
}

export const AI_WORKFLOW_NODE_META = {
  trigger: {
    value: 'trigger',
    label: 'Kích hoạt (Trigger)',
    shortLabel: 'Trigger',
    group: 'trigger',
    description: 'Điểm bắt đầu quy trình từ tin nhắn mới, lịch hẹn giờ hoặc sự kiện.',
    icon: 'tabler-bolt',
    color: 'primary',
    executionMode: 'php',
  },
  ai_router: {
    value: 'ai_router',
    label: 'Phân loại ý định (AI Router)',
    shortLabel: 'AI Router',
    group: 'ai',
    description: 'Phân loại tin nhắn sang các nhánh (ưu tiên từ khóa nhanh 0 token).',
    icon: 'tabler-arrows-split-2',
    color: 'success',
    executionMode: 'llm',
  },
  collect_brief: {
    value: 'collect_brief',
    label: 'Gom thông số (Collect Brief)',
    shortLabel: 'Gom thông số',
    group: 'pause',
    description: 'Hỏi tự nhiên và neo chờ tới khi gom đủ toàn bộ thông số bắt buộc.',
    icon: 'tabler-clipboard-check',
    color: 'warning',
    executionMode: 'pause',
  },
  tool_action: {
    value: 'tool_action',
    label: 'Chạy công cụ (PHP Tool)',
    shortLabel: 'PHP Tool',
    group: 'php',
    description: 'Chủ động gọi Tool hệ thống bằng PHP thuần với tham số nội suy.',
    icon: 'tabler-tool',
    color: 'info',
    executionMode: 'php',
  },
  condition: {
    value: 'condition',
    label: 'Điều kiện rẽ nhánh (If/Else)',
    shortLabel: 'Điều kiện',
    group: 'php',
    description: 'Đánh giá biểu thức điều kiện an toàn để rẽ nhánh (chặn giá 0đ).',
    icon: 'tabler-git-branch',
    color: 'primary',
    executionMode: 'php',
  },
  agent_step: {
    value: 'agent_step',
    label: 'Bước AI Agent',
    shortLabel: 'AI Agent',
    group: 'ai',
    description: 'Giao nhiệm vụ cho AI Agent với bộ Skill & Tool thu gọn riêng cho chặng.',
    icon: 'tabler-robot',
    color: 'success',
    executionMode: 'llm',
  },
  followup_wait: {
    value: 'followup_wait',
    label: 'Nhắc khách (Follow-up)',
    shortLabel: 'Nhắc khách',
    group: 'pause',
    description: 'Tự nhắc khách khi quá hạn phản hồi và tự dời qua khung giờ đêm.',
    icon: 'tabler-clock-pause',
    color: 'warning',
    executionMode: 'pause',
  },
  handoff_escalate: {
    value: 'handoff_escalate',
    label: 'Chuyển giao / Chờ duyệt',
    shortLabel: 'Chuyển giao',
    group: 'pause',
    description: 'Chuyển nhân viên hỗ trợ hoặc dừng xin phê duyệt từ chủ shop.',
    icon: 'tabler-user-share',
    color: 'secondary',
    executionMode: 'php',
  },
}

export const AI_WORKFLOW_PALETTE_GROUPS = [
  {
    key: 'trigger',
    title: 'Kích hoạt',
    types: ['trigger'],
  },
  {
    key: 'ai',
    title: 'Trí tuệ AI',
    types: ['ai_router', 'agent_step'],
  },
  {
    key: 'php',
    title: 'Công cụ & Logic PHP',
    types: ['tool_action', 'condition'],
  },
  {
    key: 'pause',
    title: 'Chờ & Chuyển giao',
    types: ['collect_brief', 'followup_wait', 'handoff_escalate'],
  },
]

export const AI_WORKFLOW_HANDLE_META = {
  out: { label: 'Tiếp theo', color: 'primary' },
  complete: { label: 'Đủ thông tin', color: 'success' },
  deferred: { label: 'Tạm hoãn / Ngừng nhắc', color: 'secondary' },
  timeout: { label: 'Quá giờ (Timeout)', color: 'warning' },
  escalate: { label: 'Gặp nhân viên', color: 'error' },
  success: { label: 'Thành công', color: 'success' },
  error: { label: 'Lỗi / Rỗng', color: 'error' },
  true: { label: 'Đúng (True)', color: 'success' },
  false: { label: 'Sai (False)', color: 'error' },
  next: { label: 'Hoàn tất chặng', color: 'success' },
  slot_changed: { label: 'Đổi thông số', color: 'info' },
  waiting: { label: 'Đang chờ khách', color: 'warning' },
  reminded: { label: 'Đã nhắc khách', color: 'info' },
  max_reached: { label: 'Hết lượt nhắc', color: 'error' },
  approved: { label: 'Đã duyệt', color: 'success' },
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

export function getWorkflowScopeMeta(scope) {
  return AI_WORKFLOW_MODULE_SCOPES.find(item => item.value === scope) || {
    value: scope || 'general',
    label: scope || 'Đa năng (Chung)',
    icon: 'tabler-layers-subtract',
    color: 'secondary',
  }
}

export function getWorkflowTriggerMeta(triggerType, catalogTriggers = []) {
  const fromStatic = AI_WORKFLOW_TRIGGERS.find(item => item.value === triggerType)
  if (fromStatic)
    return fromStatic

  const fromCatalog = Array.isArray(catalogTriggers)
    ? catalogTriggers.find(item => item?.type === triggerType)
    : null

  return {
    value: triggerType || 'inbox_message',
    label: fromCatalog?.label || triggerType || 'Tin nhắn Inbox mới',
    description: fromCatalog?.description || '',
    icon: 'tabler-bolt',
    color: 'primary',
  }
}

export function getWorkflowStatusMeta(status) {
  return AI_WORKFLOW_STATUS_META[status] || AI_WORKFLOW_STATUS_META.draft
}

export function getWorkflowNodeMeta(type) {
  return AI_WORKFLOW_NODE_META[type] || {
    value: type || 'unknown',
    label: type || 'Node mở rộng',
    shortLabel: type || 'Node',
    group: 'php',
    description: '',
    icon: 'tabler-puzzle',
    color: 'primary',
    executionMode: 'php',
  }
}

export function getWorkflowHandleMeta(handleKey, customLabel = '') {
  const preset = AI_WORKFLOW_HANDLE_META[handleKey]
  if (preset) {
    return {
      key: handleKey,
      label: customLabel || preset.label,
      color: preset.color,
    }
  }

  return {
    key: handleKey,
    label: customLabel || handleKey,
    color: 'primary',
  }
}

/**
 * CHỨC NĂNG: Trả danh sách các chốt cắm dây đầu ra (`source handles`) hợp lệ của 1 Node,
 * khớp 100% với `allowedSourceHandles()` trên Backend `WorkflowNodeRegistry`.
 */
export function getNodeOutputHandles(node) {
  const type = node?.type || ''
  const data = node?.data || {}

  if (type === 'trigger')
    return [getWorkflowHandleMeta('out')]

  if (type === 'ai_router') {
    const branches = Array.isArray(data.branches) ? data.branches : []

    const dynamicHandles = branches
      .filter(b => b && String(b.key || '').trim() !== '')
      .map(b => ({
        key: String(b.key).trim(),
        label: b.label || String(b.key).trim(),
        color: 'success',
      }))

    return [...dynamicHandles, getWorkflowHandleMeta('fallback')]
  }

  if (type === 'collect_brief') {
    return [
      getWorkflowHandleMeta('complete'),
      getWorkflowHandleMeta('deferred'),
      getWorkflowHandleMeta('timeout'),
      getWorkflowHandleMeta('escalate'),
    ]
  }

  if (type === 'tool_action') {
    return [
      getWorkflowHandleMeta('success'),
      getWorkflowHandleMeta('error'),
    ]
  }

  if (type === 'condition') {
    const cases = Array.isArray(data.cases) ? data.cases : []

    const customCases = cases
      .filter(c => c && String(c.key || '').trim() !== '')
      .map(c => ({
        key: String(c.key).trim(),
        label: c.label || String(c.key).trim(),
        color: 'primary',
      }))

    if (customCases.length > 0)
      return [...customCases, getWorkflowHandleMeta('false', 'Mặc định (False)')]

    return [
      getWorkflowHandleMeta('true'),
      getWorkflowHandleMeta('false'),
    ]
  }

  if (type === 'agent_step') {
    const routes = Array.isArray(data.response_routes) ? data.response_routes : []

    const dynamicRoutes = routes
      .filter(r => r && String(r.key || '').trim() !== '')
      .map(r => ({
        key: String(r.key).trim(),
        label: r.label || String(r.key).trim(),
        color: 'primary',
      }))

    const base = [getWorkflowHandleMeta('next'), ...dynamicRoutes]
    if (data.wait_for_reply)
      return [...base, getWorkflowHandleMeta('slot_changed'), getWorkflowHandleMeta('timeout'), getWorkflowHandleMeta('escalate')]

    return [...base, getWorkflowHandleMeta('escalate')]
  }

  if (type === 'followup_wait') {
    return [
      getWorkflowHandleMeta('reminded'),
      getWorkflowHandleMeta('max_reached'),
    ]
  }

  if (type === 'handoff_escalate') {
    if (data.mode === 'approval') {
      return [
        getWorkflowHandleMeta('approved'),
        getWorkflowHandleMeta('rejected'),
      ]
    }

    // Chế độ `escalate` là điểm dừng kết thúc nhánh (không cần nối tiếp).
    return []
  }

  return [getWorkflowHandleMeta('out')]
}

/**
 * CHỨC NĂNG: Khởi tạo một Node mới với cấu hình mặc định sạch cho từng loại Node.
 */
export function createDefaultWorkflowNode(type, position = { x: 240, y: 180 }, idSuffix = null) {
  const meta = getWorkflowNodeMeta(type)
  const suffix = idSuffix || `${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 5)}`
  const id = `node_${type}_${suffix}`

  const defaultsByType = {
    trigger: {
      label: 'Điểm bắt đầu quy trình',
      trigger_type: 'inbox_message',
      entry_mode: 'always',
      buying_keywords: [],
      allow_attachment_entry: true,
      ai_entry_fallback: false,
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

  return {
    id,
    type,
    position: {
      x: Math.round(Number(position?.x ?? 240)),
      y: Math.round(Number(position?.y ?? 180)),
    },
    data: defaultsByType[type] || {
      label: meta.label,
    },
  }
}

/**
 * CHỨC NĂNG: Tính nhanh trạng thái Readiness của 1 Skill đối với cấu hình `agent_step`
 * (kiểm tra các `required_tools` và `required_resources` mà Skill khai báo).
 */
export function evaluateAgentStepSkillReadiness(skillItem, agentItem, stepToolKeys = []) {
  const deps = skillItem?.dependencies
  if (!deps || typeof deps !== 'object') {
    return {
      status: 'ready',
      label: 'Sẵn sàng',
      color: 'success',
      missing: [],
    }
  }

  const effectiveTools = new Set(
    Array.isArray(stepToolKeys) && stepToolKeys.length > 0
      ? stepToolKeys
      : (Array.isArray(agentItem?.tools) ? agentItem.tools : []),
  )

  const agentEntities = new Set(Array.isArray(agentItem?.query_entities) ? agentItem.query_entities : [])
  const missing = []

  const reqTools = Array.isArray(deps.required_tools) ? deps.required_tools : []
  for (const toolEntry of reqTools) {
    const key = typeof toolEntry === 'string' ? toolEntry : toolEntry?.key
    if (key && !effectiveTools.has(key))
      missing.push(`Thiếu Tool: ${key}`)
  }

  const reqResources = Array.isArray(deps.required_resources) ? deps.required_resources : []
  for (const resEntry of reqResources) {
    const entity = typeof resEntry === 'string' ? resEntry : (resEntry?.entity || resEntry?.key)
    if (entity && agentItem && !agentEntities.has(entity))
      missing.push(`Agent chưa mở nguồn: ${entity}`)
  }

  if (missing.length > 0) {
    return {
      status: 'warning',
      label: `Thiếu ${missing.length} phụ thuộc`,
      color: 'warning',
      missing,
    }
  }

  return {
    status: 'ready',
    label: 'Sẵn sàng',
    color: 'success',
    missing: [],
  }
}

/**
 * CHỨC NĂNG: Tóm tắt nhanh số lượng node, dây nối và số bước PHP/AI trong `graph_json`.
 */
export function summarizeWorkflowGraph(graphJson) {
  const nodes = Array.isArray(graphJson?.nodes) ? graphJson.nodes : []
  const edges = Array.isArray(graphJson?.edges) ? graphJson.edges : []

  let phpNodes = 0
  let aiNodes = 0
  let pauseNodes = 0

  for (const node of nodes) {
    const meta = getWorkflowNodeMeta(node?.type)
    if (meta.executionMode === 'llm')
      aiNodes += 1
    else if (meta.executionMode === 'pause')
      pauseNodes += 1
    else
      phpNodes += 1
  }

  return {
    nodesCount: nodes.length,
    edgesCount: edges.length,
    phpNodes,
    aiNodes,
    pauseNodes,
  }
}

/**
 * CHỨC NĂNG: Chuẩn hóa tiêu đề tiếng Việt sang mã `code` snake_case sạch (tối đa 72 ký tự).
 */
export function slugifyWorkflowCode(value) {
  return String(value || '')
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .replace(/đ/g, 'd')
    .replace(/Đ/g, 'd')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '_')
    .replace(/^_+|_+$/g, '')
    .slice(0, 72)
}
