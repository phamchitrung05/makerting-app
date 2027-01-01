/*
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ hằng số & hàm thuần chuẩn hóa màu sắc, icon `tabler-*`,
 * nhãn cổng nối (`Handle`), nhóm Palette, khởi tạo Node mặc định và kiểm tra
 * Readiness cho module AiWorkflow.
 * CÁC HÀM/METHOD TRONG FILE: getWorkflowScopeMeta, getWorkflowTriggerMeta,
 * getWorkflowStatusMeta, normalizeAiWorkflowGroup, getWorkflowNodeMeta,
 * getWorkflowHandleMeta, getNodeOutputHandles, createDefaultWorkflowNode,
 * summarizeWorkflowGraph, slugifyWorkflowCode, getAiWorkflowStepStatusLabel;
 * tái xuất evaluateAgentStepSkillReadiness.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): node/catalog/graph → metadata và dữ liệu mặc định.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { AI_WORKFLOW_NODE_DEFAULTS } from '../data/aiWorkflowNodeDefaults'

import { AI_WORKFLOW_MODULE_SCOPES, AI_WORKFLOW_TRIGGERS, AI_WORKFLOW_STATUS_META, AI_WORKFLOW_NODE_META, AI_WORKFLOW_PALETTE_GROUPS, AI_WORKFLOW_HANDLE_META } from '../data/aiWorkflowCatalogData'

export { AI_WORKFLOW_EXECUTION_MODE_META, AI_WORKFLOW_LIST_HEADERS, AI_WORKFLOW_MODULE_SCOPES, AI_WORKFLOW_TRIGGERS, AI_WORKFLOW_STATUS_META, AI_WORKFLOW_NODE_META, AI_WORKFLOW_PALETTE_GROUPS, AI_WORKFLOW_HANDLE_META } from '../data/aiWorkflowCatalogData'

/** INPUT/OUTPUT: phạm vi → metadata phạm vi; hàm thuần, không thay đổi nguồn. */
export function getWorkflowScopeMeta(scope) {
  return AI_WORKFLOW_MODULE_SCOPES.find(item => item.value === scope) || {
    value: scope || 'general',
    label: scope || 'Đa năng (Chung)',
    icon: 'tabler-layers-subtract',
    color: 'secondary',
  }
}

/** INPUT/OUTPUT: mã trigger và catalog → metadata trigger; hàm thuần, không thay đổi nguồn. */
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

/** INPUT/OUTPUT: trạng thái → metadata trạng thái; hàm thuần, không thay đổi nguồn. */
export function getWorkflowStatusMeta(status) {
  return AI_WORKFLOW_STATUS_META[status] || AI_WORKFLOW_STATUS_META.draft
}

/** INPUT: trạng thái bước chạy. OUTPUT: nhãn tiếng Việt dùng chung cho Runs và Sandbox. */
export function getAiWorkflowStepStatusLabel(status) {
  return {
    completed: 'Hoàn tất',
    paused: 'Đang chờ',
    failed: 'Lỗi',
    skipped: 'Bỏ qua',
    running: 'Đang chạy',
    pending: 'Chưa chạy',
  }[status] || 'Chưa rõ trạng thái'
}

/** INPUT: nhóm từ catalog. OUTPUT: nhóm chuẩn, hỗ trợ alias cũ. */
export function normalizeAiWorkflowGroup(group) {
  const key = { php: 'php_logic', pause: 'flow_pause' }[group] || group

  return AI_WORKFLOW_PALETTE_GROUPS.some(item => item.key === key) ? key : 'php_logic'
}

/** INPUT: loại node và catalog. OUTPUT: metadata hợp nhất; không sửa dữ liệu nguồn. */
export function getWorkflowNodeMeta(type, catalogNodes = []) {
  const preset = AI_WORKFLOW_NODE_META[type]
  const fromCat = catalogNodes.find(item => item.value === type)

  return {
    value: type || 'unknown',
    label: fromCat?.label || preset?.label || type || 'Node mở rộng',
    shortLabel: preset?.shortLabel || fromCat?.label || type,
    group: normalizeAiWorkflowGroup(fromCat?.group_key || preset?.group),
    description: fromCat?.description ?? preset?.description ?? '',
    icon: fromCat?.icon || preset?.icon || 'tabler-puzzle',
    color: fromCat?.color || preset?.color || 'primary',
    executionMode: fromCat?.execution_mode || preset?.executionMode || 'php',
    defaultHandles: fromCat?.default_handles || ['out'],
  }
}

/** INPUT/OUTPUT: mã cổng/nhãn → nhãn và màu cổng; hàm thuần, không thay đổi nguồn. */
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
 * INPUT: node và catalog. OUTPUT: cổng lõi hoặc default_handles của plugin;
 * nhánh phản hồi và cổng chờ Agent chỉ hiện khi thực sự chờ khách.
 */
export function getNodeOutputHandles(node, catalogNodes = []) {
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

  if (['tool_action', 'ai_tool_action'].includes(type)) {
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
    const waitsForReply = Boolean(data.wait_for_reply) && data.collaboration_mode !== 'background_return'
    const routes = Array.isArray(data.response_routes) ? data.response_routes : []

    const dynamicRoutes = routes
      .filter(r => r && String(r.key || '').trim() !== '')
      .map(r => ({
        key: String(r.key).trim(),
        label: r.label || String(r.key).trim(),
        color: 'primary',
      }))

    const base = [getWorkflowHandleMeta('next'), ...(waitsForReply ? dynamicRoutes : [])]
    if (waitsForReply)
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

  const handles = catalogNodes.find(item => item.value === type)?.default_handles

  return (Array.isArray(handles) && handles.length ? handles : ['out']).map(handle => getWorkflowHandleMeta(handle))
}

/**
 * INPUT: loại/vị trí/hậu tố ID/catalog. OUTPUT: node với bản sao sâu defaults, không sửa catalog.
 */
export function createDefaultWorkflowNode(type, position = { x: 240, y: 180 }, idSuffix = null, catalogNode = null) {
  const meta = getWorkflowNodeMeta(type, catalogNode ? [catalogNode] : [])
  const suffix = idSuffix || `${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 5)}`
  const id = `node_${type}_${suffix}`

  return {
    id,
    type,
    position: {
      x: Math.round(Number(position?.x ?? 240)),
      y: Math.round(Number(position?.y ?? 180)),
    },
    data: JSON.parse(JSON.stringify(AI_WORKFLOW_NODE_DEFAULTS[type] || {
      label: catalogNode?.label || meta.label,
      ...(catalogNode?.default_data && typeof catalogNode.default_data === 'object' && !Array.isArray(catalogNode.default_data) ? catalogNode.default_data : {}),
    })),
  }
}

export { evaluateAiWorkflowSkillReadiness as evaluateAgentStepSkillReadiness } from './aiWorkflowSkillReadiness'

/**
 * INPUT: graph_json và catalog tùy chọn. OUTPUT: thống kê node/dây và số bước
 * PHP/AI/chờ, kể cả plugin; không sửa graph hoặc catalog.
 */
export function summarizeWorkflowGraph(graphJson, catalogNodes = []) {
  const nodes = Array.isArray(graphJson?.nodes) ? graphJson.nodes : []
  const edges = Array.isArray(graphJson?.edges) ? graphJson.edges : []

  let phpNodes = 0
  let aiNodes = 0
  let pauseNodes = 0

  for (const node of nodes) {
    const meta = getWorkflowNodeMeta(node?.type, catalogNodes)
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
 * INPUT: tiêu đề. OUTPUT: mã snake_case tiếng Việt bỏ dấu, tối đa 72 ký tự.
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
