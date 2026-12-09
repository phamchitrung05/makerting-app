/*
 * =====================================================================
 * CHỨC NĂNG FILE: Composable quản lý toàn bộ trạng thái và luồng nghiệp vụ
 * của `WritingProfileEditor.vue` (Tạo mới & Chỉnh sửa Writing Profile).
 * =====================================================================
 *
 * Tuân thủ `docs/architecture/FRONTEND_FOLDER_NAMING_STANDARD.md`:
 * - Tái sử dụng `useSlugField` từ `Modules/Core` (không lặp logic slug).
 * - Quản lý state biểu mẫu, 3 nguồn nạp mẫu (`paste` / `url` / `file`),
 *   tải file mẫu `.txt`, polling phân tích AI Agent qua TaskCenter và lưu API.
 *
 * CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
 * - Ủy quyền slug cho `useSlugField` (`onSlugInput`, `onNameBlur`, `onSlugBlur`, `syncInitialSlug`).
 * - Samples: `addPasteSampleToQueue`, `addUrlRow`, `updateUrlRow`, `removeUrlRow`,
 *   `handleExtractUrl`, `handleFileSelect`, `downloadSampleTemplate`, `removeSample`.
 * - Analysis & Save: `runAgentWorkflow`, `pollAnalysisStatus`, `saveWritingProfile`,
 *   `loadExistingProfile`, `copySystemPrompt`.
 *
 * INPUT/OUTPUT CỦA COMPOSABLE (tổng thể):
 * - INPUT : `{ profileId }` (Ref/Getter `Number | null`).
 * - OUTPUT: state reactive, computed và action phục vụ `WritingProfileEditor` và component con.
 * =====================================================================
 */

/* eslint-disable camelcase */
import { computed, onBeforeUnmount, onMounted, reactive, ref, toValue, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useSlugField } from '@modules/Core/resources/js/composables/useSlugField'
import { useTaskCenterStore } from '@modules/TaskCenter/resources/js/stores/taskCenter'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import { getWritingSampleTemplate } from '../data/writingSampleTemplates'
import {
  WRITING_ANALYZE_POLL_INTERVAL_MS,
  WRITING_ANALYZE_POLL_MAX_ATTEMPTS,
  WRITING_FALLBACK_CONTENT_TYPES,
  WRITING_STATIC_PROMPT_PREVIEW,
} from '../data/writingStyleStaticData'
import { useWritingStyleStore } from '../stores/writingStyle'
import { contentTypeLabel, profileStatusMeta } from '../utils/writingDna'

export function useWritingProfileEditor({ profileId } = {}) {
  const router = useRouter()
  const snackbar = useSnackbar()
  const store = useWritingStyleStore()
  const taskCenterStore = useTaskCenterStore()

  const editId = computed(() => {
    const raw = toValue(profileId)

    return raw ? Number(raw) : null
  })

  const isEditMode = computed(() => Boolean(editId.value))

  const loadingRecord = ref(false)
  const loadError = ref('')
  const promptDialog = ref(false)
  const inputSourceTab = ref('paste')
  const extractingSource = ref(false)
  const selectedFileName = ref('')

  // Trạng thái chạy AI Agent & polling
  const analyzing = ref(false)
  const analyzeError = ref('')
  const analyzeWarnings = ref([])
  const completedTaskRunId = ref(null)
  let pollTimer = null
  let pollController = null

  const form = reactive({
    name: '',
    slug: '',
    description: '',
    contentType: 'social_post',
    language: 'vi',
    aiModelId: null,
    status: 'draft',
    isActive: true,
    isDefault: false,
    categoryIds: [],
    newCategories: [],
    tagIds: [],
    newTags: [],
    samples: [],
    dna: null,
    overrides: {},
    metrics: null,
    compiledSystemPrompt: '',
  })

  // Dùng composable Slug chuẩn hóa từ Modules/Core
  const {
    slugSuggesting,
    slugAvailable,
    slugTakenBy,
    onSlugInput,
    onSourceBlur: handleNameBlur,
    onSlugBlur: handleSlugBlur,
    syncInitialSlug,
    ensureValidSlug,
  } = useSlugField({
    sluggableType: 'writing_profile',
    sluggableId: editId,
    slug: {
      get: () => form.slug,
      set: value => {
        form.slug = value
      },
    },
    source: () => form.name,
    locale: () => form.language || 'vi',
  })

  const pasteInputText = ref('')
  const pasteLabel = ref('')
  const urlRows = ref([{ url: '', loadedUrl: null }])

  const maxSamples = computed(() => Number(store.options?.sample_limits?.max_count || 5))
  const nonUrlSampleCount = computed(() => form.samples.filter(s => s.source_type !== 'url').length)
  const maxUrlRows = computed(() => Math.max(1, maxSamples.value - nonUrlSampleCount.value))
  const canAddUrlRow = computed(() => urlRows.value.length < maxUrlRows.value)

  const hasPendingUrlChanges = computed(() => urlRows.value.some(row => {
    const clean = row.url.trim()

    return clean !== (row.loadedUrl || '') && (Boolean(clean) || Boolean(row.loadedUrl))
  }))

  const contentTypeOptions = computed(() => {
    const fromApi = Array.isArray(store.options?.content_types) ? store.options.content_types : []
    if (fromApi.length)
      return fromApi.map(item => ({ title: item.label, value: item.value }))

    return WRITING_FALLBACK_CONTENT_TYPES
  })

  const activeBlueprint = computed(() => {
    const byType = store.options?.blueprints_by_content_type

    return (byType && form.contentType && byType[form.contentType]) || store.options?.dna_blueprint || null
  })

  const selectedContentTypeLabel = computed(() => contentTypeLabel(form.contentType, store.options?.content_types))

  const textModelOptions = computed(() => {
    const models = Array.isArray(store.options?.text_models) ? store.options.text_models : []

    return models.map(m => ({
      title: m.is_default
        ? `${m.name || m.remote_model_id} (${m.provider_name || m.provider_key}) — Mặc định`
        : `${m.name || m.remote_model_id} (${m.provider_name || m.provider_key})`,
      value: m.id,
    }))
  })

  const sampleTemplate = computed(() => getWritingSampleTemplate(form.contentType))

  const pasteWordCount = computed(() => {
    const trimmed = pasteInputText.value.trim()

    return trimmed ? trimmed.split(/\s+/u).length : 0
  })

  const totalQueuedWords = computed(() => {
    return form.samples.reduce((sum, s) => sum + Number(s.word_count || 0), 0)
  })

  const displayPromptText = computed(() => form.compiledSystemPrompt || WRITING_STATIC_PROMPT_PREVIEW)

  const isUsingStaticPrompt = computed(() => !form.compiledSystemPrompt)

  const statusMeta = computed(() => profileStatusMeta(form.status))

  const canSave = computed(() => Boolean(form.name.trim() && !store.saving && !analyzing.value))

  /**
   * CHỨC NĂNG: Cập nhật một trường trong `form` từ component con mà không mutate prop.
   */
  function updateFormField(field, value) {
    if (Object.prototype.hasOwnProperty.call(form, field))
      form[field] = value
  }

  /**
   * CHỨC NĂNG: Cập nhật giá trị `form.slug` và đánh dấu trạng thái tự gõ tay.
   */
  function handleSlugInput(value) {
    form.slug = value
    onSlugInput(value)
  }

  /**
   * CHỨC NĂNG: Dừng timer và hủy request polling phân tích hiện tại.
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
   * CHỨC NĂNG: Bật/tắt 1 mục taxonomy gợi ý từ AI (`newCategories` hoặc `newTags`).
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
   * CHỨC NĂNG: Đẩy nội dung ở Tab "Dán nội dung" vào hàng đợi `form.samples`.
   */
  function addPasteSampleToQueue() {
    const clean = pasteInputText.value.trim()
    if (!clean) {
      snackbar.warning('Vui lòng nhập hoặc dán nội dung bài mẫu trước.')

      return false
    }
    if (form.samples.length >= maxSamples.value) {
      snackbar.warning(`Chỉ hỗ trợ tối đa ${maxSamples.value} bài mẫu mỗi hồ sơ.`)

      return false
    }

    form.samples.push({
      source_type: 'paste',
      source_label: pasteLabel.value.trim() || `Mẫu dán #${form.samples.length + 1}`,
      source_url: null,
      raw_content: clean,
      word_count: pasteWordCount.value,
    })

    pasteLabel.value = ''
    pasteInputText.value = ''
    snackbar.success(`Đã thêm vào danh sách mẫu (${form.samples.length}/${maxSamples.value}).`)

    return true
  }

  /**
   * CHỨC NĂNG: Đồng bộ danh sách ô nhập URL từ mảng `form.samples`.
   */
  function syncUrlRowsFromSamples() {
    const urlSamples = form.samples.filter(s => s.source_type === 'url' && s.source_url)
    if (urlSamples.length) {
      urlRows.value = urlSamples.slice(0, maxSamples.value).map(s => ({
        url: s.source_url,
        loadedUrl: s.source_url,
      }))
    } else {
      urlRows.value = [{ url: '', loadedUrl: null }]
    }
  }

  /**
   * CHỨC NĂNG: Thêm một dòng nhập URL mới.
   */
  function addUrlRow() {
    if (!canAddUrlRow.value) {
      snackbar.warning(`Tổng số bài mẫu tối đa là ${maxSamples.value}.`)

      return
    }

    urlRows.value.push({ url: '', loadedUrl: null })
  }

  /**
   * CHỨC NĂNG: Cập nhật chuỗi URL tại một dòng cụ thể.
   */
  function updateUrlRow(index, value) {
    if (urlRows.value[index])
      urlRows.value[index].url = value
  }

  /**
   * CHỨC NĂNG: Xóa một dòng URL và gỡ mẫu tương ứng khỏi `form.samples` nếu đã nạp.
   */
  function removeUrlRow(index) {
    const target = urlRows.value[index]
    if (!target)
      return

    if (target.loadedUrl) {
      const sIdx = form.samples.findIndex(s => s.source_type === 'url' && s.source_url === target.loadedUrl)
      if (sIdx !== -1)
        form.samples.splice(sIdx, 1)
    }

    if (urlRows.value.length > 1)
      urlRows.value.splice(index, 1)
    else
      urlRows.value[0] = { url: '', loadedUrl: null }
  }

  /**
   * CHỨC NĂNG: Trích xuất nội dung từ các dòng URL chưa nạp hoặc đã thay đổi.
   */
  async function handleExtractUrl() {
    for (const row of urlRows.value) {
      if (!row.url.trim() && row.loadedUrl) {
        const sIdx = form.samples.findIndex(s => s.source_type === 'url' && s.source_url === row.loadedUrl)
        if (sIdx !== -1)
          form.samples.splice(sIdx, 1)
        row.loadedUrl = null
      }
    }

    const pendingRows = []

    const seenUrls = new Set(
      form.samples
        .filter(s => s.source_type === 'url' && s.source_url)
        .map(s => s.source_url),
    )

    for (const row of urlRows.value) {
      const clean = row.url.trim()
      if (!clean)
        continue

      if (clean === row.loadedUrl && form.samples.some(s => s.source_type === 'url' && s.source_url === clean))
        continue

      if (seenUrls.has(clean)) {
        snackbar.warning(`Đường dẫn "${clean}" đã có trong danh sách bài mẫu.`)
        continue
      }

      seenUrls.add(clean)
      pendingRows.push({ row, url: clean })
    }

    if (!pendingRows.length) {
      const hasAnyUrl = urlRows.value.some(r => r.url.trim())
      if (!hasAnyUrl) {
        snackbar.warning('Vui lòng nhập ít nhất 1 đường dẫn URL bài viết mẫu.')

        return false
      }

      return true
    }

    extractingSource.value = true
    let extractedCount = 0
    let firstErrMsg = ''

    try {
      for (const item of pendingRows) {
        const { row, url } = item
        const isReplacing = Boolean(row.loadedUrl)

        if (!isReplacing && form.samples.length >= maxSamples.value) {
          snackbar.warning(`Chỉ hỗ trợ tối đa ${maxSamples.value} bài mẫu mỗi hồ sơ.`)
          break
        }

        try {
          const res = await store.extractSample({ url })

          const extracted = {
            source_type: res.source_type || 'url',
            source_label: res.source_label || url,
            source_url: res.source_url || url,
            raw_content: res.raw_content,
            word_count: res.word_count || 0,
          }

          if (isReplacing) {
            const replaceIdx = form.samples.findIndex(s => s.source_type === 'url' && s.source_url === row.loadedUrl)
            if (replaceIdx !== -1)
              form.samples.splice(replaceIdx, 1, extracted)
            else
              form.samples.push(extracted)
          } else {
            form.samples.push(extracted)
          }

          row.url = extracted.source_url
          row.loadedUrl = extracted.source_url
          extractedCount += 1
        } catch (err) {
          if (!firstErrMsg)
            firstErrMsg = firstErrorMessage(err) || `Không thể trích xuất nội dung từ URL "${url}".`
        }
      }

      if (extractedCount > 0)
        snackbar.success(`Đã trích xuất ${extractedCount} đường dẫn URL vào danh sách mẫu.`)

      if (firstErrMsg) {
        snackbar.error(firstErrMsg)

        return false
      }

      return true
    } finally {
      extractingSource.value = false
    }
  }

  /**
   * CHỨC NĂNG: Tải xuống file `.txt` cấu trúc mẫu theo loại nội dung đang chọn.
   */
  function downloadSampleTemplate() {
    if (!sampleTemplate.value)
      return

    const blob = new Blob([sampleTemplate.value.content], { type: 'text/plain;charset=utf-8' })
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')

    link.href = url
    link.download = sampleTemplate.value.filename
    document.body.appendChild(link)
    link.click()
    document.body.removeChild(link)
    URL.revokeObjectURL(url)

    snackbar.success(`Đã tải file mẫu "${sampleTemplate.value.filename}".`)
  }

  /**
   * CHỨC NĂNG: Trích văn bản sạch từ tệp `.docx/.txt/.md` người dùng tải lên.
   */
  async function handleFileSelect(file) {
    if (!file)
      return

    if (form.samples.length >= maxSamples.value) {
      snackbar.warning(`Chỉ hỗ trợ tối đa ${maxSamples.value} bài mẫu mỗi hồ sơ.`)

      return
    }

    selectedFileName.value = file.name
    extractingSource.value = true
    try {
      const fd = new FormData()

      fd.append('file', file)

      const res = await store.extractSample(fd)

      form.samples.push({
        source_type: res.source_type || 'file',
        source_label: res.source_label || file.name,
        source_url: null,
        raw_content: res.raw_content,
        word_count: res.word_count || 0,
      })
      snackbar.success(`Đã trích xuất tệp "${file.name}" (${res.word_count || 0} từ).`)
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || `Không thể đọc tệp "${file.name}".`)
    } finally {
      extractingSource.value = false
    }
  }

  /**
   * CHỨC NĂNG: Xóa 1 mẫu khỏi danh sách đã nạp (và đồng bộ dòng URL tương ứng nếu có).
   */
  function removeSample(index) {
    const [removed] = form.samples.splice(index, 1)
    if (removed?.source_type === 'url' && removed?.source_url) {
      const rIdx = urlRows.value.findIndex(r => r.loadedUrl === removed.source_url || r.url.trim() === removed.source_url)
      if (rIdx !== -1) {
        if (urlRows.value.length > 1)
          urlRows.value.splice(rIdx, 1)
        else
          urlRows.value[0] = { url: '', loadedUrl: null }
      }
    }
  }

  function scheduleAnalysisPoll(taskRunId, attempt = 0) {
    stopPolling()
    pollTimer = setTimeout(() => {
      pollAnalysisStatus(taskRunId, attempt)
    }, WRITING_ANALYZE_POLL_INTERVAL_MS)
  }

  async function pollAnalysisStatus(taskRunId, attempt = 0) {
    pollController = new AbortController()
    try {
      const res = await store.fetchAnalysisStatus(taskRunId, { signal: pollController.signal })

      if (['queued', 'running'].includes(res.status)) {
        if (attempt >= WRITING_ANALYZE_POLL_MAX_ATTEMPTS) {
          analyzing.value = false
          analyzeError.value = 'Quá trình phân tích mất quá nhiều thời gian. Vui lòng kiểm tra trong TaskCenter.'

          return
        }
        scheduleAnalysisPoll(taskRunId, attempt + 1)

        return
      }

      analyzing.value = false

      if (res.status === 'failed' || res.status === 'cancelled') {
        analyzeError.value = res.error_message || 'AI Agent giải mã DNA văn phong thất bại.'
        snackbar.error(analyzeError.value)

        return
      }

      completedTaskRunId.value = taskRunId
      form.dna = res.dna_json || null
      form.metrics = res.metrics_json || null
      form.compiledSystemPrompt = res.compiled_system_prompt || ''
      analyzeWarnings.value = Array.isArray(res.warnings) ? res.warnings : []

      if (Array.isArray(res.samples) && res.samples.length) {
        form.samples = res.samples.map((s, idx) => ({
          source_type: s.source_type || 'paste',
          source_label: s.source_label || `Mẫu #${idx + 1}`,
          source_url: s.source_url || null,
          raw_content: s.raw_content || '',
          word_count: s.word_count || 0,
        }))
        syncUrlRowsFromSamples()
      }

      if (!form.description && res.dna_json?.style_summary)
        form.description = res.dna_json.style_summary

      form.newCategories = []
      form.newTags = []

      if (['draft', 'analyzing', 'failed'].includes(form.status))
        form.status = 'analyzed'

      if (editId.value)
        store.setAnalyzing(editId.value, false)

      snackbar.success('AI Agent đã giải mã xong 7 trục DNA văn phong!')
    } catch (err) {
      if (err?.name === 'AbortError')
        return

      analyzing.value = false
      analyzeError.value = firstErrorMessage(err) || 'Không thể đọc trạng thái giải mã từ máy chủ.'
    }
  }

  /**
   * CHỨC NĂNG: Gom mẫu hiện tại và đẩy yêu cầu giải mã DNA văn phong lên hàng đợi AI Agent.
   */
  async function runAgentWorkflow() {
    if (analyzing.value || extractingSource.value)
      return

    analyzeError.value = ''
    analyzeWarnings.value = []

    if (inputSourceTab.value === 'paste' && pasteInputText.value.trim()) {
      addPasteSampleToQueue()
    } else if (inputSourceTab.value === 'url' && hasPendingUrlChanges.value) {
      const ok = await handleExtractUrl()
      if (!ok && form.samples.length === 0)
        return
    }

    if (!isEditMode.value && form.samples.length === 0) {
      snackbar.warning('Vui lòng dán nội dung, quét URL hoặc tải tệp mẫu trước khi chạy Agent.')

      return
    }

    analyzing.value = true
    try {
      const payload = {
        name: form.name.trim() || undefined,
        content_type: form.contentType,
        language: form.language,
        ai_model_id: form.aiModelId || undefined,
      }

      if (editId.value)
        payload.writing_profile_id = editId.value

      if (form.samples.length > 0) {
        payload.samples = form.samples.map((s, idx) => ({
          source_type: s.source_type || 'paste',
          source_label: s.source_label || `Mẫu #${idx + 1}`,
          source_url: s.source_url || null,
          raw_content: s.raw_content,
          sort_order: idx,
        }))
      }

      const dispatched = await store.analyzeSamples(payload)

      taskCenterStore.startPolling(4000, false)
      snackbar.info('Đã đẩy yêu cầu phân tích DNA văn phong lên hàng đợi AI Agent.')

      if (dispatched?.task_run_id)
        scheduleAnalysisPoll(dispatched.task_run_id, 0)
    } catch (err) {
      analyzing.value = false
      analyzeError.value = firstErrorMessage(err) || 'Không thể khởi chạy AI Agent phân tích.'
      snackbar.error(analyzeError.value)
    }
  }

  /**
   * CHỨC NĂNG: Sao chép System Prompt DNA vào clipboard.
   */
  async function copySystemPrompt() {
    try {
      await navigator.clipboard.writeText(displayPromptText.value)
      snackbar.success('Đã sao chép System Prompt DNA vào clipboard.')
    } catch {
      snackbar.info('Không thể truy cập clipboard trên trình duyệt này.')
    }
  }

  /**
   * CHỨC NĂNG: Validate, chuẩn hóa slug và lưu (tạo mới hoặc cập nhật) Writing Profile.
   */
  async function saveWritingProfile() {
    if (!form.name.trim()) {
      snackbar.warning('Vui lòng nhập Tên Writing Profile.')

      return
    }

    if (form.samples.length === 0 && inputSourceTab.value === 'paste' && pasteInputText.value.trim())
      addPasteSampleToQueue()

    const finalSlug = await ensureValidSlug(form.name.trim())

    const selectedTagIds = form.tagIds
      .filter(v => typeof v === 'number' || /^\d+$/.test(String(v)))
      .map(Number)

    const manualNewTags = form.tagIds
      .filter(v => typeof v === 'string' && !/^\d+$/.test(v.trim()))
      .map(v => v.trim())
      .filter(Boolean)

    const newTags = [...new Set([...manualNewTags, ...form.newTags])]

    const payload = {
      name: form.name.trim(),
      description: form.description.trim() || null,
      content_type: form.contentType,
      language: form.language,
      is_active: form.isActive,
      is_default: form.isDefault,
      category_ids: form.categoryIds,
      new_categories: form.newCategories,
      tag_ids: selectedTagIds,
      new_tags: newTags,
    }

    if (finalSlug)
      payload.slug = finalSlug
    if (form.dna)
      payload.dna_json = form.dna
    if (form.metrics)
      payload.metrics_json = form.metrics
    if (form.overrides && Object.keys(form.overrides).length > 0)
      payload.overrides_json = form.overrides
    if (completedTaskRunId.value && !isEditMode.value)
      payload.analysis_task_run_id = completedTaskRunId.value
    if (form.samples.length > 0) {
      payload.samples = form.samples.map((s, idx) => ({
        source_type: s.source_type || 'paste',
        source_label: s.source_label || `Mẫu #${idx + 1}`,
        source_url: s.source_url || null,
        raw_content: s.raw_content,
        sort_order: idx,
      }))
    }
    if (form.dna && ['draft', 'analyzed'].includes(form.status))
      payload.status = 'active'

    try {
      if (isEditMode.value && editId.value) {
        const updated = await store.updateProfile(editId.value, payload)

        form.compiledSystemPrompt = updated?.compiled_system_prompt || form.compiledSystemPrompt
        form.status = updated?.status || form.status
        snackbar.success(`Đã cập nhật Writing Profile "${form.name}".`)
      } else {
        await store.createProfile(payload)
        snackbar.success(`Đã lưu Writing Profile "${form.name}" thành công.`)
      }

      router.push({ name: 'admin-writing-style-writing-profiles-list' })
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không thể lưu Writing Profile.')
    }
  }

  /**
   * CHỨC NĂNG: Tải dữ liệu hồ sơ có sẵn khi mở ở chế độ Chỉnh sửa.
   */
  async function loadExistingProfile(id) {
    if (!id)
      return

    loadingRecord.value = true
    loadError.value = ''
    try {
      const item = await store.fetchProfile(id)

      form.name = item.name || ''
      form.slug = item.slug || ''
      syncInitialSlug({ slugValue: form.slug, sourceValue: form.name })
      form.description = item.description || ''
      form.contentType = item.content_type || 'social_post'
      form.language = item.language || 'vi'
      form.status = item.status || 'draft'
      form.isActive = item.is_active !== false
      form.isDefault = Boolean(item.is_default)
      form.dna = item.dna_json || null
      form.overrides = item.overrides_json || {}
      form.metrics = item.metrics_json || null
      form.compiledSystemPrompt = item.compiled_system_prompt || ''
      form.categoryIds = Array.isArray(item.categories) ? item.categories.map(c => c.id) : []
      form.newCategories = []
      form.tagIds = Array.isArray(item.tags) ? item.tags.map(t => t.id) : []
      form.newTags = []
      form.samples = Array.isArray(item.samples)
        ? item.samples.map((s, idx) => ({
          source_type: s.source_type || 'paste',
          source_label: s.source_label || `Mẫu #${idx + 1}`,
          source_url: s.source_url || null,
          raw_content: s.raw_content || '',
          word_count: s.word_count || 0,
        }))
        : []

      syncUrlRowsFromSamples()
      if (form.samples.some(s => s.source_type === 'url' && s.source_url))
        inputSourceTab.value = 'url'

      if (item.status === 'analyzing' && item.analysis_meta_json?.last_task_run_id) {
        analyzing.value = true
        scheduleAnalysisPoll(item.analysis_meta_json.last_task_run_id, 0)
      }
    } catch (err) {
      const message = firstErrorMessage(err) || 'Không thể tải thông tin Writing Profile.'

      loadError.value = message
      snackbar.error(message)
    } finally {
      loadingRecord.value = false
    }
  }

  watch(editId, newId => {
    stopPolling()
    if (newId)
      loadExistingProfile(newId)
  })

  onMounted(async () => {
    await store.fetchOptions().catch(() => {})
    if (editId.value)
      await loadExistingProfile(editId.value)
  })

  onBeforeUnmount(() => {
    stopPolling()
  })

  return {
    store,
    isEditMode,
    loadingRecord,
    loadError,
    promptDialog,
    inputSourceTab,
    extractingSource,
    selectedFileName,
    slugSuggesting,
    slugAvailable,
    slugTakenBy,
    analyzing,
    analyzeError,
    analyzeWarnings,
    form,
    pasteInputText,
    pasteLabel,
    urlRows,
    maxSamples,
    maxUrlRows,
    canAddUrlRow,
    contentTypeOptions,
    activeBlueprint,
    selectedContentTypeLabel,
    textModelOptions,
    sampleTemplate,
    pasteWordCount,
    totalQueuedWords,
    displayPromptText,
    isUsingStaticPrompt,
    statusMeta,
    canSave,
    updateFormField,
    handleNameBlur,
    handleSlugInput,
    handleSlugBlur,
    toggleSuggestedTaxonomy,
    addPasteSampleToQueue,
    addUrlRow,
    updateUrlRow,
    removeUrlRow,
    handleExtractUrl,
    downloadSampleTemplate,
    handleFileSelect,
    removeSample,
    runAgentWorkflow,
    copySystemPrompt,
    saveWritingProfile,
  }
}
