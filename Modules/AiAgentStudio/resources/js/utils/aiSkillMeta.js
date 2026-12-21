/*
 * =====================================================================
 * CHỨC NĂNG FILE: Helper thuần định dạng nhãn/màu/icon cho trạng thái
 * sẵn sàng Skill (`readiness`), chế độ khai báo (`mapping_mode`), và
 * hàm chuẩn hóa/tóm tắt `dependencies_json` trong `AiAgentStudio`.
 * =====================================================================
 */

export const READINESS_STATUS_META = {
  ready: {
    label: 'Sẵn sàng',
    color: 'success',
    icon: 'tabler-circle-check',
  },
  degraded: {
    label: 'Chạy suy giảm',
    color: 'warning',
    icon: 'tabler-alert-triangle',
  },
  blocked: {
    label: 'Thiếu bắt buộc',
    color: 'error',
    icon: 'tabler-ban',
  },
  incompatible: {
    label: 'Khai báo lỗi',
    color: 'error',
    icon: 'tabler-bug',
  },
  disabled: {
    label: 'Đang tắt',
    color: 'secondary',
    icon: 'tabler-power',
  },
}

/* eslint-disable camelcase -- keys match SkillReadinessResultDto mapping modes */
export const MAPPING_MODE_META = {
  declared: {
    label: 'Cần công cụ',
    shortLabel: 'Cần công cụ',
    color: 'primary',
    icon: 'tabler-tool',
  },
  pure_instruction: {
    label: 'Chỉ hướng dẫn',
    shortLabel: 'Chỉ hướng dẫn',
    color: 'info',
    icon: 'tabler-file-text',
  },
  legacy_unmapped: {
    label: 'Chưa phân loại',
    shortLabel: 'Chưa phân loại',
    color: 'secondary',
    icon: 'tabler-clock-pause',
  },
}
/* eslint-enable camelcase */

export const RESOURCE_OPERATION_OPTIONS = [
  { value: 'query', label: 'Xem danh sách' },
  { value: 'count', label: 'Đếm số lượng' },
  { value: 'sum', label: 'Tính tổng' },
]

export const DEFAULT_ALLOWED_CONDITIONS = [
  'auto_generate_image_enabled',
  'discount_requested',
  'is_group_chat',
  'allow_knowledge_write',
]

export function getReadinessMeta(status) {
  return READINESS_STATUS_META[status] || READINESS_STATUS_META.ready
}

export function getMappingModeMeta(mode) {
  return MAPPING_MODE_META[mode] || MAPPING_MODE_META.legacy_unmapped
}

export function emptyDependencies() {
  /* eslint-disable camelcase -- schema backend dependencies_json */
  return {
    tools: {
      required: [],
      optional: [],
      conditional: [],
    },
    resources: [],
    knowledge_domains: [],
    skills: [],
  }
  /* eslint-enable camelcase */
}

export function normalizeDependencies(raw) {
  if (raw === null || raw === undefined)
    return null

  const tools = raw?.tools && typeof raw.tools === 'object' ? raw.tools : {}
  const toStrings = arr => (Array.isArray(arr) ? Array.from(new Set(arr.filter(x => typeof x === 'string' && x.trim() !== '').map(x => x.trim()))) : [])

  const conditional = Array.isArray(tools.conditional)
    ? tools.conditional
      .filter(e => e && typeof e === 'object' && e.tool && e.when)
      .map(e => ({ tool: String(e.tool).trim(), when: String(e.when).trim() }))
    : []

  const resources = Array.isArray(raw?.resources)
    ? raw.resources
      .filter(e => e && typeof e === 'object' && e.resource)
      .map(e => ({
        resource: String(e.resource).trim().toLowerCase(),
        operation: String(e.operation || 'query').trim().toLowerCase(),
        required: e.required !== false,
      }))
    : []

  /* eslint-disable camelcase -- schema backend dependencies_json */
  return {
    tools: {
      required: toStrings(tools.required),
      optional: toStrings(tools.optional),
      conditional,
    },
    resources,
    knowledge_domains: toStrings(raw?.knowledge_domains),
    skills: toStrings(raw?.skills),
  }
  /* eslint-enable camelcase */
}

export function detectMappingMode(raw) {
  const deps = normalizeDependencies(raw)
  if (deps === null)
    return 'legacy_unmapped'

  const hasAny = deps.tools.required.length > 0
    || deps.tools.optional.length > 0
    || deps.tools.conditional.length > 0
    || deps.resources.length > 0
    || deps.knowledge_domains.length > 0
    || deps.skills.length > 0

  return hasAny ? 'declared' : 'pure_instruction'
}

export function summarizeDependencies(raw) {
  const deps = normalizeDependencies(raw)
  if (!deps)
    return { required: 0, optional: 0, conditional: 0, resources: 0, skills: 0, total: 0 }

  const required = deps.tools.required.length
  const optional = deps.tools.optional.length
  const conditional = deps.tools.conditional.length
  const resources = deps.resources.length
  const skills = deps.skills.length

  return {
    required,
    optional,
    conditional,
    resources,
    skills,
    total: required + optional + conditional + resources + skills,
  }
}

/**
 * CHỨC NĂNG: Tính nhanh trạng thái sẵn sàng phía client (dùng trong Picker dialog
 * khi người dùng vừa tick/bỏ Tool hoặc Resource trước khi bấm Lưu).
 */
export function evaluateSkillReadinessClient(skill, enabledTools = [], allowedEntities = []) {
  const deps = normalizeDependencies(skill?.dependencies_json)
  if (deps === null) {
    return {
      status: 'ready',
      mappingMode: 'legacy_unmapped',
      missingRequiredTools: [],
      missingOptionalTools: [],
      missingResources: [],
      blockedBranches: [],
    }
  }

  const mappingMode = detectMappingMode(deps)
  if (mappingMode === 'pure_instruction') {
    return {
      status: 'ready',
      mappingMode,
      missingRequiredTools: [],
      missingOptionalTools: [],
      missingResources: [],
      blockedBranches: [],
    }
  }

  const toolSet = new Set(Array.isArray(enabledTools) ? enabledTools : [])
  const entitySet = new Set((Array.isArray(allowedEntities) ? allowedEntities : []).map(x => String(x).toLowerCase()))

  const missingRequiredTools = deps.tools.required.filter(key => !toolSet.has(key))
  const missingOptionalTools = deps.tools.optional.filter(key => !toolSet.has(key))

  const blockedBranches = deps.tools.conditional
    .filter(entry => !toolSet.has(entry.tool))
    .map(entry => ({ when: entry.when, tool: entry.tool }))

  const missingResources = deps.resources.filter(entry => !entitySet.has(entry.resource))
  const hasRequiredResMissing = missingResources.some(entry => entry.required)

  let status = 'ready'
  if (missingRequiredTools.length > 0 || hasRequiredResMissing)
    status = 'blocked'
  else if (missingOptionalTools.length > 0 || blockedBranches.length > 0 || missingResources.length > 0)
    status = 'degraded'

  return {
    status,
    mappingMode,
    missingRequiredTools,
    missingOptionalTools,
    missingResources,
    blockedBranches,
  }
}

/**
 * CHỨC NĂNG: Trả danh sách mã Tool được Skill khai báo (required/optional/conditional).
 */
export function getDeclaredToolKeys(raw) {
  const deps = normalizeDependencies(raw)
  if (!deps)
    return []

  return Array.from(new Set([
    ...deps.tools.required,
    ...deps.tools.optional,
    ...deps.tools.conditional.map(entry => entry.tool),
  ]))
}
