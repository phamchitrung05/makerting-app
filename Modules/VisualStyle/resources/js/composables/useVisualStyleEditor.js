/*
 * =====================================================================
 * CHỨC NĂNG FILE: Composable dùng chung cho biểu mẫu Tạo mới và Chỉnh sửa
 * hồ sơ Visual Style (`VisualStyleCreate.vue` & `VisualStyleEdit.vue`).
 * =====================================================================
 *
 * Gom toàn bộ logic trùng lặp giữa 2 màn hình:
 * - State form, validation errors, `buildFormSnapshot()`, `hasAnyCoreDna`.
 * - Gắn composable `useSlugField` từ `Modules/Core` để gợi ý & chuẩn hóa Slug.
 * - Giải mã ảnh tham chiếu bằng Vision AI (`POST /styles/analyze`) + polling
 *   `AbortController` (hỗ trợ nối tiếp `active_task_run_id` ở chế độ Edit).
 * - Xem trước `previewCardItem`, `compiledPromptPreview` và cảnh báo rời trang.
 *
 * CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
 * - Ủy quyền slug cho `useSlugField` (`onSlugInput`, `onNameBlur`, `onSlugBlur`, `syncInitialSlug`).
 * - startVisionAnalyze / startPollingRun / pollAnalyzeStatus / stopPolling / resetAnalysisState.
 * - onReferenceMediaSelected / updateFormField / toggleSuggestedTaxonomy.
 * - validateAndPreparePayload(): kiểm tra form, đồng bộ slug qua `ensureValidSlug`, dựng payload API.
 * - buildFormSnapshot() / goBackToList().
 *
 * INPUT/OUTPUT CỦA COMPOSABLE (tổng thể):
 * - INPUT : options `{ mode: 'create'|'edit', styleId?: Ref<number|null>,
 *           originalStatus?: Ref<string>, versionNumber?: Ref<number>,
 *           shotsCount?: Ref<number>, aspectRatios?: Ref<Array>,
 *           hasUnsavedOverride?: ComputedRef<boolean> }`.
 * - OUTPUT: state reactive, computed preview và các hàm xử lý form/polling/slug.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, onMounted, reactive, ref, shallowRef, watch } from 'vue'
import { onBeforeRouteLeave, useRouter } from 'vue-router'
import { useSlugField } from '@modules/Core/resources/js/composables/useSlugField'
import { useTaskCenterStore } from '@modules/TaskCenter/resources/js/stores/taskCenter'
import { useSnackbar } from '@/composables/useSnackbar'
import { fieldErrors, firstErrorMessage } from '@/utils/api'
import {
  DEFAULT_FORBIDDEN_SUGGESTIONS,
  DEFAULT_PRESERVE_SUGGESTIONS,
  VISUAL_STYLE_POLL_INTERVAL_MS,
  VISUAL_STYLE_POLL_MAX_ATTEMPTS,
} from '../data/visualStyleStaticData'
import { useVisualStyleStore } from '../stores/visualStyle'
import {
  buildClientPromptPreview,
  confidenceToPercent,
  createEmptyDna,
  dnaValueLabel,
  hasCoreDnaValues,
  hydrateDnaFromApi,
  serializeDnaForApi,
} from '../utils/visualDna'

export function useVisualStyleEditor({
  mode = 'create',
  styleId = ref(null),
  originalStatus = ref('draft'),
  versionNumber = ref(1),
  shotsCount = ref(0),
  aspectRatios = ref([]),
  hasUnsavedResolver = null,
} = {}) {
  const isEdit = mode === 'edit'
  const router = useRouter()
  const snackbar = useSnackbar()
  const store = useVisualStyleStore()
  const taskCenterStore = useTaskCenterStore()

  const formRef = ref(null)
  const nameInputRef = ref(null)
  const justSaved = shallowRef(false)
  const hydratingRecord = shallowRef(false)

  // Trạng thái giải mã AI Vision + polling
  const completedTaskRunId = shallowRef(null)
  const hasNewAnalysis = shallowRef(false)
  const analyzing = shallowRef(false)
  const analyzeStatus = shallowRef('') // '' | 'analyzing' | 'analyzed' | 'failed'
  const analyzeError = shallowRef('')
  const analysisMeta = ref(null)
  const referencePreviewUrl = shallowRef('')
  const formErrors = ref({})

  let pollController = null
  let pollTimer = null

  const form = reactive({
    name: '',
    slug: '',
    description: '',
    designType: 'print_label',
    fieldLocks: {},
    referenceMediaId: null,
    categoryIds: [],
    newCategories: [],
    tagIds: [],
    newTags: [],
    negativePrompt: '',
    isActive: !isEdit,
    dna: createEmptyDna(),
  })

  // Dùng composable Slug chuẩn hóa từ Modules/Core
  const {
    slugTouched,
    slugSuggesting,
    slugAvailable,
    slugTakenBy,
    slugPrefix,
    suggestSlug,
    onSlugInput,
    onSourceBlur: onNameBlur,
    onSlugBlur,
    syncInitialSlug,
    ensureValidSlug,
  } = useSlugField({
    sluggableType: 'visual_style',
    sluggableId: () => (isEdit ? styleId.value : null),
    slug: {
      get: () => form.slug,
      set: value => {
        form.slug = value
      },
    },
    source: () => form.name,
  })

  const dnaFields = computed(() => store.options?.dna_fields_v2 || store.options?.dna_fields || {})
  const dnaFieldsV2 = computed(() => store.options?.dna_fields_v2 || {})
  const designTypePresets = computed(() => store.options?.design_type_presets || {})
  const preserveSuggestions = computed(() => store.options?.subject_rule_suggestions?.preserve || DEFAULT_PRESERVE_SUGGESTIONS)
  const forbiddenSuggestions = computed(() => store.options?.subject_rule_suggestions?.forbidden || DEFAULT_FORBIDDEN_SUGGESTIONS)
  const hasAnyCoreDna = computed(() => hasCoreDnaValues(form.dna))

  const compiledPromptPreview = computed(() =>
    buildClientPromptPreview(form.dna, form.name, form.negativePrompt, dnaFields.value),
  )

  const previewStatus = computed(() => {
    if (analyzing.value)
      return 'analyzing'
    if (analyzeStatus.value === 'failed')
      return 'failed'
    if (form.isActive)
      return 'active'
    if (isEdit && originalStatus.value === 'archived')
      return 'archived'

    if (isEdit)
      return (analyzeStatus.value === 'analyzed' || hasAnyCoreDna.value) ? 'analyzed' : 'draft'

    return analyzeStatus.value === 'analyzed' ? 'analyzed' : 'draft'
  })

  const summarizePreviewSection = secKey => {
    const grp = form.dna?.[secKey]
    if (!grp || typeof grp !== 'object')
      return 'Chưa thiết lập'

    const vals = Object.entries(grp)
      .map(([fk, fv]) => {
        if (Array.isArray(fv))
          return fv.filter(Boolean).join(', ')
        if (typeof fv === 'string' && fv.trim())
          return dnaValueLabel(secKey, fk, fv, dnaFields.value)

        return ''
      })
      .filter(Boolean)

    return vals.length ? vals.slice(0, 3).join(' • ') : 'Chưa thiết lập'
  }

  const previewCardItem = computed(() => ({
    id: isEdit ? (styleId.value || 0) : 0,
    name: form.name.trim() || (isEdit ? 'Hồ sơ Visual Style' : 'Hồ sơ Visual Style mới'),
    designType: form.designType || 'print_label',
    description: form.description.trim() || 'Chưa nhập mô tả tổng quan phong cách.',
    thumbnailUrl: referencePreviewUrl.value,
    version: isEdit ? versionNumber.value : 1,
    status: previewStatus.value,
    confidence: confidenceToPercent(form.dna.confidence),
    shotsCount: isEdit ? shotsCount.value : 0,
    aspectRatios: isEdit ? aspectRatios.value : [],
    taxonomyTags: [...form.newCategories, ...form.newTags].slice(0, 2),
    accentColor: isEdit && previewStatus.value === 'failed' ? 'error' : 'primary',
    icon: 'tabler-photo-spark',
    updatedAt: isEdit
      ? `v${versionNumber.value}`
      : (analyzeStatus.value === 'analyzed' ? 'Đã giải mã DNA' : 'Xem trước'),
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
      typography: {
        summaryLabel: summarizePreviewSection('typography'),
      },
      illustration: {
        summaryLabel: summarizePreviewSection('illustration'),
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

  const defaultUnsavedCreate = computed(() => {
    if (justSaved.value)
      return false

    return Boolean(
      form.name.trim()
      || form.slug.trim()
      || form.description.trim()
      || form.referenceMediaId
      || form.categoryIds.length
      || form.newCategories.length
      || form.tagIds.length
      || form.newTags.length
      || form.negativePrompt.trim()
      || completedTaskRunId.value
      || hasAnyCoreDna.value
      || form.dna?.subject_rules?.preserve?.length
      || form.dna?.subject_rules?.forbidden?.length
      || form.dna?.style_constraints?.trim(),
    )
  })

  const hasUnsavedChanges = computed(() => (
    hasUnsavedResolver ? hasUnsavedResolver() : defaultUnsavedCreate.value
  ))

  /**
   * CHỨC NĂNG: Chụp snapshot dữ liệu form để phát hiện thay đổi chưa lưu ở chế độ Edit.
   * INPUT: không. OUTPUT: string JSON chuẩn hóa.
   */
  function buildFormSnapshot() {
    return JSON.stringify({
      name: form.name.trim(),
      slug: form.slug.trim(),
      description: form.description.trim(),
      designType: form.designType || 'print_label',
      fieldLocks: form.fieldLocks || {},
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

  /**
   * CHỨC NĂNG: Điều hướng quay lại trang danh sách Visual Styles.
   * INPUT: không. OUTPUT: Promise điều hướng router.
   */
  function goBackToList() {
    return router.push({ name: 'admin-visual-style-list' })
  }

  /**
   * CHỨC NĂNG: Hủy vòng polling giải mã hiện tại (nếu có).
   * INPUT: không. OUTPUT: void.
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

  /**
   * CHỨC NĂNG: Reset trạng thái giải mã AI khi người dùng đổi hoặc gỡ ảnh tham chiếu.
   * INPUT: không. OUTPUT: void.
   */
  function resetAnalysisState() {
    stopPolling()
    analyzing.value = false
    hasNewAnalysis.value = false
    analyzeStatus.value = ''
    analyzeError.value = ''
    analysisMeta.value = null
    completedTaskRunId.value = null
  }

  /**
   * CHỨC NĂNG: Cập nhật preview sắc nét khi chọn ảnh từ `<MediaSlotField />`.
   * INPUT: asset (Object MediaAsset). OUTPUT: void.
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

  /**
   * CHỨC NĂNG: Đổ kết quả giải mã DNA từ SystemTaskRun vào form.
   * INPUT: analysis (Object { dna_json, analysis_meta_json }). OUTPUT: void.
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

  /**
   * CHỨC NĂNG: Poll định kỳ `GET /styles/analyses/{taskRunId}` tới khi job kết thúc.
   * INPUT: runId (string UUID), attempt (number). OUTPUT: Promise<void>.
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
        completedTaskRunId.value = runId
        applyAnalysisResult(res)
        stopPolling()
        snackbar.success(
          isEdit
            ? 'Giải mã lại DNA hoàn tất! Hãy rà soát thông số và bấm Cập nhật hồ sơ.'
            : 'Giải mã DNA từ ảnh tham chiếu hoàn tất! Bạn có thể tinh chỉnh lại rồi bấm Lưu hồ sơ.',
        )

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

      if (attempt + 1 >= VISUAL_STYLE_POLL_MAX_ATTEMPTS) {
        analyzing.value = false
        analyzeStatus.value = 'failed'
        analyzeError.value = 'Quá thời gian chờ giải mã AI. Bạn có thể kiểm tra tiến độ ở popup Tác vụ hệ thống hoặc thử lại.'
        stopPolling()
        snackbar.warning(analyzeError.value)

        return
      }

      pollTimer = setTimeout(() => {
        pollAnalyzeStatus(runId, attempt + 1)
      }, VISUAL_STYLE_POLL_INTERVAL_MS)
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

  /**
   * CHỨC NĂNG: Bắt đầu vòng polling cho 1 `taskRunId` đã có (dùng cả cho Create và resume Edit).
   * INPUT: runId (string). OUTPUT: void.
   */
  function startPollingRun(runId) {
    stopPolling()
    pollController = new AbortController()
    pollTimer = setTimeout(() => {
      pollAnalyzeStatus(String(runId), 0)
    }, VISUAL_STYLE_POLL_INTERVAL_MS)
  }

  /**
   * CHỨC NĂNG: Gọi `POST /styles/analyze` (stateless) đẩy job giải mã DNA ảnh và bắt đầu polling.
   * INPUT: không. OUTPUT: Promise<void>.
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
        design_type: form.designType || 'print_label',
        schema_version: '2.0',
        name: form.name.trim() || undefined,
        description: form.description.trim() || undefined,
      })

      const runId = String(res?.task_run_id || '')
      if (!runId)
        throw new Error('Không nhận được mã phiên giải mã từ máy chủ.')

      taskCenterStore.startPolling(4000, false)
      snackbar.info('Đã đưa yêu cầu giải mã DNA ảnh vào hàng đợi xử lý nền.')
      startPollingRun(runId)
    } catch (err) {
      analyzing.value = false
      analyzeStatus.value = 'failed'
      formErrors.value = fieldErrors(err)
      analyzeError.value = firstErrorMessage(err) || 'Không thể khởi chạy giải mã DNA ảnh.'
      snackbar.error(analyzeError.value)
    }
  }

  /**
   * CHỨC NĂNG: Cập nhật một trường trong `form` từ component con mà không mutate prop.
   * INPUT: field (string), value (any). OUTPUT: void.
   */
  function updateFormField(field, value) {
    if (Object.prototype.hasOwnProperty.call(form, field))
      form[field] = value
  }

  /**
   * CHỨC NĂNG: Bật/tắt 1 mục taxonomy gợi ý từ AI (`newCategories` hoặc `newTags`).
   * INPUT: bucketKey ('newCategories' | 'newTags'), itemName (string). OUTPUT: void.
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

  /**
   * =====================================================================
   * CHỨC NĂNG: Validate form, chuẩn hóa slug và dựng payload chung trước khi
   * gọi `createStyle` hoặc `updateStyle`.
   * =====================================================================
   * INPUT: actionLabel (string, vd: 'lưu' | 'cập nhật').
   * OUTPUT: Promise<{ trimmedName, finalSlug, basePayload } | null>.
   * =====================================================================
   */
  async function validateAndPreparePayload(actionLabel = 'lưu') {
    if (analyzing.value) {
      snackbar.warning(`Hệ thống đang giải mã DNA từ ảnh. Vui lòng đợi hoàn tất trước khi ${actionLabel}.`)

      return null
    }

    formErrors.value = {}

    const validation = await formRef.value?.validate()
    if (validation && !validation.valid) {
      const inputEl = nameInputRef.value?.$el?.querySelector('input')

      inputEl?.focus()
      snackbar.warning(`Vui lòng kiểm tra và điền các trường bắt buộc trước khi ${actionLabel}.`)

      return null
    }

    const trimmedName = form.name.trim()
    if (!trimmedName) {
      snackbar.warning(`Vui lòng nhập tên hồ sơ Visual Style trước khi ${actionLabel}.`)

      return null
    }

    if (form.isActive && !hasAnyCoreDna.value) {
      const msg = 'Không thể kích hoạt hồ sơ khi cả 8 nhóm DNA đều đang trống. Hãy giải mã ảnh, điền ít nhất một thông số DNA hoặc tắt "Kích hoạt sẵn sàng sinh ảnh" để lưu dạng nháp.'

      formErrors.value = { dna_json: [msg] }
      snackbar.warning(msg)

      return null
    }

    const finalSlug = await ensureValidSlug(trimmedName)

    return {
      trimmedName,
      finalSlug,
      basePayload: {
        name: trimmedName,
        slug: finalSlug || undefined,
        description: form.description.trim() || null,
        schema_version: '2.0',
        design_type: form.designType || 'print_label',
        field_locks_json: form.fieldLocks || {},
        reference_media_id: form.referenceMediaId ? Number(form.referenceMediaId) : null,
        dna_json: serializeDnaForApi(form.dna),
        negative_prompt: form.negativePrompt.trim() || null,
        is_enabled: true,
        category_ids: form.categoryIds,
        new_categories: form.newCategories,
        tag_ids: form.tagIds,
        new_tags: form.newTags,
      },
    }
  }

  /**
   * CHỨC NĂNG: Cảnh báo trình duyệt nếu người dùng đóng/tải lại tab khi còn thay đổi chưa lưu.
   * INPUT: BeforeUnloadEvent event. OUTPUT: void.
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
    return window.confirm(
      isEdit
        ? 'Các thay đổi trên hồ sơ Visual Style chưa được lưu. Bạn có chắc muốn rời khỏi trang không?'
        : 'Hồ sơ Visual Style này chưa được lưu. Bạn có chắc muốn rời khỏi trang không?',
    )
  })

  onMounted(() => {
    window.addEventListener('beforeunload', handleBeforeUnload)
  })

  onBeforeUnmount(() => {
    stopPolling()
    window.removeEventListener('beforeunload', handleBeforeUnload)
  })

  return {
    store,
    snackbar,
    formRef,
    nameInputRef,
    form,
    formErrors,
    flatValidationErrors,
    justSaved,
    hydratingRecord,
    slugTouched,
    slugSuggesting,
    slugAvailable,
    slugTakenBy,
    slugPrefix,
    completedTaskRunId,
    hasNewAnalysis,
    analyzing,
    analyzeStatus,
    analyzeError,
    analysisMeta,
    referencePreviewUrl,
    dnaFields,
    dnaFieldsV2,
    designTypePresets,
    preserveSuggestions,
    forbiddenSuggestions,
    hasAnyCoreDna,
    compiledPromptPreview,
    previewStatus,
    previewCardItem,
    hasUnsavedChanges,
    buildFormSnapshot,
    syncInitialSlug,
    goBackToList,
    stopPolling,
    resetAnalysisState,
    onReferenceMediaSelected,
    suggestSlug,
    onSlugInput,
    onNameBlur,
    onSlugBlur,
    startPollingRun,
    startVisionAnalyze,
    updateFormField,
    toggleSuggestedTaxonomy,
    validateAndPreparePayload,
  }
}
