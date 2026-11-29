<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện tạo mới & giải mã DNA Visual Style nối API thật.
  =====================================================================

  Cung cấp biểu mẫu chuẩn Vuexy (2 cột 8/4) nối trực tiếp vào Backend
  `Modules/VisualStyle`, `Modules/Media`, `Modules/Taxonomy` và `Modules/Core`:
  - Nạp động cấu hình 5 phân vùng DNA, tỷ lệ khung hình và bộ góc chụp từ
  `GET /v1/admin/visual-style/styles/options`.
  - Card 1: Tên hồ sơ, `SlugField` (tự gợi ý khi blur tên, khóa theo
  `slugTouched` khi người dùng tự sửa), `<TaxonomyField>` và mô tả tổng quan.
  - Card 2: Chọn/tải ảnh tham chiếu qua `<MediaSlotField />` (`visual_style.reference`),
  bấm "Giải mã DNA" gọi `POST /styles/analyze` (202, stateless) và poll
  `GET /styles/analyses/{taskRunId}` — chỉ ghi bảng `visual_styles` khi bấm Lưu.
  - Card 3: Cấu hình đầy đủ 5 nhóm DNA và tab Quy tắc chủ thể.
  - Card 4: Bộ góc chụp `shots` nạp từ cấu hình chuẩn của Backend.
  - Cột phải: Thẻ xem trước `VisualDnaCard`, preview Prompt 7 lớp và nút Lưu.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route `/admin/visual-style/visual-styles/create`.
  - OUTPUT: Tạo bản ghi `VisualStyle` thật qua `POST /styles` và quay về danh sách.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { onBeforeRouteLeave, useRouter } from 'vue-router'
import SlugField from '@modules/Core/resources/js/components/SlugField.vue'
import { slugApi } from '@modules/Core/resources/js/services/slugApi'
import MediaSlotField from '@modules/Media/resources/js/components/MediaSlotField.vue'
import TaxonomyField from '@modules/Taxonomy/resources/js/components/TaxonomyField.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { fieldErrors, firstErrorMessage } from '@/utils/api'
import VisualDnaCard from '../components/VisualDnaCard.vue'
import { useVisualStyleStore } from '../stores/visualStyle'
import {
  buildClientPromptPreview,
  confidenceToPercent,
  createEmptyDna,
  dnaFieldLabel,
  dnaFieldOptions,
  dnaSectionLabel,
  dnaValueLabel,
  hydrateDnaFromApi,
  serializeDnaForApi,
  toSlugFallback,
} from '../utils/visualDna'

const router = useRouter()
const snackbar = useSnackbar()
const store = useVisualStyleStore()

const SLUG_REGEX = /^[a-z0-9]+(?:-[a-z0-9]+)*$/
const POLL_INTERVAL_MS = 2000
const POLL_MAX_ATTEMPTS = 90 // ~3 phút

const DEFAULT_SHOT_PRESETS = [
  { code: 'hero', name: 'Hero — Ảnh chủ đạo', description: 'Ảnh chính đại diện thương hiệu, giữ trọn DNA gốc', suggested_aspect_ratio: '16:9', sort_order: 0, prompt_suffix: '', enabled: true },
  { code: 'thumbnail', name: 'Thumbnail — Ảnh bìa', description: 'Ảnh bìa bài viết/video: tương phản cao, chủ thể nổi bật', suggested_aspect_ratio: '16:9', sort_order: 10, prompt_suffix: '', enabled: true },
  { code: 'social_feed', name: 'Social Feed — Ảnh đăng mạng xã hội', description: 'Tỷ lệ dọc nhẹ cho Facebook/Instagram feed', suggested_aspect_ratio: '4:5', sort_order: 20, prompt_suffix: '', enabled: true },
  { code: 'story', name: 'Story — Ảnh dọc màn hình', description: '9:16 cho Reels/Shorts/TikTok', suggested_aspect_ratio: '9:16', sort_order: 30, prompt_suffix: '', enabled: false },
  { code: 'b_roll', name: 'B-Roll — Ảnh nền phụ', description: 'Chi tiết cận cảnh hỗ trợ kể chuyện, bokeh hậu cảnh', suggested_aspect_ratio: '16:9', sort_order: 40, prompt_suffix: '', enabled: false },
]

const COLOR_HEX_SUGGESTIONS = ['#0F172A', '#1E3A8A', '#38BDF8', '#F59E0B', '#EC4899', '#10B981', '#F8FAFC']
const DEFAULT_PRESERVE_SUGGESTIONS = ['Giữ rõ logo', 'Giữ nét khuôn mặt', 'Giữ đúng dáng sản phẩm', 'Chữ sắc nét', 'Màu sắc thương hiệu', 'Chất liệu bề mặt']
const DEFAULT_FORBIDDEN_SUGGESTIONS = ['Không watermark', 'Không biến dạng bàn tay', 'Không thừa ngón tay', 'Không chữ lỗi hoặc mờ', 'Không nền rối', 'Không da nhựa giả tạo']

const formRef = ref(null)
const nameInputRef = ref(null)
const dnaSectionTab = ref('composition')
const newHexInput = ref('')
const justSaved = ref(false)

// Trạng thái Slug (giống cơ chế WritingStyle để không ghi đè khi người dùng tự sửa).
const slugTouched = ref(false)
const slugSuggesting = ref(false)
const slugAvailable = ref(null)
const slugTakenBy = ref(null)
let slugRequestSeq = 0
let lastAutoSlugSource = ''

// Trạng thái giải mã AI Vision + polling có AbortController (stateless, chưa ghi DB).
const completedTaskRunId = ref(null)
const analyzing = ref(false)
const analyzeStatus = ref('') // '' | 'analyzing' | 'analyzed' | 'failed'
const analyzeError = ref('')
const analysisMeta = ref(null)
const referencePreviewUrl = ref('')
const formErrors = ref({})

let pollController = null
let pollTimer = null

const form = reactive({
  name: '',
  slug: '',
  description: '',
  referenceMediaId: null,
  categoryIds: [],
  tagIds: [],
  newTags: [],
  negativePrompt: '',
  isActive: true,
  dna: createEmptyDna(),
  shotPresets: DEFAULT_SHOT_PRESETS.map(item => ({ ...item })),
})

const dnaFields = computed(() => store.options?.dna_fields || {})
const aspectRatioOptions = computed(() => store.options?.aspect_ratios || ['16:9', '9:16', '1:1', '4:5'])
const preserveSuggestions = computed(() => store.options?.subject_rule_suggestions?.preserve || DEFAULT_PRESERVE_SUGGESTIONS)
const forbiddenSuggestions = computed(() => store.options?.subject_rule_suggestions?.forbidden || DEFAULT_FORBIDDEN_SUGGESTIONS)

const sectionLabel = (section, fallback) => dnaSectionLabel(dnaFields.value, section, fallback)
const fieldLabel = (section, field, fallback) => dnaFieldLabel(dnaFields.value, section, field, fallback)

const compositionAngleOptions = computed(() => dnaFieldOptions(dnaFields.value, 'composition', 'camera_angle'))
const compositionFramingOptions = computed(() => dnaFieldOptions(dnaFields.value, 'composition', 'framing_rule'))
const compositionDofOptions = computed(() => dnaFieldOptions(dnaFields.value, 'composition', 'depth_of_field'))
const compositionNegativeSpaceOptions = computed(() => dnaFieldOptions(dnaFields.value, 'composition', 'negative_space'))

const cameraLensOptions = computed(() => dnaFieldOptions(dnaFields.value, 'camera', 'lens_type'))
const cameraMediumOptions = computed(() => dnaFieldOptions(dnaFields.value, 'camera', 'shot_medium'))
const cameraPerspectiveOptions = computed(() => dnaFieldOptions(dnaFields.value, 'camera', 'perspective'))

const lightingToneOptions = computed(() => dnaFieldOptions(dnaFields.value, 'lighting', 'tone'))
const lightingKeyLightOptions = computed(() => dnaFieldOptions(dnaFields.value, 'lighting', 'key_light'))
const lightingShadowStyleOptions = computed(() => dnaFieldOptions(dnaFields.value, 'lighting', 'shadow_style'))

const environmentSettingOptions = computed(() => dnaFieldOptions(dnaFields.value, 'environment', 'setting'))
const environmentAtmosphereOptions = computed(() => dnaFieldOptions(dnaFields.value, 'environment', 'atmosphere'))

const colorTemperatureOptions = computed(() => dnaFieldOptions(dnaFields.value, 'color_mood', 'temperature'))
const colorContrastOptions = computed(() => dnaFieldOptions(dnaFields.value, 'color_mood', 'contrast'))
const colorGradeOptions = computed(() => dnaFieldOptions(dnaFields.value, 'color_mood', 'grade'))

const enabledShots = computed(() => form.shotPresets.filter(shot => shot.enabled))

const activeAspectRatios = computed(() => {
  return [...new Set(enabledShots.value.map(shot => shot.suggested_aspect_ratio).filter(Boolean))]
})

const hasAnyCoreDna = computed(() => {
  const sections = ['composition', 'camera', 'lighting', 'environment', 'color_mood']

  return sections.some(section => {
    const group = form.dna?.[section]
    if (!group || typeof group !== 'object')
      return false

    return Object.values(group).some(value => {
      if (Array.isArray(value))
        return value.some(item => String(item || '').trim().length > 0)

      return String(value || '').trim().length > 0
    })
  })
})

const hasUnsavedChanges = computed(() => {
  if (justSaved.value)
    return false

  return Boolean(
    form.name.trim()
    || form.slug.trim()
    || form.description.trim()
    || form.referenceMediaId
    || form.negativePrompt.trim()
    || completedTaskRunId.value
    || hasAnyCoreDna.value
    || form.dna?.subject_rules?.preserve?.length
    || form.dna?.subject_rules?.forbidden?.length
    || form.dna?.style_constraints?.trim(),
  )
})

const compiledPromptPreview = computed(() => {
  return buildClientPromptPreview(form.dna, form.name, form.negativePrompt, dnaFields.value)
})

const previewStatus = computed(() => {
  if (analyzing.value)
    return 'analyzing'
  if (analyzeStatus.value === 'failed')
    return 'failed'
  if (form.isActive)
    return 'active'

  return analyzeStatus.value === 'analyzed' ? 'analyzed' : 'draft'
})

const previewCardItem = computed(() => ({
  id: 0,
  name: form.name.trim() || 'Hồ sơ Visual Style mới',
  description: form.description.trim() || 'Chưa nhập mô tả tổng quan phong cách.',
  thumbnailUrl: referencePreviewUrl.value,
  version: 1,
  status: previewStatus.value,
  confidence: confidenceToPercent(form.dna.confidence),
  shotsCount: enabledShots.value.length,
  aspectRatios: activeAspectRatios.value,
  taxonomyTags: form.newTags.slice(0, 2),
  accentColor: 'primary',
  icon: 'tabler-photo-spark',
  updatedAt: analyzeStatus.value === 'analyzed' ? 'Đã giải mã DNA' : 'Xem trước',
  dna: {
    lighting: {
      toneLabel: dnaValueLabel('lighting', 'tone', form.dna.lighting.tone, dnaFields.value),
    },
    camera: {
      lensLabel: dnaValueLabel('camera', 'lens_type', form.dna.camera.lens_type, dnaFields.value),
    },
    colorMood: {
      paletteHex: form.dna.color_mood.palette_hex || [],
    },
  },
}))

const flatValidationErrors = computed(() => {
  const out = []
  for (const val of Object.values(formErrors.value || {})) {
    if (Array.isArray(val))
      out.push(...val)
    else if (val)
      out.push(String(val))
  }

  return out
})

/*
 * CHỨC NĂNG: Nạp cấu hình options từ Backend và đổ bộ shot presets chuẩn vào form.
 * INPUT: không.
 * OUTPUT: Promise<void>.
 */
async function initOptions() {
  try {
    const data = await store.fetchOptions()
    if (Array.isArray(data?.shot_presets) && data.shot_presets.length) {
      form.shotPresets = data.shot_presets.map((preset, idx) => ({
        code: preset.code,
        name: preset.name,
        description: preset.description || '',
        suggested_aspect_ratio: preset.suggested_aspect_ratio || '16:9',
        sort_order: preset.sort_order ?? idx * 10,
        prompt_suffix: preset.prompt_suffix || '',
        enabled: ['hero', 'thumbnail', 'social_feed'].includes(preset.code),
      }))
    }
  } catch {
    // Fallback sang bộ enum & shot preset mặc định cục bộ khi không tải được options.
  }
}

/*
 * CHỨC NĂNG: Điều hướng quay lại trang danh sách Visual Styles.
 * INPUT: không.
 * OUTPUT: Promise điều hướng router.
 */
function goBackToList() {
  router.push({ name: 'admin-visual-style-visual-styles-list' })
}

/*
 * CHỨC NĂNG: Hủy vòng polling giải mã hiện tại (nếu có).
 * INPUT: không.
 * OUTPUT: void.
 */
function stopPolling() {
  if (pollTimer) {
    clearTimeout(pollTimer)
    pollTimer = null
  }
  if (pollController) {
    pollController.abort()
    pollController = null
  }
}

/*
 * CHỨC NĂNG: Reset trạng thái giải mã AI khi người dùng đổi hoặc gỡ ảnh tham chiếu.
 * INPUT: không.
 * OUTPUT: void.
 */
function resetAnalysisState() {
  stopPolling()
  analyzing.value = false
  analyzeStatus.value = ''
  analyzeError.value = ''
  analysisMeta.value = null
  completedTaskRunId.value = null
}

/*
 * CHỨC NĂNG: Cập nhật preview sắc nét khi chọn ảnh từ `<MediaSlotField />`.
 * INPUT: asset (Object MediaAsset từ MediaPickerDialog).
 * OUTPUT: void.
 */
function onReferenceMediaSelected(asset) {
  if (!asset)
    return

  referencePreviewUrl.value = asset.conversions?.featured || asset.url || asset.conversions?.thumb || ''
}

watch(() => form.referenceMediaId, (newId, oldId) => {
  if (!newId) {
    referencePreviewUrl.value = ''
    resetAnalysisState()

    return
  }

  if (oldId && Number(newId) !== Number(oldId))
    resetAnalysisState()
})

/*
 * CHỨC NĂNG: Xin slug khả dụng từ Core slugApi theo nguồn nhập (fallback local nếu offline).
 * INPUT: source (string), opts ({ applySlug?: boolean }).
 * OUTPUT: Promise<void>.
 */
async function runSlugSuggest(source, { applySlug = true } = {}) {
  const src = String(source || '').trim()
  if (!src)
    return

  const seq = ++slugRequestSeq

  slugSuggesting.value = true
  try {
    const res = await slugApi.suggest({
      source: src,
      sluggable_type: 'visual_style',
      sluggable_id: null,
    })

    if (seq !== slugRequestSeq || !res)
      return

    if (applySlug && res.slug) {
      form.slug = res.slug
      if (!slugTouched.value)
        lastAutoSlugSource = src
    }
    slugAvailable.value = res.available ?? null
    slugTakenBy.value = res.taken_by ?? null
  } catch {
    if (seq !== slugRequestSeq)
      return

    if (applySlug) {
      form.slug = toSlugFallback(src)
      if (!slugTouched.value)
        lastAutoSlugSource = src
    }
    slugAvailable.value = null
    slugTakenBy.value = null
  } finally {
    if (seq === slugRequestSeq)
      slugSuggesting.value = false
  }
}

/*
 * CHỨC NĂNG: Đánh dấu người dùng tự chỉnh ô Slug để blur Tên không ghi đè.
 * INPUT: value (string).
 * OUTPUT: void.
 */
function onSlugInput(value) {
  slugTouched.value = String(value || '').trim().length > 0
  slugAvailable.value = null
  slugTakenBy.value = null
}

/*
 * CHỨC NĂNG: Gợi ý slug tự động khi rời ô Tên (chỉ ghi đè nếu người dùng chưa sửa Slug).
 * INPUT: không.
 * OUTPUT: void.
 */
function onNameBlur() {
  if (!form.name.trim())
    return

  runSlugSuggest(form.name, { applySlug: !slugTouched.value })
}

/*
 * CHỨC NĂNG: Chuẩn hóa và kiểm tra slug khi rời ô Slug.
 * INPUT: không.
 * OUTPUT: void.
 */
function onSlugBlur() {
  const source = form.slug.trim() || form.name.trim()
  if (!source)
    return

  runSlugSuggest(source, { applySlug: true })
}

/*
 * CHỨC NĂNG: Đổ kết quả giải mã DNA từ SystemTaskRun vào form (không tạo bản ghi DB).
 * INPUT: analysis (Object { dna_json, analysis_meta_json }).
 * OUTPUT: void.
 */
function applyAnalysisResult(analysis) {
  if (!analysis)
    return

  if (analysis.dna_json)
    form.dna = hydrateDnaFromApi(analysis.dna_json)

  analysisMeta.value = analysis.analysis_meta_json || null
}

/*
 * CHỨC NĂNG: Poll định kỳ `GET /styles/analyses/{taskRunId}` tới khi job kết thúc.
 * INPUT: runId (string UUID), attempt (number).
 * OUTPUT: Promise<void>.
 */
async function pollAnalyzeStatus(runId, attempt = 0) {
  if (!pollController || pollController.signal.aborted)
    return

  try {
    const res = await store.fetchAnalysisStatus(runId, { signal: pollController.signal })

    if (!pollController || pollController.signal.aborted)
      return

    if (res?.status === 'completed') {
      analyzing.value = false
      analyzeStatus.value = 'analyzed'
      analyzeError.value = ''
      completedTaskRunId.value = runId
      applyAnalysisResult(res)
      stopPolling()
      snackbar.success('Giải mã DNA từ ảnh tham chiếu hoàn tất! Bạn có thể tinh chỉnh lại rồi bấm Lưu hồ sơ.')

      return
    }

    if (res?.status === 'failed' || res?.status === 'cancelled') {
      analyzing.value = false
      analyzeStatus.value = 'failed'
      analyzeError.value = res?.error_message || 'Vision AI không giải mã được ảnh này. Hãy thử lại hoặc chọn ảnh tham chiếu rõ nét hơn.'
      stopPolling()
      snackbar.error(analyzeError.value)

      return
    }

    if (attempt + 1 >= POLL_MAX_ATTEMPTS) {
      analyzing.value = false
      analyzeStatus.value = 'failed'
      analyzeError.value = 'Quá thời gian chờ giải mã AI. Bạn có thể kiểm tra tiến độ ở popup Tác vụ hệ thống hoặc thử lại.'
      stopPolling()
      snackbar.warning(analyzeError.value)

      return
    }

    pollTimer = setTimeout(() => {
      pollAnalyzeStatus(runId, attempt + 1)
    }, POLL_INTERVAL_MS)
  } catch (err) {
    if (err?.name === 'AbortError' || pollController?.signal.aborted)
      return

    analyzing.value = false
    analyzeStatus.value = 'failed'
    analyzeError.value = firstErrorMessage(err) || 'Mất kết nối khi theo dõi tiến độ giải mã DNA.'
    stopPolling()
    snackbar.error(analyzeError.value)
  }
}

/*
 * CHỨC NĂNG: Gọi POST /styles/analyze (202, stateless) đẩy job giải mã DNA ảnh và bắt đầu polling.
 * INPUT: không.
 * OUTPUT: Promise<void>.
 */
async function startVisionAnalyze() {
  if (!form.referenceMediaId)
    return snackbar.warning('Vui lòng chọn hoặc tải lên một ảnh tham chiếu trước khi giải mã.')

  stopPolling()
  formErrors.value = {}
  analyzeError.value = ''
  analyzing.value = true
  analyzeStatus.value = 'analyzing'

  try {
    const res = await store.analyzeImage({
      reference_media_id: Number(form.referenceMediaId),
      name: form.name.trim() || undefined,
      description: form.description.trim() || undefined,
    })

    const runId = String(res?.task_run_id || '')
    if (!runId)
      throw new Error('Không nhận được mã phiên giải mã từ máy chủ.')

    snackbar.info('Đã đưa yêu cầu giải mã DNA ảnh vào hàng đợi xử lý nền.')

    pollController = new AbortController()
    pollTimer = setTimeout(() => {
      pollAnalyzeStatus(runId, 0)
    }, POLL_INTERVAL_MS)
  } catch (err) {
    analyzing.value = false
    analyzeStatus.value = 'failed'
    formErrors.value = fieldErrors(err)
    analyzeError.value = firstErrorMessage(err) || 'Không thể khởi chạy giải mã DNA ảnh.'
    snackbar.error(analyzeError.value)
  }
}

/*
 * CHỨC NĂNG: Bật/tắt 1 tag gợi ý từ AI vào danh sách `form.newTags` (tạo tự động lúc lưu).
 * INPUT: tagName (string).
 * OUTPUT: void.
 */
function toggleSuggestedTag(tagName) {
  const clean = String(tagName || '').trim()
  if (!clean)
    return

  if (form.newTags.includes(clean)) {
    form.newTags = form.newTags.filter(item => item !== clean)
  } else {
    form.newTags = [...form.newTags, clean]
  }
}

/*
 * CHỨC NĂNG: Thêm mã màu hex hợp lệ vào `form.dna.color_mood.palette_hex` (tối đa 6 màu).
 * INPUT: hexCandidate (string tùy chọn).
 * OUTPUT: void.
 */
function addPaletteHex(hexCandidate) {
  const source = typeof hexCandidate === 'string' ? hexCandidate : newHexInput.value
  const raw = String(source || '').trim().toUpperCase()
  const formatted = raw.startsWith('#') ? raw : `#${raw}`

  if (!/^#[0-9A-F]{6}$/.test(formatted))
    return snackbar.warning('Mã màu cần đúng định dạng #RRGGBB (ví dụ: #38BDF8).')

  const current = form.dna.color_mood.palette_hex || []
  if (current.includes(formatted))
    return snackbar.info(`Mã màu ${formatted} đã có trong bảng màu.`)

  if (current.length >= 6)
    return snackbar.warning('Bảng màu DNA hỗ trợ tối đa 6 màu.')

  form.dna.color_mood.palette_hex = [...current, formatted]
  newHexInput.value = ''
}

/*
 * CHỨC NĂNG: Gỡ một mã màu khỏi bảng màu DNA.
 * INPUT: hex (string).
 * OUTPUT: void.
 */
function removePaletteHex(hex) {
  form.dna.color_mood.palette_hex = (form.dna.color_mood.palette_hex || []).filter(item => item !== hex)
}

/*
 * CHỨC NĂNG: Chuẩn hóa dữ liệu form và gửi API lưu hồ sơ Visual Style (POST /styles).
 * INPUT: không.
 * OUTPUT: Promise<void>.
 */
async function handleSaveStyle() {
  if (analyzing.value)
    return snackbar.warning('Hệ thống đang giải mã DNA từ ảnh. Vui lòng đợi hoàn tất trước khi lưu.')

  formErrors.value = {}

  const validation = await formRef.value?.validate()
  if (validation && !validation.valid) {
    const inputEl = nameInputRef.value?.$el?.querySelector('input')

    inputEl?.focus()

    return snackbar.warning('Vui lòng kiểm tra và điền các trường bắt buộc trước khi lưu.')
  }

  if (!form.name.trim())
    return snackbar.warning('Vui lòng nhập tên hồ sơ Visual Style trước khi lưu.')

  if (form.isActive && !hasAnyCoreDna.value) {
    const msg = 'Không thể kích hoạt hồ sơ khi cả 5 phân vùng DNA đều đang trống. Hãy giải mã ảnh, điền ít nhất một thông số DNA hoặc tắt "Kích hoạt sẵn sàng sinh ảnh" để lưu dạng nháp.'

    formErrors.value = { dna_json: [msg] }

    return snackbar.warning(msg)
  }

  // Nếu người dùng đổi Tên rồi bấm Lưu ngay (không blur) và chưa tự sửa ô Slug, đồng bộ lại slug theo tên mới nhất.
  const trimmedName = form.name.trim()
  if (!slugTouched.value && form.slug.trim() && lastAutoSlugSource && trimmedName !== lastAutoSlugSource)
    await runSlugSuggest(trimmedName, { applySlug: true })

  // Chuẩn hóa slug trước khi gửi (chặn slug còn dấu/khoảng trắng).
  let finalSlug = form.slug.trim()
  if (finalSlug && !SLUG_REGEX.test(finalSlug)) {
    await runSlugSuggest(finalSlug, { applySlug: true })
    finalSlug = form.slug.trim()
    if (finalSlug && !SLUG_REGEX.test(finalSlug))
      finalSlug = toSlugFallback(finalSlug)
    form.slug = finalSlug
  }

  const targetStatus = form.isActive
    ? 'active'
    : (analyzeStatus.value === 'analyzed' ? 'analyzed' : 'draft')

  const payload = {
    name: trimmedName,
    slug: finalSlug || undefined,
    description: form.description.trim() || null,
    reference_media_id: form.referenceMediaId ? Number(form.referenceMediaId) : null,
    analysis_task_run_id: completedTaskRunId.value || undefined,
    dna_json: serializeDnaForApi(form.dna),
    negative_prompt: form.negativePrompt.trim() || null,
    status: targetStatus,
    is_enabled: true,
    category_ids: form.categoryIds,
    tag_ids: form.tagIds,
    new_tags: form.newTags,
    shots: enabledShots.value.map((shot, idx) => ({
      code: shot.code,
      name: shot.name,
      description: shot.description || null,
      suggested_aspect_ratio: shot.suggested_aspect_ratio || '16:9',
      prompt_suffix: shot.prompt_suffix?.trim() || null,
      sort_order: shot.sort_order ?? idx * 10,
      is_active: true,
    })),
  }

  try {
    const saved = await store.createStyle(payload)

    justSaved.value = true
    snackbar.success(`Đã lưu hồ sơ "${saved?.name || trimmedName}" thành công.`)
    goBackToList()
  } catch (err) {
    formErrors.value = fieldErrors(err)
    snackbar.error(firstErrorMessage(err) || 'Không thể lưu hồ sơ Visual Style.')
  }
}

/*
 * CHỨC NĂNG: Cảnh báo trình duyệt nếu người dùng đóng/tải lại tab khi còn dữ liệu chưa lưu.
 * INPUT: BeforeUnloadEvent event.
 * OUTPUT: void.
 */
function handleBeforeUnload(event) {
  if (!hasUnsavedChanges.value)
    return

  event.preventDefault()
  event.returnValue = ''
}

onBeforeRouteLeave(() => {
  if (!hasUnsavedChanges.value)
    return true

  // eslint-disable-next-line no-alert
  return window.confirm('Hồ sơ Visual Style này chưa được lưu. Bạn có chắc muốn rời khỏi trang không?')
})

onMounted(() => {
  initOptions()
  window.addEventListener('beforeunload', handleBeforeUnload)
})

onBeforeUnmount(() => {
  stopPolling()
  window.removeEventListener('beforeunload', handleBeforeUnload)
})
</script>

<template>
  <div>
    <!-- Page Header -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium mb-1">
          Tạo Visual Style
        </h4>
        <div class="text-body-1 text-medium-emphasis">
          Giải mã DNA từ ảnh tham chiếu bằng Vision AI hoặc thiết lập thủ công 5 phân vùng thị giác
        </div>
      </div>

      <div class="d-flex gap-4 align-center flex-wrap">
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-arrow-left"
          @click="goBackToList"
        >
          Quay lại danh sách
        </VBtn>
        <VBtn
          color="primary"
          prepend-icon="tabler-device-floppy"
          :loading="store.saving"
          :disabled="analyzing"
          @click="handleSaveStyle"
        >
          Lưu hồ sơ
        </VBtn>
      </div>
    </div>

    <VAlert
      v-if="flatValidationErrors.length"
      type="error"
      variant="tonal"
      closable
      class="mb-6"
      @click:close="formErrors = {}"
    >
      <div class="font-weight-medium mb-1">
        Vui lòng kiểm tra lại dữ liệu trước khi lưu:
      </div>
      <ul class="ps-4 mb-0">
        <li
          v-for="(msg, idx) in flatValidationErrors"
          :key="idx"
        >
          {{ msg }}
        </li>
      </ul>
    </VAlert>

    <VForm
      ref="formRef"
      @submit.prevent="handleSaveStyle"
    >
      <VRow>
        <!-- Cột trái: Thông tin, Nguồn ảnh, 5 Phân vùng DNA & Bộ góc chụp -->
        <VCol
          cols="12"
          lg="8"
        >
          <!-- Card 1: Thông tin hồ sơ -->
          <VCard class="mb-6">
            <VCardItem>
              <VCardTitle class="text-subtitle-1 font-weight-medium">
                Thông tin hồ sơ
              </VCardTitle>
              <VCardSubtitle class="text-body-2">
                Định danh tên, đường dẫn, danh mục/thẻ và mô tả tổng quan phong cách
              </VCardSubtitle>
            </VCardItem>

            <VCardText>
              <VRow>
                <VCol
                  cols="12"
                  md="6"
                >
                  <AppTextField
                    ref="nameInputRef"
                    v-model="form.name"
                    label="Tên hồ sơ Visual Style *"
                    placeholder="Ví dụ: Cinematic Neo-Noir Tech"
                    :rules="[v => !!v?.trim() || 'Tên hồ sơ Visual Style bắt buộc nhập']"
                    :error-messages="formErrors.name"
                    required
                    @blur="onNameBlur"
                  />
                </VCol>

                <VCol
                  cols="12"
                  md="6"
                >
                  <TaxonomyField
                    v-model="form.categoryIds"
                    type="category"
                    scope="visual_style"
                    label="Danh mục"
                  />
                </VCol>

                <VCol cols="12">
                  <SlugField
                    v-model="form.slug"
                    label="Slug định danh"
                    placeholder="cinematic-neo-noir-tech"
                    hint="Bỏ trống để hệ thống tự sinh theo tên; chỉnh trực tiếp sẽ giữ nguyên slug bạn nhập."
                    persistent-hint
                    :suggesting="slugSuggesting"
                    :available="slugAvailable"
                    :taken-by="slugTakenBy"
                    sluggable-type="visual_style"
                    prefix="visual-style/"
                    @update:model-value="onSlugInput"
                    @request-suggest="onSlugBlur"
                  />
                </VCol>

                <VCol cols="12">
                  <TaxonomyField
                    v-model="form.tagIds"
                    type="tag"
                    scope="visual_style"
                    label="Thẻ phân loại (gõ tên mới + Enter để tạo nhanh)"
                    allow-create
                  />

                  <div
                    v-if="form.dna.taxonomy_suggestion?.length"
                    class="mt-3"
                  >
                    <div class="text-caption text-medium-emphasis mb-1">
                      Gợi ý thẻ từ AI Vision (bấm để gắn kèm khi lưu):
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                      <VChip
                        v-for="tag in form.dna.taxonomy_suggestion"
                        :key="tag"
                        size="small"
                        :color="form.newTags.includes(tag) ? 'primary' : 'info'"
                        :variant="form.newTags.includes(tag) ? 'flat' : 'tonal'"
                        class="cursor-pointer"
                        @click="toggleSuggestedTag(tag)"
                      >
                        <VIcon
                          :icon="form.newTags.includes(tag) ? 'tabler-check' : 'tabler-sparkles'"
                          size="14"
                          class="me-1"
                        />
                        {{ tag }}
                      </VChip>
                    </div>
                  </div>
                </VCol>

                <VCol cols="12">
                  <AppTextarea
                    v-model="form.description"
                    label="Mô tả tổng quan phong cách"
                    placeholder="Mô tả ngắn gọn tinh thần hình ảnh, bối cảnh phù hợp..."
                    rows="2"
                  />
                </VCol>
              </VRow>
            </VCardText>
          </VCard>

          <!-- Card 2: Ảnh tham chiếu & chế độ khởi tạo -->
          <VCard class="mb-6">
            <VCardItem>
              <VCardTitle class="text-subtitle-1 font-weight-medium">
                Ảnh tham chiếu &amp; Nguồn DNA
              </VCardTitle>
              <VCardSubtitle class="text-body-2">
                Chọn ảnh từ Thư viện Media hoặc tải lên từ máy để Vision AI giải mã 5 nhóm DNA
              </VCardSubtitle>
            </VCardItem>

            <VCardText>
              <VRow align="start">
                <VCol
                  cols="12"
                  md="5"
                >
                  <MediaSlotField
                    v-model="form.referenceMediaId"
                    v-bind="{ slot: 'visual_style.reference' }"
                    label="Ảnh tham chiếu (chọn từ Thư viện hoặc Tải lên)"
                    :allowed-kinds="['image']"
                    :disabled="analyzing"
                    @select="onReferenceMediaSelected"
                  />
                </VCol>

                <VCol
                  cols="12"
                  md="7"
                >
                  <div class="text-body-2 text-medium-emphasis mb-4">
                    Chọn hoặc tải ảnh lên ở khung bên trái rồi bấm nút bên dưới để Vision AI tự động mổ xẻ 5 phân vùng DNA — hoặc bỏ qua và thiết lập thủ công ngay ở mục bên dưới.
                  </div>

                  <div class="d-flex flex-wrap gap-3 mb-4">
                    <VBtn
                      color="primary"
                      prepend-icon="tabler-sparkles"
                      :loading="analyzing"
                      :disabled="!form.referenceMediaId"
                      @click="startVisionAnalyze"
                    >
                      {{ analyzeStatus === 'analyzed' ? 'Giải mã lại ảnh này' : 'Giải mã DNA từ ảnh này' }}
                    </VBtn>
                  </div>

                  <!-- Trạng thái giải mã AI Vision -->
                  <VAlert
                    v-if="analyzing"
                    type="info"
                    variant="tonal"
                    class="mb-4"
                  >
                    <div class="d-flex align-center gap-3">
                      <VProgressCircular
                        indeterminate
                        size="20"
                        width="2"
                        color="info"
                      />
                      <div>
                        <div class="font-weight-medium">
                          Đang giải mã DNA ảnh trên hàng đợi nền…
                        </div>
                        <div class="text-caption">
                          Kết quả sẽ tự động đổ vào 5 phân vùng DNA bên dưới. Hồ sơ chỉ được lưu khi bạn bấm <strong>Lưu hồ sơ</strong>.
                        </div>
                      </div>
                    </div>
                  </VAlert>

                  <VAlert
                    v-else-if="analyzeStatus === 'analyzed'"
                    type="success"
                    variant="tonal"
                    class="mb-4"
                  >
                    <div class="font-weight-medium">
                      Đã giải mã xong DNA từ ảnh tham chiếu
                    </div>
                    <div class="text-caption">
                      Độ tin cậy: <strong>{{ confidenceToPercent(form.dna.confidence) }}%</strong>
                      <span v-if="analysisMeta?.model"> • Model: {{ analysisMeta.model }}</span>
                      — hãy rà soát 5 phân vùng bên dưới rồi bấm <strong>Lưu hồ sơ</strong> để lưu vào hệ thống.
                    </div>
                  </VAlert>

                  <VAlert
                    v-else-if="analyzeStatus === 'failed' && analyzeError"
                    type="error"
                    variant="tonal"
                    class="mb-4"
                  >
                    {{ analyzeError }}
                  </VAlert>
                </VCol>
              </VRow>
            </VCardText>
          </VCard>

          <!-- Card 3: 5 Phân vùng DNA thị giác + Quy tắc chủ thể -->
          <VCard class="mb-6">
            <VCardItem>
              <VCardTitle class="text-subtitle-1 font-weight-medium">
                Cấu hình 5 Phân vùng DNA thị giác
              </VCardTitle>
              <VCardSubtitle class="text-body-2">
                Thiết lập chi tiết 5 phân vùng thị giác và quy tắc chủ thể dùng để sinh ảnh
              </VCardSubtitle>
            </VCardItem>

            <VCardText>
              <VTabs
                v-model="dnaSectionTab"
                show-arrows
              >
                <VTab value="composition">
                  1. {{ sectionLabel('composition', 'Bố cục mặc định') }}
                </VTab>
                <VTab value="camera">
                  2. {{ sectionLabel('camera', 'Ống kính & Chất ảnh') }}
                </VTab>
                <VTab value="lighting">
                  3. {{ sectionLabel('lighting', 'Ánh sáng') }}
                </VTab>
                <VTab value="environment">
                  4. {{ sectionLabel('environment', 'Bối cảnh') }}
                </VTab>
                <VTab value="color_mood">
                  5. {{ sectionLabel('color_mood', 'Màu sắc') }}
                </VTab>
                <VTab value="rules">
                  6. Quy tắc chủ thể
                </VTab>
              </VTabs>

              <VDivider class="my-4" />

              <VWindow v-model="dnaSectionTab">
                <!-- 1. Composition -->
                <VWindowItem value="composition">
                  <VRow>
                    <VCol
                      cols="12"
                      md="6"
                    >
                      <AppSelect
                        v-model="form.dna.composition.framing_rule"
                        :label="fieldLabel('composition', 'framing_rule', 'Quy tắc khung hình')"
                        :items="compositionFramingOptions"
                        clearable
                        placeholder="Chọn quy tắc khung hình"
                      />
                    </VCol>
                    <VCol
                      cols="12"
                      md="6"
                    >
                      <AppSelect
                        v-model="form.dna.composition.depth_of_field"
                        :label="fieldLabel('composition', 'depth_of_field', 'Độ sâu trường ảnh')"
                        :items="compositionDofOptions"
                        clearable
                        placeholder="Chọn độ sâu trường ảnh"
                      />
                    </VCol>
                    <VCol
                      cols="12"
                      md="6"
                    >
                      <AppSelect
                        v-model="form.dna.composition.camera_angle"
                        :label="fieldLabel('composition', 'camera_angle', 'Góc máy mặc định')"
                        :items="compositionAngleOptions"
                        clearable
                        placeholder="Chọn góc máy mặc định"
                      />
                    </VCol>
                    <VCol
                      cols="12"
                      md="6"
                    >
                      <AppSelect
                        v-model="form.dna.composition.negative_space"
                        :label="fieldLabel('composition', 'negative_space', 'Khoảng trống bố cục')"
                        :items="compositionNegativeSpaceOptions"
                        clearable
                        placeholder="Chọn khoảng trống bố cục"
                      />
                    </VCol>
                  </VRow>

                  <div class="text-caption text-medium-emphasis mt-3">
                    Các thông số bố cục này là mặc định của DNA — có thể bỏ trống để đổi tự do hoặc ghi đè khi tạo ảnh mới.
                  </div>
                </VWindowItem>

                <!-- 2. Camera -->
                <VWindowItem value="camera">
                  <VRow>
                    <VCol
                      cols="12"
                      md="4"
                    >
                      <AppSelect
                        v-model="form.dna.camera.shot_medium"
                        :label="fieldLabel('camera', 'shot_medium', 'Chất liệu ảnh')"
                        :items="cameraMediumOptions"
                        clearable
                        placeholder="Ảnh thật / Phim analog / Tạp chí"
                      />
                    </VCol>
                    <VCol
                      cols="12"
                      md="4"
                    >
                      <AppSelect
                        v-model="form.dna.camera.lens_type"
                        :label="fieldLabel('camera', 'lens_type', 'Ống kính / Tiêu cự')"
                        :items="cameraLensOptions"
                        clearable
                        placeholder="Chọn ống kính"
                      />
                    </VCol>
                    <VCol
                      cols="12"
                      md="4"
                    >
                      <AppSelect
                        v-model="form.dna.camera.perspective"
                        :label="fieldLabel('camera', 'perspective', 'Khoảng cách chụp mặc định')"
                        :items="cameraPerspectiveOptions"
                        clearable
                        placeholder="Chọn khoảng cách chụp"
                      />
                    </VCol>
                  </VRow>

                  <div class="text-caption text-medium-emphasis mt-3">
                    Ống kính và khoảng cách chụp là mặc định của DNA — có thể bỏ trống hoặc chọn ghi đè khi tạo ảnh mới.
                  </div>
                </VWindowItem>

                <!-- 3. Lighting -->
                <VWindowItem value="lighting">
                  <VRow>
                    <VCol
                      cols="12"
                      md="4"
                    >
                      <AppSelect
                        v-model="form.dna.lighting.tone"
                        :label="fieldLabel('lighting', 'tone', 'Tông ánh sáng')"
                        :items="lightingToneOptions"
                        clearable
                        placeholder="Chọn tông ánh sáng"
                      />
                    </VCol>
                    <VCol
                      cols="12"
                      md="4"
                    >
                      <AppSelect
                        v-model="form.dna.lighting.key_light"
                        :label="fieldLabel('lighting', 'key_light', 'Nguồn sáng chính')"
                        :items="lightingKeyLightOptions"
                        clearable
                        placeholder="Chọn nguồn sáng"
                      />
                    </VCol>
                    <VCol
                      cols="12"
                      md="4"
                    >
                      <AppSelect
                        v-model="form.dna.lighting.shadow_style"
                        :label="fieldLabel('lighting', 'shadow_style', 'Kiểu bóng đổ')"
                        :items="lightingShadowStyleOptions"
                        clearable
                        placeholder="Chọn kiểu bóng đổ"
                      />
                    </VCol>
                  </VRow>
                </VWindowItem>

                <!-- 4. Environment -->
                <VWindowItem value="environment">
                  <VRow>
                    <VCol
                      cols="12"
                      md="6"
                    >
                      <AppSelect
                        v-model="form.dna.environment.setting"
                        :label="fieldLabel('environment', 'setting', 'Môi trường bối cảnh')"
                        :items="environmentSettingOptions"
                        clearable
                        placeholder="Chọn môi trường"
                      />
                    </VCol>
                    <VCol
                      cols="12"
                      md="6"
                    >
                      <AppSelect
                        v-model="form.dna.environment.atmosphere"
                        :label="fieldLabel('environment', 'atmosphere', 'Bầu không khí')"
                        :items="environmentAtmosphereOptions"
                        clearable
                        placeholder="Chọn không khí"
                      />
                    </VCol>
                    <VCol cols="12">
                      <AppTextarea
                        v-model="form.dna.environment.backdrop"
                        :label="fieldLabel('environment', 'backdrop', 'Mô tả hậu cảnh')"
                        placeholder="Ví dụ: Nền studio xám đậm bề mặt lì, có ánh phản chiếu xanh dịu phía sau..."
                        rows="2"
                      />
                    </VCol>
                  </VRow>
                </VWindowItem>

                <!-- 5. Color & Mood -->
                <VWindowItem value="color_mood">
                  <VRow>
                    <VCol
                      cols="12"
                      md="4"
                    >
                      <AppSelect
                        v-model="form.dna.color_mood.temperature"
                        :label="fieldLabel('color_mood', 'temperature', 'Nhiệt độ màu')"
                        :items="colorTemperatureOptions"
                        clearable
                        placeholder="Chọn nhiệt độ"
                      />
                    </VCol>
                    <VCol
                      cols="12"
                      md="4"
                    >
                      <AppSelect
                        v-model="form.dna.color_mood.contrast"
                        :label="fieldLabel('color_mood', 'contrast', 'Độ tương phản')"
                        :items="colorContrastOptions"
                        clearable
                        placeholder="Chọn tương phản"
                      />
                    </VCol>
                    <VCol
                      cols="12"
                      md="4"
                    >
                      <AppSelect
                        v-model="form.dna.color_mood.grade"
                        :label="fieldLabel('color_mood', 'grade', 'Grade màu')"
                        :items="colorGradeOptions"
                        clearable
                        placeholder="Chọn color grade"
                      />
                    </VCol>

                    <VCol cols="12">
                      <div class="d-flex align-end gap-3 mb-3">
                        <AppTextField
                          v-model="newHexInput"
                          :label="`Thêm mã màu ${fieldLabel('color_mood', 'palette_hex', 'Bảng màu')} (#RRGGBB)`"
                          placeholder="#38BDF8"
                          class="flex-grow-1"
                          @keyup.enter="addPaletteHex"
                        />
                        <VBtn
                          variant="tonal"
                          color="primary"
                          prepend-icon="tabler-plus"
                          @click="addPaletteHex"
                        >
                          Thêm
                        </VBtn>
                      </div>

                      <div class="text-caption text-medium-emphasis mb-2">
                        Bảng màu hiện tại ({{ form.dna.color_mood.palette_hex.length }}/6 — bấm × để gỡ):
                      </div>
                      <div class="d-flex flex-wrap gap-2 mb-3">
                        <VChip
                          v-for="hex in form.dna.color_mood.palette_hex"
                          :key="hex"
                          size="small"
                          variant="tonal"
                          color="secondary"
                          closable
                          @click:close="removePaletteHex(hex)"
                        >
                          <span
                            class="hex-dot me-2"
                            :style="{ backgroundColor: hex }"
                          />
                          {{ hex }}
                        </VChip>
                        <span
                          v-if="!form.dna.color_mood.palette_hex.length"
                          class="text-caption text-disabled"
                        >
                          Chưa chọn mã màu nào
                        </span>
                      </div>

                      <div class="text-caption text-medium-emphasis mb-2">
                        Gợi ý mã màu nhanh:
                      </div>
                      <div class="d-flex flex-wrap gap-2">
                        <VChip
                          v-for="hex in COLOR_HEX_SUGGESTIONS"
                          :key="hex"
                          size="x-small"
                          variant="tonal"
                          color="primary"
                          class="cursor-pointer"
                          @click="addPaletteHex(hex)"
                        >
                          <span
                            class="hex-dot me-1"
                            :style="{ backgroundColor: hex }"
                          />
                          + {{ hex }}
                        </VChip>
                      </div>
                    </VCol>
                  </VRow>
                </VWindowItem>

                <!-- 6. Subject rules & Style constraints -->
                <VWindowItem value="rules">
                  <VRow>
                    <VCol
                      cols="12"
                      md="6"
                    >
                      <AppCombobox
                        v-model="form.dna.subject_rules.preserve"
                        label="Yếu tố cần bảo toàn"
                        :items="preserveSuggestions"
                        multiple
                        chips
                        closable-chips
                        placeholder="Chọn hoặc gõ tiếng Việt rồi Enter"
                      />
                    </VCol>
                    <VCol
                      cols="12"
                      md="6"
                    >
                      <AppCombobox
                        v-model="form.dna.subject_rules.forbidden"
                        label="Yếu tố cấm xuất hiện"
                        :items="forbiddenSuggestions"
                        multiple
                        chips
                        closable-chips
                        placeholder="Chọn hoặc gõ tiếng Việt rồi Enter"
                      />
                    </VCol>
                    <VCol cols="12">
                      <AppTextarea
                        v-model="form.dna.style_constraints"
                        label="Ràng buộc chất ảnh tổng thể"
                        placeholder="Mô tả 2–3 câu tiếng Việt về chất liệu bề mặt, cách xử lý sáng tối, độ chi tiết và sắc thái tổng thể cần giữ nhất quán..."
                        rows="2"
                      />
                    </VCol>
                  </VRow>
                </VWindowItem>
              </VWindow>
            </VCardText>
          </VCard>

          <!-- Card 4: Định dạng theo kênh (Shot Presets từ Backend presets.json) -->
          <VCard>
            <VCardItem>
              <VCardTitle class="text-subtitle-1 font-weight-medium">
                Định dạng theo kênh (Shot Presets)
              </VCardTitle>
              <VCardSubtitle class="text-body-2">
                Thiết lập sẵn tỷ lệ khung hình và hậu tố prompt cho từng vị trí đăng (Hero, Thumbnail, Social Feed, Story, B-Roll) — có thể bổ sung thêm sau
              </VCardSubtitle>
            </VCardItem>

            <VCardText>
              <VRow>
                <VCol
                  v-for="shot in form.shotPresets"
                  :key="shot.code"
                  cols="12"
                  md="6"
                >
                  <div class="border rounded pa-3 d-flex flex-column gap-3 h-100">
                    <div class="d-flex align-start justify-space-between gap-3">
                      <div>
                        <div class="d-flex align-center gap-2 mb-1 flex-wrap">
                          <span class="text-body-2 font-weight-medium">
                            {{ shot.name }}
                          </span>
                          <VChip
                            size="x-small"
                            variant="tonal"
                            color="secondary"
                          >
                            {{ shot.code }}
                          </VChip>
                        </div>
                        <div class="text-caption text-medium-emphasis">
                          {{ shot.description }}
                        </div>
                      </div>

                      <VSwitch
                        v-model="shot.enabled"
                        color="primary"
                        inset
                        hide-details
                      />
                    </div>

                    <VRow
                      v-if="shot.enabled"
                      dense
                    >
                      <VCol cols="5">
                        <AppSelect
                          v-model="shot.suggested_aspect_ratio"
                          label="Tỷ lệ"
                          :items="aspectRatioOptions"
                          density="compact"
                        />
                      </VCol>
                      <VCol cols="7">
                        <AppTextField
                          v-model="shot.prompt_suffix"
                          label="Prompt bổ sung cho định dạng (tùy chọn)"
                          placeholder="Ví dụ: tương phản cao, lấy nét sắc nét..."
                          density="compact"
                        />
                      </VCol>
                    </VRow>
                  </div>
                </VCol>
              </VRow>
            </VCardText>
          </VCard>
        </VCol>

        <!-- Cột phải: Thẻ xem trước trực tiếp & Xuất bản -->
        <VCol
          cols="12"
          lg="4"
        >
          <div class="text-subtitle-1 font-weight-medium mb-3">
            Xem trước thẻ hiển thị
          </div>

          <VisualDnaCard
            :style-item="previewCardItem"
            preview-only
          />

          <VCard class="mt-6">
            <VCardItem>
              <VCardTitle class="text-subtitle-1 font-weight-medium">
                Prompt 7 lớp &amp; Xuất bản
              </VCardTitle>
            </VCardItem>

            <VCardText>
              <div class="border rounded pa-3 mb-4">
                <div class="text-caption text-medium-emphasis mb-1">
                  Preview chuỗi Prompt 7 lớp:
                </div>
                <div class="text-body-2">
                  {{ compiledPromptPreview }}
                </div>
              </div>

              <AppTextarea
                v-model="form.negativePrompt"
                label="Negative Prompt mặc định"
                placeholder="Ví dụ: không watermark, không mờ nhòe, không biến dạng bàn tay, không dính chữ rác..."
                rows="3"
                class="mb-4"
              />

              <VSwitch
                v-model="form.isActive"
                color="primary"
                label="Kích hoạt sẵn sàng sinh ảnh (Active)"
                :class="form.isActive && !hasAnyCoreDna ? 'mb-1' : 'mb-4'"
              />
              <div
                v-if="form.isActive && !hasAnyCoreDna"
                class="text-caption text-warning mb-4"
              >
                Cần giải mã ảnh hoặc điền ít nhất một thông số trong 5 phân vùng DNA để kích hoạt. Tắt công tắc này nếu bạn muốn lưu dạng nháp.
              </div>

              <VBtn
                color="primary"
                block
                prepend-icon="tabler-device-floppy"
                :loading="store.saving"
                :disabled="analyzing"
                @click="handleSaveStyle"
              >
                Lưu hồ sơ Visual Style
              </VBtn>
            </VCardText>
          </VCard>
        </VCol>
      </VRow>
    </VForm>
  </div>
</template>

<style scoped>
.hex-dot {
  display: inline-block;
  inline-size: 12px;
  block-size: 12px;
  border-radius: 50%;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}
</style>
