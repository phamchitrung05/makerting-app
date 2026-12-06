<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện chỉnh sửa hồ sơ Visual Style nối API thật.
  =====================================================================

  Cung cấp biểu mẫu chuẩn Vuexy (2 cột 8/4) riêng cho luồng Chỉnh sửa
  `/admin/visual-style/visual-styles/edit/:id`:
  - Nạp đồng thời cấu hình 5 phân vùng DNA (`GET /styles/options`) và chi tiết
    hồ sơ hiện hành (`GET /styles/:id`), kèm skeleton loading và thông báo
    lỗi rõ ràng nếu bản ghi không tồn tại.
  - Khóa `slugTouched` theo slug hiện có và gửi kèm `sluggable_id` khi kiểm
    tra slug để không báo trùng với chính bản ghi đang sửa.
  - Hỗ trợ đổi ảnh tham chiếu, giải mã lại DNA bằng Vision AI (stateless —
    chỉ ghi DB khi bấm "Cập nhật hồ sơ"), hoặc tự tiếp tục poll nếu hồ sơ
    vốn đang có `active_task_run_id` chạy nền.
  - Theo dõi thay đổi (`isDirty`) theo snapshot dữ liệu gốc để chỉ cảnh báo
    rời trang khi người dùng thực sự đã chỉnh sửa.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route param `id` (`/admin/visual-style/visual-styles/edit/:id`).
  - OUTPUT: Cập nhật bản ghi `VisualStyle` qua `PUT /styles/:id` và quay về danh sách.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { onBeforeRouteLeave, useRoute, useRouter } from 'vue-router'
import SlugField from '@modules/Core/resources/js/components/SlugField.vue'
import { slugApi } from '@modules/Core/resources/js/services/slugApi'
import MediaSlotField from '@modules/Media/resources/js/components/MediaSlotField.vue'
import { useTaskCenterStore } from '@modules/TaskCenter/resources/js/stores/taskCenter'
import TaxonomyField from '@modules/Taxonomy/resources/js/components/TaxonomyField.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { fieldErrors, firstErrorMessage } from '@/utils/api'
import VisualDnaCard from '../components/VisualDnaCard.vue'
import VisualStyleDnaTabsCard from '../components/VisualStyleDnaTabsCard.vue'
import { useVisualStyleStore } from '../stores/visualStyle'
import {
  buildClientPromptPreview,
  confidenceToPercent,
  createEmptyDna,
  dnaValueLabel,
  hasCoreDnaValues,
  hydrateDnaFromApi,
  serializeDnaForApi,
  toSlugFallback,
} from '../utils/visualDna'

const route = useRoute()
const router = useRouter()
const snackbar = useSnackbar()
const store = useVisualStyleStore()
const taskCenterStore = useTaskCenterStore()

const SLUG_REGEX = /^[a-z0-9]+(?:-[a-z0-9]+)*$/
const POLL_INTERVAL_MS = 2000
const POLL_MAX_ATTEMPTS = 90 // ~3 phút

const DEFAULT_PRESERVE_SUGGESTIONS = ['Giữ rõ logo', 'Giữ nét khuôn mặt', 'Giữ đúng dáng sản phẩm', 'Chữ sắc nét', 'Màu sắc thương hiệu', 'Chất liệu bề mặt']
const DEFAULT_FORBIDDEN_SUGGESTIONS = ['Không watermark', 'Không biến dạng bàn tay', 'Không thừa ngón tay', 'Không chữ lỗi hoặc mờ', 'Không nền rối', 'Không da nhựa giả tạo']

const styleId = computed(() => {
  const raw = route.params.id

  return raw && /^\d+$/.test(String(raw)) ? Number(raw) : null
})

const formRef = ref(null)
const nameInputRef = ref(null)
const loadingRecord = ref(true)
const loadError = ref('')
const justSaved = ref(false)
const hydratingRecord = ref(false)
const initialSnapshot = ref('')

// Metadata bản ghi gốc đọc từ server
const originalStatus = ref('draft')
const versionNumber = ref(1)
const shotsCount = ref(0)
const aspectRatios = ref([])

// Trạng thái Slug
const slugTouched = ref(false)
const slugSuggesting = ref(false)
const slugAvailable = ref(null)
const slugTakenBy = ref(null)
let slugRequestSeq = 0
let lastAutoSlugSource = ''

// Trạng thái giải mã AI Vision + polling có AbortController
const hasNewAnalysis = ref(false)
const analyzing = ref(false)
const analyzeStatus = ref('') // '' | 'analyzing' | 'analyzed' | 'failed'
const analyzeError = ref('')
const analysisMeta = ref(null)
const referencePreviewUrl = ref('')
const formErrors = ref({})

let pollController = null
let pollTimer = null
let loadController = null

const form = reactive({
  name: '',
  slug: '',
  description: '',
  referenceMediaId: null,
  categoryIds: [],
  newCategories: [],
  tagIds: [],
  newTags: [],
  negativePrompt: '',
  isActive: false,
  dna: createEmptyDna(),
})

const dnaFields = computed(() => store.options?.dna_fields || {})
const preserveSuggestions = computed(() => store.options?.subject_rule_suggestions?.preserve || DEFAULT_PRESERVE_SUGGESTIONS)
const forbiddenSuggestions = computed(() => store.options?.subject_rule_suggestions?.forbidden || DEFAULT_FORBIDDEN_SUGGESTIONS)

const hasAnyCoreDna = computed(() => hasCoreDnaValues(form.dna))

/*
 * CHỨC NĂNG: Chụp snapshot dữ liệu form để phát hiện thay đổi chưa lưu chính xác.
 * INPUT: không.
 * OUTPUT: string JSON chuẩn hóa.
 */
function buildFormSnapshot() {
  return JSON.stringify({
    name: form.name.trim(),
    slug: form.slug.trim(),
    description: form.description.trim(),
    referenceMediaId: form.referenceMediaId ? Number(form.referenceMediaId) : null,
    categoryIds: [...form.categoryIds].map(Number).sort((a, b) => a - b),
    newCategories: [...form.newCategories],
    tagIds: [...form.tagIds].map(Number).sort((a, b) => a - b),
    newTags: [...form.newTags],
    negativePrompt: form.negativePrompt.trim(),
    isActive: Boolean(form.isActive),
    dna: serializeDnaForApi(form.dna),
  })
}

const hasUnsavedChanges = computed(() => {
  if (justSaved.value || loadingRecord.value || loadError.value || !initialSnapshot.value)
    return false

  return buildFormSnapshot() !== initialSnapshot.value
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
  if (originalStatus.value === 'archived')
    return 'archived'

  return (analyzeStatus.value === 'analyzed' || hasAnyCoreDna.value) ? 'analyzed' : 'draft'
})

const previewCardItem = computed(() => ({
  id: styleId.value || 0,
  name: form.name.trim() || 'Hồ sơ Visual Style',
  description: form.description.trim() || 'Chưa nhập mô tả tổng quan phong cách.',
  thumbnailUrl: referencePreviewUrl.value,
  version: versionNumber.value,
  status: previewStatus.value,
  confidence: confidenceToPercent(form.dna.confidence),
  shotsCount: shotsCount.value,
  aspectRatios: aspectRatios.value,
  taxonomyTags: [...form.newCategories, ...form.newTags].slice(0, 2),
  accentColor: previewStatus.value === 'failed' ? 'error' : 'primary',
  icon: 'tabler-photo-spark',
  updatedAt: `v${versionNumber.value}`,
  dna: {
    lighting: {
      toneLabel: dnaValueLabel('lighting', 'tone', form.dna.lighting?.tone, dnaFields.value),
    },
    camera: {
      lensLabel: dnaValueLabel('camera', 'lens_type', form.dna.camera?.lens_type, dnaFields.value),
    },
    colorMood: {
      paletteHex: form.dna.color_mood?.palette_hex || [],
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
  hasNewAnalysis.value = false
  analyzeStatus.value = ''
  analyzeError.value = ''
  analysisMeta.value = null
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
  if (hydratingRecord.value)
    return

  if (!newId) {
    referencePreviewUrl.value = ''
    resetAnalysisState()

    return
  }

  if (oldId && Number(newId) !== Number(oldId))
    resetAnalysisState()
})

/*
 * CHỨC NĂNG: Nạp hồ sơ Visual Style cần chỉnh sửa từ API và đổ vào form.
 * INPUT: id (number).
 * OUTPUT: Promise<void>.
 */
async function loadRecord(id) {
  if (!id) {
    loadingRecord.value = false
    loadError.value = 'Mã hồ sơ Visual Style không hợp lệ.'

    return
  }

  if (loadController)
    loadController.abort()
  loadController = new AbortController()

  stopPolling()
  loadingRecord.value = true
  loadError.value = ''
  formErrors.value = {}
  justSaved.value = false

  try {
    const record = await store.fetchStyle(id, { signal: loadController.signal })
    if (!record)
      throw new Error('Không tìm thấy hồ sơ Visual Style.')

    hydratingRecord.value = true

    form.name = record.name || ''
    form.slug = record.slug || ''
    form.description = record.description || ''
    form.referenceMediaId = record.reference_media_id ? Number(record.reference_media_id) : null
    form.categoryIds = Array.isArray(record.categories) ? record.categories.map(c => Number(c.id)) : []
    form.newCategories = []
    form.tagIds = Array.isArray(record.tags) ? record.tags.map(t => Number(t.id)) : []
    form.newTags = []
    form.negativePrompt = record.negative_prompt || ''
    form.isActive = record.status === 'active'
    form.dna = hydrateDnaFromApi(record.dna_json)

    referencePreviewUrl.value = record.reference_media?.conversions?.featured
      || record.reference_media?.url
      || record.reference_media?.thumb_url
      || ''

    originalStatus.value = record.status || 'draft'
    versionNumber.value = Number(record.version || 1)

    const shots = Array.isArray(record.shots) ? record.shots : []

    shotsCount.value = shots.length
    aspectRatios.value = Array.from(new Set(shots.map(s => s.suggested_aspect_ratio).filter(Boolean)))

    slugTouched.value = Boolean(form.slug.trim())
    lastAutoSlugSource = form.name.trim()
    slugAvailable.value = null
    slugTakenBy.value = null

    hasNewAnalysis.value = false
    analysisMeta.value = record.analysis_meta_json || null

    const activeTaskRunId = record.analysis_meta_json?.active_task_run_id

    if (record.status === 'analyzing' && activeTaskRunId) {
      analyzing.value = true
      analyzeStatus.value = 'analyzing'
      analyzeError.value = ''
      pollController = new AbortController()
      pollTimer = setTimeout(() => {
        pollAnalyzeStatus(String(activeTaskRunId), 0)
      }, POLL_INTERVAL_MS)
    } else if (record.status === 'failed') {
      analyzing.value = false
      analyzeStatus.value = 'failed'
      analyzeError.value = record.analysis_meta_json?.last_error || 'Lần giải mã DNA gần nhất đã thất bại.'
    } else if (record.analyzed_at || (record.analysis_meta_json && hasCoreDnaValues(record.dna_json))) {
      analyzing.value = false
      analyzeStatus.value = 'analyzed'
      analyzeError.value = ''
    } else {
      analyzing.value = false
      analyzeStatus.value = ''
      analyzeError.value = ''
    }

    await nextTick()
    initialSnapshot.value = buildFormSnapshot()
    hydratingRecord.value = false
  } catch (err) {
    hydratingRecord.value = false
    if (err?.name === 'AbortError')
      return

    loadError.value = firstErrorMessage(err) || 'Không thể tải thông tin hồ sơ Visual Style.'
  } finally {
    loadingRecord.value = false
  }
}

/*
 * CHỨC NĂNG: Xin slug khả dụng từ Core slugApi (loại trừ chính styleId đang sửa).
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
      sluggable_id: styleId.value,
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
 * CHỨC NĂNG: Gợi ý slug tự động khi rời ô Tên (chỉ ghi đè nếu slug chưa được khóa).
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
 * CHỨC NĂNG: Đổ kết quả giải mã DNA từ SystemTaskRun vào form.
 * INPUT: analysis (Object { dna_json, analysis_meta_json }).
 * OUTPUT: void.
 */
function applyAnalysisResult(analysis) {
  if (!analysis)
    return

  if (analysis.dna_json) {
    form.dna = hydrateDnaFromApi(analysis.dna_json)

    const summary = typeof analysis.dna_json.style_summary === 'string'
      ? analysis.dna_json.style_summary.trim()
      : ''

    if (!form.description.trim() && summary)
      form.description = summary
  }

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
      hasNewAnalysis.value = true
      analyzeStatus.value = 'analyzed'
      analyzeError.value = ''
      applyAnalysisResult(res)
      stopPolling()
      snackbar.success('Giải mã lại DNA hoàn tất! Hãy rà soát thông số và bấm Cập nhật hồ sơ.')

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
 * CHỨC NĂNG: Gọi POST /styles/analyze (stateless) để giải mã lại ảnh tham chiếu trên form Edit.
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

    taskCenterStore.startPolling(4000, false)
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
 * CHỨC NĂNG: Bật/tắt 1 mục taxonomy gợi ý từ AI (`newCategories` hoặc `newTags`).
 * INPUT: bucketKey ('newCategories' | 'newTags'), itemName (string).
 * OUTPUT: void.
 */
function toggleSuggestedTaxonomy(bucketKey, itemName) {
  const clean = String(itemName || '').trim()
  if (!clean)
    return

  const current = Array.isArray(form[bucketKey]) ? form[bucketKey] : []

  form[bucketKey] = current.includes(clean)
    ? current.filter(item => item !== clean)
    : [...current, clean]
}

/*
 * CHỨC NĂNG: Chuẩn hóa dữ liệu form và gửi API cập nhật Visual Style (PUT /styles/:id).
 * INPUT: không.
 * OUTPUT: Promise<void>.
 */
async function handleUpdateStyle() {
  if (!styleId.value)
    return

  if (analyzing.value)
    return snackbar.warning('Hệ thống đang giải mã DNA từ ảnh. Vui lòng đợi hoàn tất trước khi cập nhật.')

  formErrors.value = {}

  const validation = await formRef.value?.validate()
  if (validation && !validation.valid) {
    const inputEl = nameInputRef.value?.$el?.querySelector('input')

    inputEl?.focus()

    return snackbar.warning('Vui lòng kiểm tra và điền các trường bắt buộc trước khi cập nhật.')
  }

  if (!form.name.trim())
    return snackbar.warning('Vui lòng nhập tên hồ sơ Visual Style trước khi cập nhật.')

  if (form.isActive && !hasAnyCoreDna.value) {
    const msg = 'Không thể kích hoạt hồ sơ khi cả 5 phân vùng DNA đều đang trống. Hãy giải mã ảnh, điền ít nhất một thông số DNA hoặc tắt "Kích hoạt sẵn sàng sinh ảnh" để lưu dạng nháp.'

    formErrors.value = { dna_json: [msg] }

    return snackbar.warning(msg)
  }

  const trimmedName = form.name.trim()
  if (!slugTouched.value && form.slug.trim() && lastAutoSlugSource && trimmedName !== lastAutoSlugSource)
    await runSlugSuggest(trimmedName, { applySlug: true })

  let finalSlug = form.slug.trim()
  if (finalSlug && !SLUG_REGEX.test(finalSlug)) {
    await runSlugSuggest(finalSlug, { applySlug: true })
    finalSlug = form.slug.trim()
    if (finalSlug && !SLUG_REGEX.test(finalSlug))
      finalSlug = toSlugFallback(finalSlug)
    form.slug = finalSlug
  }

  let targetStatus = 'draft'
  if (form.isActive)
    targetStatus = 'active'
  else if (hasNewAnalysis.value)
    targetStatus = 'analyzed'
  else if (originalStatus.value === 'archived')
    targetStatus = 'archived'
  else if (originalStatus.value === 'analyzed' || originalStatus.value === 'active')
    targetStatus = hasAnyCoreDna.value ? 'analyzed' : 'draft'

  const payload = {
    name: trimmedName,
    slug: finalSlug || undefined,
    description: form.description.trim() || null,
    reference_media_id: form.referenceMediaId ? Number(form.referenceMediaId) : null,
    dna_json: serializeDnaForApi(form.dna),
    negative_prompt: form.negativePrompt.trim() || null,
    status: targetStatus,
    is_enabled: true,
    category_ids: form.categoryIds,
    new_categories: form.newCategories,
    tag_ids: form.tagIds,
    new_tags: form.newTags,
  }

  try {
    const updated = await store.updateStyle(styleId.value, payload)

    justSaved.value = true
    snackbar.success(`Đã cập nhật hồ sơ "${updated?.name || trimmedName}" (v${updated?.version || versionNumber.value + 1}).`)
    goBackToList()
  } catch (err) {
    formErrors.value = fieldErrors(err)
    snackbar.error(firstErrorMessage(err) || 'Không thể cập nhật hồ sơ Visual Style.')
  }
}

/*
 * CHỨC NĂNG: Cảnh báo trình duyệt nếu người dùng đóng/tải lại tab khi còn thay đổi chưa lưu.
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
  return window.confirm('Các thay đổi trên hồ sơ Visual Style chưa được lưu. Bạn có chắc muốn rời khỏi trang không?')
})

watch(styleId, (nextId, prevId) => {
  if (nextId && nextId !== prevId)
    loadRecord(nextId)
})

onMounted(async () => {
  window.addEventListener('beforeunload', handleBeforeUnload)
  await Promise.allSettled([
    store.fetchOptions().catch(() => null),
    loadRecord(styleId.value),
  ])
})

onBeforeUnmount(() => {
  stopPolling()
  if (loadController)
    loadController.abort()
  window.removeEventListener('beforeunload', handleBeforeUnload)
})
</script>

<template>
  <div>
    <!-- Page Header -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <div class="d-flex align-center gap-3 mb-1">
          <h4 class="text-h4 font-weight-medium">
            Chỉnh sửa Visual Style
          </h4>
          <VChip
            v-if="!loadingRecord && !loadError"
            size="small"
            color="primary"
            variant="tonal"
          >
            v{{ versionNumber }}
          </VChip>
          <VChip
            v-if="!loadingRecord && !loadError && originalStatus === 'archived'"
            size="small"
            color="secondary"
            variant="tonal"
          >
            Đang lưu trữ
          </VChip>
        </div>
        <div class="text-body-1 text-medium-emphasis">
          Tinh chỉnh thông tin, ảnh tham chiếu hoặc 5 phân vùng DNA thị giác của hồ sơ hiện hành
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
          v-if="!loadError"
          color="primary"
          prepend-icon="tabler-device-floppy"
          :loading="store.saving"
          :disabled="loadingRecord || analyzing"
          @click="handleUpdateStyle"
        >
          Cập nhật hồ sơ
        </VBtn>
      </div>
    </div>

    <!-- Skeleton Loading -->
    <VRow v-if="loadingRecord">
      <VCol
        cols="12"
        lg="8"
      >
        <VCard class="mb-6">
          <VSkeletonLoader type="heading, paragraph, paragraph" />
        </VCard>
        <VCard class="mb-6">
          <VSkeletonLoader type="image, article" />
        </VCard>
        <VCard>
          <VSkeletonLoader type="article, article" />
        </VCard>
      </VCol>
      <VCol
        cols="12"
        lg="4"
      >
        <VCard>
          <VSkeletonLoader type="image, article" />
        </VCard>
      </VCol>
    </VRow>

    <!-- Lỗi nạp bản ghi -->
    <VAlert
      v-else-if="loadError"
      type="error"
      variant="tonal"
      class="mb-6"
    >
      <div class="d-flex flex-wrap justify-space-between align-center gap-3">
        <span>{{ loadError }}</span>
        <VBtn
          size="small"
          color="error"
          variant="tonal"
          @click="goBackToList"
        >
          Quay lại danh sách
        </VBtn>
      </div>
    </VAlert>

    <template v-else>
      <VAlert
        v-if="flatValidationErrors.length"
        type="error"
        variant="tonal"
        closable
        class="mb-6"
        @click:close="formErrors = {}"
      >
        <div class="font-weight-medium mb-1">
          Vui lòng kiểm tra lại dữ liệu trước khi cập nhật:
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
        @submit.prevent="handleUpdateStyle"
      >
        <VRow>
          <!-- Cột trái: Thông tin, Nguồn ảnh & 5 Phân vùng DNA -->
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
                    <SlugField
                      v-model="form.slug"
                      label="Slug định danh"
                      placeholder="cinematic-neo-noir-tech"
                      hint="Giữ nguyên slug hiện tại để không gãy liên kết; chỉnh trực tiếp nếu muốn đổi."
                      persistent-hint
                      :suggesting="slugSuggesting"
                      :available="slugAvailable"
                      :taken-by="slugTakenBy"
                      sluggable-type="visual_style"
                      :sluggable-id="styleId"
                      prefix="visual-style/"
                      @update:model-value="onSlugInput"
                      @request-suggest="onSlugBlur"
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
                      label="Danh mục (Category)"
                    />

                    <div
                      v-if="form.dna.category_suggestions?.length"
                      class="mt-3"
                    >
                      <div class="text-caption text-medium-emphasis mb-1">
                        Gợi ý danh mục từ AI Vision (bấm để gắn kèm khi lưu):
                      </div>
                      <div class="d-flex flex-wrap gap-2">
                        <VChip
                          v-for="cat in form.dna.category_suggestions"
                          :key="cat"
                          size="small"
                          :color="form.newCategories.includes(cat) ? 'primary' : 'info'"
                          :variant="form.newCategories.includes(cat) ? 'flat' : 'tonal'"
                          class="cursor-pointer"
                          @click="toggleSuggestedTaxonomy('newCategories', cat)"
                        >
                          <VIcon
                            :icon="form.newCategories.includes(cat) ? 'tabler-check' : 'tabler-sparkles'"
                            size="14"
                            class="me-1"
                          />
                          {{ cat }}
                        </VChip>
                      </div>
                    </div>
                  </VCol>

                  <VCol
                    cols="12"
                    md="6"
                  >
                    <TaxonomyField
                      v-model="form.tagIds"
                      type="tag"
                      scope="visual_style"
                      label="Thẻ phân loại (Tag — gõ tên mới + Enter để tạo nhanh)"
                      allow-create
                    />

                    <div
                      v-if="form.dna.tag_suggestions?.length"
                      class="mt-3"
                    >
                      <div class="text-caption text-medium-emphasis mb-1">
                        Gợi ý thẻ từ AI Vision (bấm để gắn kèm khi lưu):
                      </div>
                      <div class="d-flex flex-wrap gap-2">
                        <VChip
                          v-for="tag in form.dna.tag_suggestions"
                          :key="tag"
                          size="small"
                          :color="form.newTags.includes(tag) ? 'primary' : 'info'"
                          :variant="form.newTags.includes(tag) ? 'flat' : 'tonal'"
                          class="cursor-pointer"
                          @click="toggleSuggestedTaxonomy('newTags', tag)"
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

            <!-- Card 2: Ảnh tham chiếu & Giải mã lại DNA -->
            <VCard class="mb-6">
              <VCardItem>
                <VCardTitle class="text-subtitle-1 font-weight-medium">
                  Ảnh tham chiếu &amp; Giải mã DNA
                </VCardTitle>
                <VCardSubtitle class="text-body-2">
                  Giữ nguyên ảnh cũ hoặc chọn ảnh mới để Vision AI phân tích lại 5 nhóm DNA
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
                      Khi giải mã lại, kết quả sẽ nạp vào 5 phân vùng bên dưới để bạn rà soát — thay đổi chỉ được lưu khi bấm <strong>Cập nhật hồ sơ</strong>.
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
                            Kết quả sẽ tự động cập nhật vào form bên dưới. Bấm <strong>Cập nhật hồ sơ</strong> để lưu thay đổi.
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
                        {{ hasNewAnalysis ? 'Đã giải mã xong DNA mới từ ảnh tham chiếu' : 'Hồ sơ đã có thông số DNA giải mã' }}
                      </div>
                      <div class="text-caption">
                        Độ tin cậy: <strong>{{ confidenceToPercent(form.dna.confidence) }}%</strong>
                        <span v-if="analysisMeta?.model"> • Model: {{ analysisMeta.model }}</span>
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
            <VisualStyleDnaTabsCard
              v-model="form.dna"
              :dna-fields="dnaFields"
              :preserve-suggestions="preserveSuggestions"
              :forbidden-suggestions="forbiddenSuggestions"
            />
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
                  Tóm tắt DNA &amp; Xuất bản
                </VCardTitle>
              </VCardItem>

              <VCardText>
                <div class="border rounded pa-3 mb-4">
                  <div class="text-caption text-medium-emphasis mb-1">
                    Xem trước tóm tắt DNA 5 phân vùng:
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
                <div
                  v-else-if="originalStatus === 'archived' && !form.isActive"
                  class="text-caption text-medium-emphasis mb-4"
                >
                  Hồ sơ đang ở trạng thái Lưu trữ. Bật công tắc trên nếu muốn kích hoạt lại.
                </div>

                <VBtn
                  color="primary"
                  block
                  prepend-icon="tabler-device-floppy"
                  :loading="store.saving"
                  :disabled="analyzing"
                  @click="handleUpdateStyle"
                >
                  Cập nhật hồ sơ Visual Style
                </VBtn>
              </VCardText>
            </VCard>
          </VCol>
        </VRow>
      </VForm>
    </template>
  </div>
</template>
