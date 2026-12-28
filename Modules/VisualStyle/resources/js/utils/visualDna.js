/* eslint-disable camelcase */
/*
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ tiện ích chuẩn hóa, đọc nhãn từ Backend (`config/dna_field.php`)
 * và preview cho DNA ảnh 5 nhóm của module VisualStyle.
 * =====================================================================
 *
 * Nguồn dữ liệu duy nhất (Single Source of Truth) nằm ở Backend `config/dna_field.php`
 * (`dna_fields` trả qua `GET /v1/admin/visual-style/styles/options`):
 * - `dnaSectionLabel()`          : đọc tên nhóm DNA từ Backend, có fallback.
 * - `dnaFieldLabel()`            : đọc tên field DNA từ Backend, có fallback.
 * - `dnaValueLabel()`            : đọc nhãn tiếng Việt của enum từ `value_labels` Backend.
 * - `dnaFieldOptions()`          : tạo mảng `{ title, value }` từ `values` + `value_labels` Backend.
 * - `createEmptyDna()`           : tạo khung DNA rỗng hợp lệ cho form tạo mới.
 * - `hydrateDnaFromApi()`        : nạp `dna_json` từ API vào form (xử lý null/partial an toàn).
 * - `serializeDnaForApi()`       : chuẩn hóa DNA từ form thành payload sạch gửi Backend.
 * - `confidenceToPercent()`      : quy đổi confidence (0..1 hoặc 0..100) sang % (0..100).
 * - `buildClientPromptPreview()` : ghép chuỗi tóm tắt DNA 5 phân vùng khi chỉnh tay.
 * - `toSlugFallback()`           : chuẩn hóa chuỗi tiếng Việt sang slug kebab-case dự phòng.
 *
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : `dna_fields` từ `/styles/options`, `dna_json` từ API hoặc form reactive.
 * - OUTPUT: dữ liệu sạch cho UI/API, không gọi mạng hay ghi state ngoài.
 * =====================================================================
 */

/*
 * CHỨC NĂNG: Tra cứu nhãn hiển thị tiếng Việt cho 1 giá trị enum từ `dna_fields` Backend.
 * INPUT: section (string), field (string), value (string|null), dnaFields (Object|null).
 * OUTPUT: string nhãn tiếng Việt (hoặc mã chuỗi gốc nếu chưa khai báo value_labels).
 */
export function dnaValueLabel(section, field, value, dnaFields = null) {
  if (!value)
    return ''

  return dnaFields?.[section]?.fields?.[field]?.value_labels?.[value] || String(value)
}

/*
 * CHỨC NĂNG: Đọc tên hiển thị của 1 nhóm DNA từ `dna_fields` (v1.php), có fallback.
 * INPUT: dnaFields (Object), section (string), fallback (string).
 * OUTPUT: string nhãn nhóm DNA.
 */
export function dnaSectionLabel(dnaFields, section, fallback = '') {
  return dnaFields?.[section]?.label || fallback || section
}

/*
 * CHỨC NĂNG: Đọc tên hiển thị của 1 field DNA từ `dna_fields` (v1.php), có fallback.
 * INPUT: dnaFields (Object), section (string), field (string), fallback (string).
 * OUTPUT: string nhãn field DNA.
 */
export function dnaFieldLabel(dnaFields, section, field, fallback = '') {
  return dnaFields?.[section]?.fields?.[field]?.label || fallback || field
}

/*
 * CHỨC NĂNG: Sinh danh sách option `{ title, value }` cho AppSelect từ `dna_fields` Backend.
 * INPUT: dnaFields (Object từ GET /styles/options), section (string), field (string).
 * OUTPUT: Array<{ title: string, value: string }>.
 */
export function dnaFieldOptions(dnaFields, section, field) {
  const fromApi = dnaFields?.[section]?.fields?.[field]?.values
  const rawValues = Array.isArray(fromApi) ? fromApi : []

  return rawValues.map(value => ({
    title: dnaValueLabel(section, field, value, dnaFields),
    value,
  }))
}

/*
 * CHỨC NĂNG: Tạo khung DNA rỗng chuẩn schema v1 cho form khởi tạo.
 * INPUT: không.
 * OUTPUT: Object dna_json chuẩn với 5 nhóm + 4 trường phụ trợ.
 */
export function createEmptyDna() {
  return {
    composition: {
      camera_angle: null,
      framing_rule: null,
      depth_of_field: null,
      negative_space: null,
      layout_mode: null,
      focal_role: null,
      alignment: null,
    },
    camera: {
      lens_type: null,
      shot_medium: null,
      photography_style: null,
      perspective: null,
      render_mode: null,
      surface_texture: null,
    },
    lighting: {
      tone: null,
      key_light: null,
      shadow_style: null,
      lighting_mode: null,
    },
    environment: {
      setting: null,
      backdrop: '',
      atmosphere: null,
      background_type: null,
    },
    color_mood: {
      palette_hex: [],
      temperature: null,
      contrast: null,
      grade: null,
      color_aesthetic: null,
    },
    typography: {},
    illustration: {},
    decoration: {},
    subject_rules: {
      preserve: [],
      forbidden: [],
    },
    style_constraints: '',
    style_summary: '',
    confidence: null,
    category_suggestions: [],
    tag_suggestions: [],
    taxonomy_suggestion: [],
  }
}

/*
 * CHỨC NĂNG: Nạp `dna_json` trả về từ Backend vào cấu trúc form 8 DNA an toàn.
 * INPUT: raw (Object|null).
 * OUTPUT: Object dna_json đầy đủ cả 8 nhóm không bị mất trường mở rộng V2.
 */
export function hydrateDnaFromApi(raw) {
  const base = createEmptyDna()
  if (!raw || typeof raw !== 'object')
    return base

  const hexList = Array.isArray(raw.color_mood?.palette_hex)
    ? raw.color_mood.palette_hex
      .filter(h => typeof h === 'string' && /^#[0-9a-f]{6}$/i.test(h.trim()))
      .map(h => h.trim().toUpperCase())
      .slice(0, 6)
    : []

  const mergeSection = (key, fallback = {}) => (
    raw[key] && typeof raw[key] === 'object' ? { ...fallback, ...raw[key] } : { ...fallback }
  )

  return {
    composition: mergeSection('composition', base.composition),
    camera: mergeSection('camera', base.camera),
    lighting: mergeSection('lighting', base.lighting),
    environment: {
      ...mergeSection('environment', base.environment),
      backdrop: typeof raw.environment?.backdrop === 'string' ? raw.environment.backdrop : '',
    },
    color_mood: {
      ...mergeSection('color_mood', base.color_mood),
      palette_hex: hexList,
    },
    typography: mergeSection('typography', {}),
    illustration: mergeSection('illustration', {}),
    decoration: mergeSection('decoration', {}),
    subject_rules: {
      preserve: Array.isArray(raw.subject_rules?.preserve)
        ? raw.subject_rules.preserve.filter(v => typeof v === 'string' && v.trim())
        : [],
      forbidden: Array.isArray(raw.subject_rules?.forbidden)
        ? raw.subject_rules.forbidden.filter(v => typeof v === 'string' && v.trim())
        : [],
    },
    style_constraints: typeof raw.style_constraints === 'string' ? raw.style_constraints : '',
    style_summary: typeof raw.style_summary === 'string' ? raw.style_summary : '',
    confidence: raw.confidence !== undefined && raw.confidence !== null && !Number.isNaN(Number(raw.confidence))
      ? Number(raw.confidence)
      : null,
    category_suggestions: Array.isArray(raw.category_suggestions)
      ? raw.category_suggestions.filter(v => typeof v === 'string' && v.trim())
      : [],
    tag_suggestions: Array.isArray(raw.tag_suggestions)
      ? raw.tag_suggestions.filter(v => typeof v === 'string' && v.trim())
      : (Array.isArray(raw.taxonomy_suggestion)
        ? raw.taxonomy_suggestion.filter(v => typeof v === 'string' && v.trim())
        : []),
    taxonomy_suggestion: Array.isArray(raw.taxonomy_suggestion)
      ? raw.taxonomy_suggestion.filter(v => typeof v === 'string' && v.trim())
      : [],
  }
}

/*
 * CHỨC NĂNG: Chuẩn hóa dữ liệu 8 DNA từ form thành payload `dna_json` chuẩn Backend V2.
 * INPUT: formDna (Object).
 * OUTPUT: Object `dna_json` sạch hợp lệ với VisualStyleDnaDefinition::validateDnaV2.
 */
export function serializeDnaForApi(formDna) {
  const dna = formDna || createEmptyDna()

  const cleanList = arr => (Array.isArray(arr)
    ? arr.map(v => String(v || '').trim()).filter(Boolean)
    : [])

  const cleanGroup = group => {
    if (!group || typeof group !== 'object')
      return {}

    const out = {}
    for (const [k, v] of Object.entries(group)) {
      if (v === null || v === undefined)
        continue
      if (k === 'palette_hex') {
        const hexes = cleanList(v)
          .map(h => (h.startsWith('#') ? h.toUpperCase() : `#${h.toUpperCase()}`))
          .filter(h => /^#[0-9A-F]{6}$/.test(h))
          .slice(0, 6)

        if (hexes.length)
          out[k] = hexes
        continue
      }
      if (typeof v === 'boolean') {
        out[k] = v
        continue
      }
      if (Array.isArray(v)) {
        const list = cleanList(v)
        if (list.length)
          out[k] = list
        continue
      }
      if (typeof v === 'string') {
        const trimmed = v.trim()
        if (trimmed)
          out[k] = trimmed
        continue
      }
      if (typeof v === 'object' && Object.keys(v).length)
        out[k] = v
    }

    return out
  }

  return {
    composition: cleanGroup(dna.composition),
    camera: cleanGroup(dna.camera),
    lighting: cleanGroup(dna.lighting),
    environment: cleanGroup(dna.environment),
    color_mood: cleanGroup(dna.color_mood),
    typography: cleanGroup(dna.typography),
    illustration: cleanGroup(dna.illustration),
    decoration: cleanGroup(dna.decoration),
    subject_rules: {
      preserve: cleanList(dna.subject_rules?.preserve).slice(0, 12),
      forbidden: cleanList(dna.subject_rules?.forbidden).slice(0, 12),
    },
    style_constraints: String(dna.style_constraints || '').trim(),
    style_summary: String(dna.style_summary || '').trim(),
    confidence: dna.confidence !== null && dna.confidence !== undefined
      ? Math.min(1, Math.max(0, Number(dna.confidence)))
      : null,
    category_suggestions: cleanList(dna.category_suggestions).slice(0, 3),
    tag_suggestions: cleanList(dna.tag_suggestions).slice(0, 5),
    taxonomy_suggestion: cleanList(dna.taxonomy_suggestion).slice(0, 5),
  }
}

/*
 * CHỨC NĂNG: Kiểm tra dna_json có ít nhất 1 thông số trong 8 nhóm DNA hay không.
 * INPUT: dna (Object|null).
 * OUTPUT: boolean.
 */
export function hasCoreDnaValues(dna) {
  if (!dna || typeof dna !== 'object')
    return false

  const sections = ['composition', 'camera', 'lighting', 'environment', 'color_mood', 'typography', 'illustration', 'decoration']

  return sections.some(section => {
    const group = dna?.[section]
    if (!group || typeof group !== 'object')
      return false

    return Object.values(group).some(value => {
      if (typeof value === 'boolean')
        return value === true
      if (Array.isArray(value))
        return value.some(item => String(item || '').trim().length > 0)

      return String(value || '').trim().length > 0
    })
  })
}

/*
 * CHỨC NĂNG: Quy đổi điểm độ tin cậy (0..1 từ Backend hoặc 0..100 từ UI tĩnh) sang %.
 * INPUT: confidence (number|null|undefined).
 * OUTPUT: number nguyên trong khoảng 0..100.
 */
export function confidenceToPercent(confidence) {
  if (confidence === null || confidence === undefined || Number.isNaN(Number(confidence)))
    return 0

  const num = Number(confidence)
  if (num <= 1)
    return Math.round(Math.max(0, num) * 100)

  return Math.round(Math.min(100, Math.max(0, num)))
}

/*
 * CHỨC NĂNG: Ghép chuỗi tóm tắt DNA 5 phân vùng đọc tự nhiên từ dữ liệu form hiện tại.
 * INPUT: dna (Object), styleName (string), negativePrompt (string), dnaFields (Object|null).
 * OUTPUT: string mô tả tóm tắt xem trước.
 */
export function buildClientPromptPreview(dna, styleName = '', negativePrompt = '', dnaFields = null) {
  const parts = []

  const comp = [
    dnaValueLabel('composition', 'framing_rule', dna?.composition?.framing_rule, dnaFields),
    dnaValueLabel('composition', 'camera_angle', dna?.composition?.camera_angle, dnaFields),
    dnaValueLabel('composition', 'depth_of_field', dna?.composition?.depth_of_field, dnaFields),
    dnaValueLabel('composition', 'negative_space', dna?.composition?.negative_space, dnaFields),
  ].filter(Boolean)

  if (comp.length)
    parts.push(`${dnaSectionLabel(dnaFields, 'composition', 'Bố cục')}: ${comp.join(', ')}`)

  const cam = [
    dnaValueLabel('camera', 'photography_style', dna?.camera?.photography_style, dnaFields),
    dnaValueLabel('camera', 'shot_medium', dna?.camera?.shot_medium, dnaFields),
    dnaValueLabel('camera', 'lens_type', dna?.camera?.lens_type, dnaFields),
    dnaValueLabel('camera', 'perspective', dna?.camera?.perspective, dnaFields),
  ].filter(Boolean)

  if (cam.length)
    parts.push(`${dnaSectionLabel(dnaFields, 'camera', 'Ống kính & Chất ảnh')}: ${cam.join(', ')}`)

  const light = [
    dnaValueLabel('lighting', 'tone', dna?.lighting?.tone, dnaFields),
    dnaValueLabel('lighting', 'key_light', dna?.lighting?.key_light, dnaFields),
    dnaValueLabel('lighting', 'shadow_style', dna?.lighting?.shadow_style, dnaFields),
  ].filter(Boolean)

  if (light.length)
    parts.push(`${dnaSectionLabel(dnaFields, 'lighting', 'Ánh sáng')}: ${light.join(', ')}`)

  const env = [
    dnaValueLabel('environment', 'setting', dna?.environment?.setting, dnaFields),
    dnaValueLabel('environment', 'atmosphere', dna?.environment?.atmosphere, dnaFields),
    String(dna?.environment?.backdrop || '').trim(),
  ].filter(Boolean)

  if (env.length)
    parts.push(`${dnaSectionLabel(dnaFields, 'environment', 'Bối cảnh')}: ${env.join(', ')}`)

  const palette = Array.isArray(dna?.color_mood?.palette_hex) ? dna.color_mood.palette_hex : []

  const color = [
    dnaValueLabel('color_mood', 'color_aesthetic', dna?.color_mood?.color_aesthetic, dnaFields),
    dnaValueLabel('color_mood', 'temperature', dna?.color_mood?.temperature, dnaFields),
    dnaValueLabel('color_mood', 'contrast', dna?.color_mood?.contrast, dnaFields),
    dnaValueLabel('color_mood', 'grade', dna?.color_mood?.grade, dnaFields),
    palette.length ? `bảng màu ${palette.join(' ')}` : '',
  ].filter(Boolean)

  if (color.length)
    parts.push(`${dnaSectionLabel(dnaFields, 'color_mood', 'Màu sắc & Hơi hướng ảnh')}: ${color.join(', ')}`)

  const extraSections = [
    ['typography', 'Kiểu chữ'],
    ['illustration', 'Minh họa'],
    ['decoration', 'Họa tiết'],
  ]

  for (const [secKey, fallbackLabel] of extraSections) {
    const grp = dna?.[secKey]
    if (grp && typeof grp === 'object') {
      const vals = Object.entries(grp)
        .map(([fk, fv]) => {
          if (Array.isArray(fv))
            return fv.filter(Boolean).join(', ')
          if (typeof fv === 'string' && fv.trim())
            return dnaValueLabel(secKey, fk, fv, dnaFields)

          return ''
        })
        .filter(Boolean)

      if (vals.length)
        parts.push(`${dnaSectionLabel(dnaFields, secKey, fallbackLabel)}: ${vals.slice(0, 4).join(', ')}`)
    }
  }

  const constraints = String(dna?.style_constraints || '').trim()
  if (constraints)
    parts.push(`Ràng buộc: ${constraints}`)

  if (!parts.length) {
    const title = String(styleName || '').trim()

    return title
      ? `Chưa chọn thông số DNA cho "${title}" — hãy giải mã từ ảnh mẫu hoặc chọn 8 nhóm DNA bên trái.`
      : 'Chưa có thông số DNA — hãy chọn ảnh mẫu để giải mã hoặc thiết lập thủ công 8 nhóm DNA.'
  }

  const neg = String(negativePrompt || '').trim()
  if (neg)
    parts.push(`Loại trừ: ${neg}`)

  return `${parts.join(' • ')}.`
}

/*
 * CHỨC NĂNG: Chuyển chuỗi tiếng Việt sang slug kebab-case dự phòng khi offline.
 * INPUT: source (string).
 * OUTPUT: string slug chỉ gồm [a-z0-9-].
 */
export function toSlugFallback(source) {
  return String(source || '')
    .normalize('NFD')
    .replace(/[\u0300-\u036F]/g, '')
    .replace(/đ/gi, 'd')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
}
