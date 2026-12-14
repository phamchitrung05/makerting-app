/* eslint-disable camelcase */
/*
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ tiện ích xử lý Blueprint 7 DNA Văn phong, overrides,
 * metrics định lượng và ánh xạ nhãn tiếng Việt cho UI.
 * =====================================================================
 *
 * Làm việc trực tiếp với cấu trúc `dna_blueprint` trả về từ
 * `GET /api/v1/admin/writing-style/options` (`DnaBlueprintService::forUi()`).
 *
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : `dna_blueprint`, `dna_json`, `overrides_json`, `metrics_json`.
 * - OUTPUT: giá trị đã giải vỏ/gộp override, nhãn hiển thị, mảng metrics.
 * =====================================================================
 */

export const PROFILE_STATUS_META = {
  active: { label: 'Hoạt động', color: 'success', icon: 'tabler-circle-check' },
  analyzed: { label: 'Đã giải mã', color: 'info', icon: 'tabler-dna' },
  analyzing: { label: 'Đang giải mã', color: 'warning', icon: 'tabler-loader-2' },
  draft: { label: 'Nháp', color: 'secondary', icon: 'tabler-file-pencil' },
  failed: { label: 'Thất bại', color: 'error', icon: 'tabler-alert-triangle' },
  archived: { label: 'Lưu trữ', color: 'secondary', icon: 'tabler-archive' },
}

export const DNA_STATE_META = {
  observed: { label: 'Quan sát trực tiếp', shortLabel: 'Observed', color: 'success', icon: 'tabler-eye-check' },
  inferred: { label: 'Suy luận mềm', shortLabel: 'Inferred', color: 'info', icon: 'tabler-bulb' },
  unknown: { label: 'Chưa đủ mẫu', shortLabel: 'Unknown', color: 'secondary', icon: 'tabler-help-circle' },
}

export const DNA_SCOPE_META = {
  cross_sample: { label: 'Xuyên nhiều mẫu', color: 'primary' },
  single_sample: { label: 'Trên 1 mẫu', color: 'secondary' },
}

/*
 * CHỨC NĂNG: Trả metadata màu/nhãn cho trạng thái Writing Profile.
 */
export function profileStatusMeta(status) {
  return PROFILE_STATUS_META[status] || { label: status || 'Nháp', color: 'secondary', icon: 'tabler-file' }
}

/*
 * CHỨC NĂNG: Trả nhãn tiếng Việt cho loại nội dung (`content_type`).
 */
export function contentTypeLabel(value, contentTypes = []) {
  const found = (Array.isArray(contentTypes) ? contentTypes : []).find(item => item.value === value)
  if (found?.label)
    return found.label

  const fallback = {
    article: 'Bài viết',
    social_post: 'Status mạng xã hội',
    video_script: 'Kịch bản video',
    sales_consultation: 'Văn phong tư vấn bán hàng',
    agent: 'Văn phong AI Agent / Trợ lý',
    email: 'Email Marketing',
    general: 'Đa kênh tổng hợp',
  }

  return fallback[value] || value || 'Bài viết'
}

/*
 * CHỨC NĂNG: Quy đổi độ tin cậy (0..1 hoặc 0..100) sang phần trăm 0..100.
 */
export function writingConfidenceToPercent(value) {
  if (value === null || value === undefined || value === '')
    return 0

  const num = Number(value)
  if (Number.isNaN(num))
    return 0

  const pct = num <= 1 ? num * 100 : num

  return Math.max(0, Math.min(100, Math.round(pct)))
}

/*
 * CHỨC NĂNG: Đọc giá trị hiển thị thuần từ DNA (+ overrides nếu có) cho 1 field trong section.
 */
export function readSectionFieldValue(dna, sectionKey, fieldKey, spec = {}, overrides = null) {
  const overrideVal = overrides?.[sectionKey]?.[fieldKey]
  if (overrideVal !== undefined)
    return overrideVal

  const raw = dna?.[sectionKey]?.[fieldKey]
  if (raw === undefined || raw === null)
    return defaultFieldValue(spec)

  if (spec?.supports_state && typeof raw === 'object' && !Array.isArray(raw) && 'value' in raw)
    return raw.value ?? defaultFieldValue(spec)

  return raw
}

/*
 * CHỨC NĂNG: Đọc giá trị của 1 extra_field (cấp root của dna_json).
 */
export function readExtraFieldValue(dna, fieldKey, spec = {}, overrides = null) {
  const overrideVal = overrides?.[fieldKey]
  if (overrideVal !== undefined)
    return overrideVal

  const raw = dna?.[fieldKey]
  if (raw === undefined || raw === null)
    return defaultFieldValue(spec)

  if (spec?.supports_state && typeof raw === 'object' && !Array.isArray(raw) && 'value' in raw)
    return raw.value ?? defaultFieldValue(spec)

  return raw
}

/*
 * CHỨC NĂNG: Đọc metadata độ tin cậy (state, scope, evidenceIds) của 1 field.
 */
export function readFieldMeta(dna, sectionKey, fieldKey, spec = {}, overrides = null) {
  const hasOverride = overrides?.[sectionKey]?.[fieldKey] !== undefined
  const raw = dna?.[sectionKey]?.[fieldKey]

  if (!spec?.supports_state) {
    return {
      supportsState: false,
      state: 'observed',
      scope: 'single_sample',
      evidenceIds: [],
      overridden: hasOverride,
    }
  }

  const state = (raw && typeof raw === 'object' && typeof raw.state === 'string') ? raw.state : 'unknown'
  const scope = (raw && typeof raw === 'object' && typeof raw.scope === 'string') ? raw.scope : 'single_sample'
  const evidenceIds = (raw && typeof raw === 'object' && Array.isArray(raw.evidence_ids)) ? raw.evidence_ids : []

  return {
    supportsState: true,
    state: hasOverride && state === 'unknown' ? 'inferred' : state,
    scope,
    evidenceIds,
    overridden: hasOverride,
  }
}

/*
 * CHỨC NĂNG: Giá trị mặc định an toàn theo kiểu field trong Blueprint.
 */
export function defaultFieldValue(spec = {}) {
  switch (String(spec?.type || 'text').toLowerCase()) {
  case 'multi_enum':
  case 'tags':
  case 'object_list':
    return []
  case 'bipolar_scale':
    return 0
  case 'number':
    return null
  case 'boolean':
    return false
  default:
    return ''
  }
}

/*
 * CHỨC NĂNG: Tạo map { [evidenceId]: { id, sample_index, excerpt } } từ dna.evidence.
 */
export function buildEvidenceMap(dna) {
  const list = Array.isArray(dna?.evidence) ? dna.evidence : []
  const map = {}

  for (const item of list) {
    if (item && typeof item === 'object' && item.id)
      map[String(item.id)] = item
  }

  return map
}

/*
 * CHỨC NĂNG: Đổi giá trị của 1 field thành chuỗi đọc tự nhiên tiếng Việt theo Blueprint.
 */
export function formatFieldDisplay(spec = {}, value = null) {
  const type = String(spec?.type || 'text').toLowerCase()
  const labels = spec?.option_labels || {}

  if (value === null || value === undefined || value === '')
    return 'Chưa xác định'

  if (type === 'enum')
    return labels[value] || String(value)

  if (type === 'multi_enum' || type === 'tags') {
    const arr = Array.isArray(value) ? value : []
    if (arr.length === 0)
      return 'Chưa có dữ liệu'

    return arr.map(v => labels[v] || String(v)).join(', ')
  }

  if (type === 'bipolar_scale') {
    const num = Number(value)
    if (Number.isNaN(num))
      return '0 (Trung tính)'
    if (num < 0)
      return `${num} (${spec.left_label || 'Thấp'})`
    if (num > 0)
      return `+${num} (${spec.right_label || 'Cao'})`

    return '0 (Cân bằng trung tính)'
  }

  if (type === 'boolean')
    return value ? 'Có' : 'Không'

  if (type === 'number')
    return String(value)

  if (type === 'object_list') {
    const arr = Array.isArray(value) ? value : []

    return `${arr.length} mục`
  }

  return String(value)
}

/*
 * CHỨC NĂNG: Tạo danh sách chỉ số định lượng (metrics_json do PHP đo) để hiển thị trên UI.
 */
export function formatMetricsCards(metrics = null) {
  if (!metrics || typeof metrics !== 'object')
    return []

  const ratioPct = key => {
    const val = Number(metrics[key])
    if (Number.isNaN(val))
      return '0%'

    return `${Math.round((val <= 1 ? val * 100 : val) * 10) / 10}%`
  }

  return [
    {
      key: 'total_words',
      label: 'Tổng lượng từ',
      value: `${Number(metrics.total_words ?? metrics.word_count ?? 0)} từ`,
      icon: 'tabler-words',
    },
    {
      key: 'avg_words_per_sentence',
      label: 'Độ dài câu TB',
      value: `${Number(metrics.avg_words_per_sentence ?? 0)} từ/câu`,
      icon: 'tabler-letter-case',
    },
    {
      key: 'avg_sentences_per_paragraph',
      label: 'Số câu / đoạn TB',
      value: `${Number(metrics.avg_sentences_per_paragraph ?? 0)} câu`,
      icon: 'tabler-align-left',
    },
    {
      key: 'short_sentence_ratio',
      label: 'Câu ngắn (<8 từ)',
      value: ratioPct('short_sentence_ratio'),
      icon: 'tabler-bolt',
    },
    {
      key: 'question_ratio',
      label: 'Tỷ lệ câu hỏi',
      value: ratioPct('question_ratio'),
      icon: 'tabler-help-circle',
    },
    {
      key: 'exclamation_ratio',
      label: 'Tỷ lệ cảm thán',
      value: ratioPct('exclamation_ratio'),
      icon: 'tabler-exclamation-mark',
    },
  ]
}

/*
 * CHỨC NĂNG: Sinh slug kebab-case tiếng Việt dự phòng khi người dùng nhập tên.
 */
export function toWritingSlugFallback(input) {
  return String(input || '')
    .toLowerCase()
    .replace(/đ/g, 'd')
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, 160)
}

/*
 * CHỨC NĂNG: Quy đổi giá trị thang lưỡng cực (-2..+2) sang phần trăm hiển thị 35..95%.
 */
function bipolarToPercent(rawField, overrideVal = undefined) {
  const val = overrideVal !== undefined
    ? overrideVal
    : (rawField && typeof rawField === 'object' && 'value' in rawField ? rawField.value : rawField)

  const state = rawField && typeof rawField === 'object' ? rawField.state : 'observed'

  if (overrideVal === undefined && state === 'unknown')
    return 50

  const num = Number(val)
  if (Number.isNaN(num))
    return 50

  const clamped = Math.max(-2, Math.min(2, num))

  return Math.round(((clamped + 2) / 4) * 60 + 35)
}

/*
 * CHỨC NĂNG: Tính tọa độ đa giác Radar lục giác & 5 thanh Chỉ số phong cách từ DNA thật.
 * INPUT: dna (Object), overrides (Object|null).
 * OUTPUT: { pointsString, dots, axes, styleBars }.
 */
export function computeRadarChartData(dna = null, overrides = null) {
  const tone = dna?.tone_emotion || {}
  const toneOverrides = overrides?.tone_emotion || {}

  const formalityPct = bipolarToPercent(tone.formality, toneOverrides.formality)
  const humorPct = bipolarToPercent(tone.serious_vs_humorous, toneOverrides.serious_vs_humorous)
  const empathicPct = bipolarToPercent(tone.analytic_vs_empathic, toneOverrides.analytic_vs_empathic)
  const assertivePct = bipolarToPercent(tone.gentle_vs_assertive, toneOverrides.gentle_vs_assertive)
  const storyPct = bipolarToPercent(tone.direct_vs_storytelling, toneOverrides.direct_vs_storytelling)

  const confPct = writingConfidenceToPercent(dna?.confidence)
  const structurePct = confPct > 0 ? Math.max(45, confPct) : 70

  const axes = [
    { key: 'formality', label: 'Đời thường', pct: formalityPct, x: 160, yLabel: 20, yPct: 34, anchor: 'middle' },
    { key: 'humor', label: 'Dí dỏm', pct: humorPct, x: 234, yLabel: 74, yPct: 88, anchor: 'start' },
    { key: 'empathic', label: 'Đồng cảm', pct: empathicPct, x: 234, yLabel: 152, yPct: 166, anchor: 'start' },
    { key: 'structure', label: 'Độ rõ DNA', pct: structurePct, x: 160, yLabel: 209, yPct: 223, anchor: 'middle' },
    { key: 'assertive', label: 'Sắc bén', pct: assertivePct, x: 86, yLabel: 152, yPct: 166, anchor: 'end' },
    { key: 'story', label: 'Kể chuyện', pct: storyPct, x: 86, yLabel: 74, yPct: 88, anchor: 'end' },
  ]

  const cx = 160
  const cy = 117
  const maxR = 75

  const dots = axes.map((axis, idx) => {
    const angleRad = ((-90 + idx * 60) * Math.PI) / 180
    const r = maxR * (axis.pct / 100)

    return {
      ...axis,
      cx: Math.round((cx + r * Math.cos(angleRad)) * 10) / 10,
      cy: Math.round((cy + r * Math.sin(angleRad)) * 10) / 10,
    }
  })

  const pointsString = dots.map(d => `${d.cx},${d.cy}`).join(' ')

  const styleBars = [
    { label: 'Đời thường / Gần gũi', percent: formalityPct, color: 'primary', icon: 'tabler-heart' },
    { label: 'Dí dỏm / Hài hước', percent: humorPct, color: 'info', icon: 'tabler-mood-smile' },
    { label: 'Cảm xúc / Đồng cảm', percent: empathicPct, color: 'success', icon: 'tabler-sparkles' },
    { label: 'Kể chuyện / Hình ảnh', percent: storyPct, color: 'warning', icon: 'tabler-book-2' },
    { label: 'Trực diện / Sắc bén', percent: assertivePct, color: 'secondary', icon: 'tabler-speakerphone' },
  ]

  return {
    pointsString,
    dots,
    axes,
    styleBars,
  }
}

/*
 * CHỨC NĂNG: Gắn icon Tabler và màu semantic tự động cho gợi ý kênh xuất bản.
 */
export function resolvePlatformVisual(platformName = '') {
  const lower = String(platformName || '').toLowerCase()

  if (lower.includes('tư vấn') || lower.includes('bán hàng') || lower.includes('messenger') || lower.includes('zalo') || lower.includes('inbox') || lower.includes('chat'))
    return { icon: 'tabler-message-chatbot', color: 'success' }
  if (lower.includes('facebook') || lower.includes('fanpage'))
    return { icon: 'tabler-brand-facebook', color: 'primary' }
  if (lower.includes('tiktok') || lower.includes('reels') || lower.includes('shorts') || lower.includes('video'))
    return { icon: 'tabler-brand-tiktok', color: 'secondary' }
  if (lower.includes('blog') || lower.includes('article') || lower.includes('seo') || lower.includes('web'))
    return { icon: 'tabler-article', color: 'info' }
  if (lower.includes('instagram') || lower.includes('threads'))
    return { icon: 'tabler-brand-instagram', color: 'error' }
  if (lower.includes('email') || lower.includes('mail'))
    return { icon: 'tabler-mail', color: 'warning' }

  return { icon: 'tabler-world', color: 'primary' }
}
