/*
 * =====================================================================
 * CHỨC NĂNG FILE: Tập hợp các hàm chuyển đổi thuần (pure mapper) giữa
 * API VisualStyleResource và view model của Card / Dialog / Duplicate.
 * =====================================================================
 *
 * Tuân thủ `docs/architecture/FRONTEND_FOLDER_NAMING_STANDARD.md`:
 * - Đặt trong `utils/` vì toàn bộ hàm đều thuần, không phụ thuộc Vue reactivity.
 *
 * CÁC HÀM EXPORT TRONG FILE:
 * - formatUpdatedAt(isoString): Định dạng thời gian cập nhật ngắn gọn tiếng Việt.
 * - mapStyleToCard(raw, dnaFields): Map VisualStyleResource sang model Card & Preview.
 * - buildDuplicateStylePayload(raw): Dựng payload nhân bản hồ sơ sang bản nháp mới.
 *
 * INPUT/OUTPUT CỦA MODULE (tổng thể):
 * - INPUT : Bản ghi `raw` từ API và `dnaFields` từ options.
 * - OUTPUT: Chuỗi hiển thị, Object card chuẩn hóa hoặc payload gửi API.
 * =====================================================================
 */

/* eslint-disable camelcase */
import {
  buildClientPromptPreview,
  confidenceToPercent,
  dnaValueLabel,
  serializeDnaForApi,
} from './visualDna'

/**
 * CHỨC NĂNG: Định dạng thời gian cập nhật ngắn gọn theo ngôn ngữ Việt.
 * INPUT: isoString (string|null).
 * OUTPUT: string.
 */
export function formatUpdatedAt(isoString) {
  if (!isoString)
    return 'Chưa cập nhật'

  const date = new Date(isoString)
  if (Number.isNaN(date.getTime()))
    return 'Chưa cập nhật'

  const now = new Date()
  const isToday = date.toDateString() === now.toDateString()
  if (isToday)
    return `Hôm nay, ${date.toLocaleTimeString('vi-VN', { hour: '2-digit', minute: '2-digit' })}`

  return date.toLocaleDateString('vi-VN', { day: '2-digit', month: '2-digit', year: 'numeric' })
}

/**
 * CHỨC NĂNG: Chuyển bản ghi API VisualStyleResource thành dữ liệu hiển thị cho VisualDnaCard & Dialog.
 * INPUT: raw (Object từ GET /styles), dnaFields (Object từ GET /styles/options).
 * OUTPUT: Object chuẩn cho Card + giữ nguyên `_raw` cho thao tác API.
 */
export function mapStyleToCard(raw, dnaFields = {}) {
  const dna = raw?.dna_json || {}
  const fields = dnaFields || {}

  const compositionParts = [
    dnaValueLabel('composition', 'framing_rule', dna.composition?.framing_rule, fields),
    dnaValueLabel('composition', 'camera_angle', dna.composition?.camera_angle, fields),
    dnaValueLabel('composition', 'depth_of_field', dna.composition?.depth_of_field, fields),
    dnaValueLabel('composition', 'negative_space', dna.composition?.negative_space, fields),
  ].filter(Boolean)

  const cameraParts = [
    dnaValueLabel('camera', 'photography_style', dna.camera?.photography_style, fields),
    dnaValueLabel('camera', 'shot_medium', dna.camera?.shot_medium, fields),
    dnaValueLabel('camera', 'lens_type', dna.camera?.lens_type, fields),
    dnaValueLabel('camera', 'perspective', dna.camera?.perspective, fields),
  ].filter(Boolean)

  const lightingParts = [
    dnaValueLabel('lighting', 'tone', dna.lighting?.tone, fields),
    dnaValueLabel('lighting', 'key_light', dna.lighting?.key_light, fields),
    dnaValueLabel('lighting', 'shadow_style', dna.lighting?.shadow_style, fields),
  ].filter(Boolean)

  const environmentParts = [
    dnaValueLabel('environment', 'setting', dna.environment?.setting, fields),
    dnaValueLabel('environment', 'atmosphere', dna.environment?.atmosphere, fields),
    String(dna.environment?.backdrop || '').trim(),
  ].filter(Boolean)

  const colorParts = [
    dnaValueLabel('color_mood', 'color_aesthetic', dna.color_mood?.color_aesthetic, fields),
    dnaValueLabel('color_mood', 'temperature', dna.color_mood?.temperature, fields),
    dnaValueLabel('color_mood', 'contrast', dna.color_mood?.contrast, fields),
    dnaValueLabel('color_mood', 'grade', dna.color_mood?.grade, fields),
  ].filter(Boolean)

  const summarizeV2Section = secKey => {
    const grp = dna?.[secKey]
    if (!grp || typeof grp !== 'object')
      return 'Chưa thiết lập'

    const vals = Object.entries(grp)
      .map(([fk, fv]) => {
        if (Array.isArray(fv))
          return fv.filter(Boolean).join(', ')
        if (typeof fv === 'string' && fv.trim())
          return dnaValueLabel(secKey, fk, fv, fields)

        return ''
      })
      .filter(Boolean)

    return vals.length ? vals.slice(0, 4).join(' • ') : 'Chưa thiết lập'
  }

  const shots = Array.isArray(raw?.shots) ? raw.shots : []
  const activeShots = shots.filter(s => s?.is_active !== false)
  const ratiosSource = activeShots.length ? activeShots : shots
  const aspectRatios = [...new Set(ratiosSource.map(s => s?.suggested_aspect_ratio).filter(Boolean))]

  const categoryNames = Array.isArray(raw?.categories) ? raw.categories.map(c => c?.name).filter(Boolean) : []
  const tagNames = Array.isArray(raw?.tags) ? raw.tags.map(t => t?.name).filter(Boolean) : []
  const taxonomyTags = [...new Set([...categoryNames, ...tagNames])]

  const refMedia = raw?.reference_media || null
  const thumbnailUrl = refMedia?.conversions?.featured || refMedia?.url || refMedia?.thumb_url || ''

  const toneLabel = dnaValueLabel('lighting', 'tone', dna.lighting?.tone, fields)
  const lensLabel = dnaValueLabel('camera', 'lens_type', dna.camera?.lens_type, fields)
  const angleLabel = dnaValueLabel('composition', 'camera_angle', dna.composition?.camera_angle, fields)

  return {
    id: raw.id,
    name: raw.name || 'Hồ sơ chưa đặt tên',
    slug: raw.slug || '',
    designType: raw.design_type || 'product_photo',
    description: raw.description || 'Chưa có mô tả tổng quan phong cách.',
    thumbnailUrl,
    version: Number(raw.version ?? 1),
    status: raw.status || 'draft',
    isEnabled: Boolean(raw.is_enabled ?? true),
    confidence: confidenceToPercent(dna.confidence),
    shotsCount: Number(raw.shots_count ?? shots.length),
    shots,
    aspectRatios,
    categories: categoryNames,
    tags: tagNames,
    taxonomyTags,
    accentColor: raw.status === 'failed' ? 'error' : 'primary',
    icon: 'tabler-photo-spark',
    updatedAt: formatUpdatedAt(raw.updated_at),
    negativePrompt: raw.negative_prompt || '',
    compiledPromptPreview: raw.compiled_prompt_preview
      || buildClientPromptPreview(dna, raw.name, raw.negative_prompt, fields),
    lastError: raw.analysis_meta_json?.last_error || '',
    analysisModel: raw.analysis_meta_json?.model || '',
    dna: {
      composition: {
        label: compositionParts.length ? compositionParts.join(' • ') : 'Chưa thiết lập',
      },
      camera: {
        lensLabel,
        angleLabel,
        summaryLabel: cameraParts.length ? cameraParts.join(' • ') : 'Chưa thiết lập',
      },
      lighting: {
        toneKey: dna.lighting?.tone || '',
        toneLabel,
        summaryLabel: lightingParts.length ? lightingParts.join(' • ') : 'Chưa thiết lập',
      },
      environment: {
        settingLabel: environmentParts.length ? environmentParts.join(' • ') : 'Chưa thiết lập',
      },
      colorMood: {
        moodLabel: colorParts.length ? colorParts.join(' • ') : 'Chưa thiết lập',
        paletteHex: Array.isArray(dna.color_mood?.palette_hex) ? dna.color_mood.palette_hex : [],
      },
      typography: {
        summaryLabel: summarizeV2Section('typography'),
      },
      illustration: {
        summaryLabel: summarizeV2Section('illustration'),
      },
      decoration: {
        summaryLabel: summarizeV2Section('decoration'),
      },
      subjectRules: {
        preserve: Array.isArray(dna.subject_rules?.preserve) ? dna.subject_rules.preserve : [],
        forbidden: Array.isArray(dna.subject_rules?.forbidden) ? dna.subject_rules.forbidden : [],
      },
      styleConstraints: String(dna.style_constraints || '').trim(),
    },
    _raw: raw,
  }
}

/**
 * CHỨC NĂNG: Dựng payload chuẩn để nhân bản hồ sơ Visual Style thành bản nháp mới qua POST /styles.
 * INPUT: raw (Object VisualStyleResource gốc).
 * OUTPUT: Object payload gửi API.
 */
export function buildDuplicateStylePayload(raw) {
  return {
    name: `${raw.name} (Bản sao)`,
    description: raw.description || null,
    schema_version: raw.schema_version || '2.0',
    design_type: raw.design_type || 'product_photo',
    field_locks_json: raw.field_locks_json && typeof raw.field_locks_json === 'object'
      ? { ...raw.field_locks_json }
      : {},
    reference_media_id: raw.reference_media_id || null,
    dna_json: raw.dna_json ? serializeDnaForApi(raw.dna_json) : null,
    negative_prompt: raw.negative_prompt || null,
    status: 'draft',
    is_enabled: true,
    category_ids: Array.isArray(raw.categories) ? raw.categories.map(c => c.id) : [],
    tag_ids: Array.isArray(raw.tags) ? raw.tags.map(t => t.id) : [],
    shots: Array.isArray(raw.shots)
      ? raw.shots.map((shot, idx) => ({
        code: shot.code,
        name: shot.name,
        description: shot.description || null,
        composition_override_json: shot.composition_override_json || null,
        camera_override_json: shot.camera_override_json || null,
        prompt_suffix: shot.prompt_suffix || null,
        suggested_aspect_ratio: shot.suggested_aspect_ratio || '16:9',
        sort_order: shot.sort_order ?? idx * 10,
        is_active: shot.is_active !== false,
      }))
      : [],
  }
}
