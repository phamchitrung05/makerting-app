/*
 * =====================================================================
 * CHỨC NĂNG FILE: Helper thuần định dạng nhãn, màu sắc, icon và options
 * lọc cho `tool_type` (`generic | specific | integration`) và
 * `impact_level` (`read | write | external`) trong `AiAgentStudio`.
 * =====================================================================
 */

export const TOOL_TYPE_META = {
  generic: {
    label: 'Generic',
    title: 'Dùng chung (Generic)',
    color: 'primary',
    icon: 'tabler-layers-intersect',
  },
  specific: {
    label: 'Specific',
    title: 'Đặc thù module (Specific)',
    color: 'info',
    icon: 'tabler-puzzle',
  },
  integration: {
    label: 'Integration',
    title: 'Tích hợp ngoài (Integration)',
    color: 'warning',
    icon: 'tabler-plug-connected',
  },
  unclassified: {
    label: 'Chưa phân loại',
    title: 'Chưa phân loại',
    color: 'secondary',
    icon: 'tabler-help',
  },
}

export const IMPACT_LEVEL_META = {
  read: {
    label: 'Chỉ đọc',
    color: 'success',
    icon: 'tabler-eye',
  },
  write: {
    label: 'Ghi nội bộ',
    color: 'warning',
    icon: 'tabler-pencil',
  },
  external: {
    label: 'Gọi ngoài',
    color: 'error',
    icon: 'tabler-send',
  },
  unknown: {
    label: 'Chưa rõ',
    color: 'secondary',
    icon: 'tabler-help',
  },
}

export const TOOL_TYPE_FILTER_OPTIONS = [
  { value: '', label: 'Tất cả loại Tool' },
  { value: 'generic', label: 'Generic (Dùng chung)' },
  { value: 'specific', label: 'Specific (Đặc thù module)' },
  { value: 'integration', label: 'Integration (Tích hợp ngoài)' },
]

export const IMPACT_LEVEL_FILTER_OPTIONS = [
  { value: '', label: 'Tất cả mức tác động' },
  { value: 'read', label: 'Chỉ đọc (read)' },
  { value: 'write', label: 'Ghi nội bộ (write)' },
  { value: 'external', label: 'Gọi ngoài (external)' },
]

export function getToolTypeMeta(type) {
  return TOOL_TYPE_META[type] || TOOL_TYPE_META.unclassified
}

export function getImpactLevelMeta(level) {
  return IMPACT_LEVEL_META[level] || IMPACT_LEVEL_META.unknown
}
