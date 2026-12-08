<!--
  =====================================================================
  CHỨC NĂNG FILE: Component Editor dùng chung cho trang Tạo mới & Chỉnh sửa
  Writing Profile nối API thật trên đúng khung giao diện chuẩn Vuexy.
  =====================================================================

  - Giữ nguyên bố cục 2 cột (5/12 Trái + 7/12 Phải) và Page Header sạch
  (không icon, không 4 KPI trên, không Mục tiêu/Nguồn dữ liệu, không Nhật ký Agent).
  - Nối dữ liệu & API thật từ Phase 4:
  + GET /options: nạp danh sách Loại nội dung, Text Models, Blueprint 7 DNA.
  + POST /samples/extract: trích xuất văn bản sạch từ URL (chống SSRF) hoặc .docx/.txt/.md.
  + POST /profiles/analyze + GET /profiles/analyses/{taskRun}: chạy AI Agent qua
  queue `ai-agent` + TaskCenter và đổ kết quả thật vào 9 tab `WritingProfileResultCard`.
  + POST /profiles & PUT /profiles/{id} (khi truyền prop `profileId`): lưu hồ sơ kèm overrides,
  bài mẫu, slug (`SlugField`) và danh mục/thẻ (`TaxonomyField`).
  - Phần nào chưa có dữ liệu thật (trước khi bấm Chạy Agent hoặc ảnh minh họa
  nhân vật): giữ dữ liệu tĩnh xem trước gọn đẹp.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Prop `profileId` (`Number | null`) — `null` ở trang Tạo mới, số ID ở trang Chỉnh sửa.
  - OUTPUT: Tạo mới hoặc cập nhật `WritingProfile` và điều hướng về danh sách.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import SlugField from '@modules/Core/resources/js/components/SlugField.vue'
import { slugApi } from '@modules/Core/resources/js/services/slugApi'
import { useTaskCenterStore } from '@modules/TaskCenter/resources/js/stores/taskCenter'
import TaxonomyField from '@modules/Taxonomy/resources/js/components/TaxonomyField.vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import WritingProfileResultCard from './WritingProfileResultCard.vue'
import { getWritingSampleTemplate } from '../data/writingSampleTemplates'
import { useWritingStyleStore } from '../stores/writingStyle'
import { contentTypeLabel, profileStatusMeta, toWritingSlugFallback } from '../utils/writingDna'
import '../styles/writingChips.css'

const props = defineProps({
  profileId: {
    type: Number,
    default: null,
  },
})

const POLL_INTERVAL_MS = 2000
const POLL_MAX_ATTEMPTS = 90

const STATIC_PROMPT_PREVIEW = [
  'ROLE: Bạn là "Huệ thôi mà" (Personal Brand) — người chia sẻ câu chuyện đời thường, công việc xưởng in, quán ăn và cuộc sống vợ chồng.',
  'SPIRIT: "7 phần phấn đấu – 3 phần tận hưởng".',
  'TONE: Thân thiện (95%), Gần gũi (94%), Hài hước duyên dáng (92%), Tích cực & Cảm xúc (88%).',
  'STYLE: Câu ngắn gọn (~14.8 từ/câu), tự nhiên như đang trò chuyện, kết câu bằng cụm từ đặc trưng "thôi mà!".',
].join('\n')

const router = useRouter()
const snackbar = useSnackbar()
const store = useWritingStyleStore()
const taskCenterStore = useTaskCenterStore()

const editId = computed(() => (props.profileId ? Number(props.profileId) : null))
const isEditMode = computed(() => Boolean(editId.value))

const loadingRecord = ref(false)
const loadError = ref('')
const promptDialog = ref(false)
const inputSourceTab = ref('paste')
const fileInputRef = ref(null)
const extractingSource = ref(false)
const selectedFileName = ref('')

// Trạng thái Slug
const slugTouched = ref(false)
const slugSuggesting = ref(false)
const slugAvailable = ref(null)
const slugTakenBy = ref(null)
let slugRequestSeq = 0
let lastAutoSlugSource = ''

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

const pasteInputText = ref('')
const pasteLabel = ref('')
const urlRows = ref([{ url: '', loadedUrl: null }])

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

  return [
    { title: 'Bài viết', value: 'article' },
    { title: 'Status mạng xã hội', value: 'social_post' },
    { title: 'Kịch bản video', value: 'video_script' },
    { title: 'Văn phong tư vấn bán hàng', value: 'sales_consultation' },
  ]
})

const activeBlueprint = computed(() => {
  const byType = store.options?.blueprints_by_content_type

  return (byType && form.contentType && byType[form.contentType]) || store.options?.dna_blueprint || null
})

const selectedContentTypeLabel = computed(() => {
  return contentTypeLabel(form.contentType, store.options?.content_types)
})

const languageOptions = [
  { title: 'Tiếng Việt (vi)', value: 'vi' },
  { title: 'Tiếng Anh (en)', value: 'en' },
]

const textModelOptions = computed(() => {
  const models = Array.isArray(store.options?.text_models) ? store.options.text_models : []

  return models.map(m => ({
    title: m.is_default
      ? `${m.name || m.remote_model_id} (${m.provider_name || m.provider_key}) — Mặc định`
      : `${m.name || m.remote_model_id} (${m.provider_name || m.provider_key})`,
    value: m.id,
  }))
})

const maxSamples = computed(() => Number(store.options?.sample_limits?.max_count || 5))

const sampleTemplate = computed(() => getWritingSampleTemplate(form.contentType))

const pasteWordCount = computed(() => {
  const trimmed = pasteInputText.value.trim()

  return trimmed ? trimmed.split(/\s+/u).length : 0
})

const totalQueuedWords = computed(() => {
  return form.samples.reduce((sum, s) => sum + Number(s.word_count || 0), 0)
})

const displayPromptText = computed(() => {
  return form.compiledSystemPrompt || STATIC_PROMPT_PREVIEW
})

const isUsingStaticPrompt = computed(() => !form.compiledSystemPrompt)

const statusMeta = computed(() => profileStatusMeta(form.status))

const canSave = computed(() => Boolean(form.name.trim() && !store.saving && !analyzing.value))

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

async function suggestSlugFromName(force = false) {
  if ((slugTouched.value && !force) || !form.name.trim())
    return

  const source = form.name.trim()
  if (!force && source === lastAutoSlugSource)
    return

  lastAutoSlugSource = source

  const seq = ++slugRequestSeq

  slugSuggesting.value = true
  try {
    const res = await slugApi.suggest({
      source,
      sluggable_type: 'writing_profile',
      sluggable_id: editId.value || null,
      locale: form.language || 'vi',
    })

    if (seq !== slugRequestSeq || (slugTouched.value && !force))
      return

    form.slug = res?.slug || toWritingSlugFallback(source)
    slugAvailable.value = res?.available ?? true
    slugTakenBy.value = res?.taken_by ?? null
  } catch {
    if (seq === slugRequestSeq && (!slugTouched.value || force))
      form.slug = toWritingSlugFallback(source)
  } finally {
    if (seq === slugRequestSeq)
      slugSuggesting.value = false
  }
}

function toggleSuggestedTaxonomy(bucketKey, itemName) {
  const clean = String(itemName || '').trim()
  if (!clean)
    return

  const current = Array.isArray(form[bucketKey]) ? form[bucketKey] : []

  form[bucketKey] = current.includes(clean)
    ? current.filter(item => item !== clean)
    : [...current, clean]
}

function handleNameBlur() {
  suggestSlugFromName(false)
}

function handleSlugInput(val) {
  slugTouched.value = true
  form.slug = val
}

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

function findUrlRowMatchedSample(row) {
  const clean = String(row?.url || '').trim()
  if (!clean || !row?.loadedUrl || clean !== row.loadedUrl)
    return null

  return form.samples.find(s => s.source_type === 'url' && s.source_url === row.loadedUrl) || null
}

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

function addUrlRow() {
  if (!canAddUrlRow.value) {
    snackbar.warning(`Tổng số bài mẫu tối đa là ${maxSamples.value}.`)

    return
  }

  urlRows.value.push({ url: '', loadedUrl: null })
}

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

async function handleExtractUrl() {
  // Đồng bộ các dòng đã xóa trắng URL khỏi form.samples trước khi trích xuất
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

function triggerFileSelect() {
  fileInputRef.value?.click()
}

/*
 * CHỨC NĂNG: Tải xuống file `.txt` cấu trúc mẫu theo loại nội dung đang chọn
 * để người dùng / AI Chrome xuất đúng định dạng cho Agent phân tích.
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

async function handleFileSelect(event) {
  const file = event.target?.files?.[0]
  if (!file)
    return

  if (form.samples.length >= maxSamples.value) {
    snackbar.warning(`Chỉ hỗ trợ tối đa ${maxSamples.value} bài mẫu mỗi hồ sơ.`)
    event.target.value = ''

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
    event.target.value = ''
  }
}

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
  }, POLL_INTERVAL_MS)
}

async function pollAnalysisStatus(taskRunId, attempt = 0) {
  pollController = new AbortController()
  try {
    const res = await store.fetchAnalysisStatus(taskRunId, { signal: pollController.signal })

    if (['queued', 'running'].includes(res.status)) {
      if (attempt >= POLL_MAX_ATTEMPTS) {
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

async function runAgentWorkflow() {
  if (analyzing.value || extractingSource.value)
    return

  analyzeError.value = ''
  analyzeWarnings.value = []

  // Nếu đang có dữ liệu chưa đẩy vào danh sách mẫu ở tab hiện tại -> tự nạp trước khi chạy.
  if (inputSourceTab.value === 'paste' && pasteInputText.value.trim())
    addPasteSampleToQueue()
  else if (inputSourceTab.value === 'url' && hasPendingUrlChanges.value) {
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

async function copySystemPrompt() {
  try {
    await navigator.clipboard.writeText(displayPromptText.value)
    snackbar.success('Đã sao chép System Prompt DNA vào clipboard.')
  } catch {
    snackbar.info('Không thể truy cập clipboard trên trình duyệt này.')
  }
}

async function saveWritingProfile() {
  if (!form.name.trim()) {
    snackbar.warning('Vui lòng nhập Tên Writing Profile.')

    return
  }

  // Nếu người dùng dán văn bản nhưng quên bấm Thêm mẫu -> tự gói kèm luôn khi lưu
  if (form.samples.length === 0 && inputSourceTab.value === 'paste' && pasteInputText.value.trim())
    addPasteSampleToQueue()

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

  if (form.slug.trim())
    payload.slug = form.slug.trim()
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

async function loadExistingProfile(id) {
  if (!id)
    return

  loadingRecord.value = true
  loadError.value = ''
  try {
    const item = await store.fetchProfile(id)

    form.name = item.name || ''
    form.slug = item.slug || ''
    slugTouched.value = Boolean(item.slug)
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
</script>

<template>
  <div>
    <!-- 1. Page Header chuẩn Vuexy (sạch không icon) -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <div class="d-flex align-center gap-2 mb-1">
          <h4 class="text-h4 font-weight-medium mb-0">
            {{ isEditMode ? 'Chỉnh sửa Writing Profile' : 'AI Agent phân tích văn phong' }}
          </h4>
          <VChip
            v-if="isEditMode"
            size="small"
            :color="statusMeta.color"
            variant="tonal"
            class="flex-shrink-0 writing-wrap-chip"
          >
            {{ statusMeta.label }}
          </VChip>
        </div>
        <div class="text-body-1 text-medium-emphasis">
          Tự động đồng bộ và phân tích DNA văn phong, xây dựng hồ sơ Writing Profile bằng hệ agent thông minh.
        </div>
      </div>

      <div class="d-flex gap-3 align-center flex-wrap">
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-arrow-left"
          :to="{ name: 'admin-writing-style-writing-profiles-list' }"
        >
          Danh sách
        </VBtn>

        <VBtn
          v-if="!loadError"
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-eye"
          @click="promptDialog = true"
        >
          Xem Prompt
        </VBtn>

        <VBtn
          v-if="!loadError"
          variant="tonal"
          color="primary"
          prepend-icon="tabler-device-floppy"
          :loading="store.saving"
          :disabled="!canSave || loadingRecord"
          @click="saveWritingProfile"
        >
          Lưu Writing Profile
        </VBtn>

        <VBtn
          v-if="!loadError"
          color="primary"
          prepend-icon="tabler-player-play"
          :loading="analyzing"
          :disabled="loadingRecord"
          @click="runAgentWorkflow"
        >
          Chạy Agent
        </VBtn>
      </div>
    </div>

    <VProgressLinear
      v-if="loadingRecord"
      indeterminate
      color="primary"
      class="mb-4"
    />

    <VAlert
      v-if="analyzeError"
      type="error"
      variant="tonal"
      class="mb-4"
    >
      {{ analyzeError }}
    </VAlert>

    <VCard
      v-if="loadError"
      class="mb-4"
    >
      <VCardText class="d-flex flex-column align-start gap-3">
        <VAlert
          type="error"
          variant="tonal"
          class="w-100 mb-0"
        >
          {{ loadError }}
        </VAlert>
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-arrow-left"
          :to="{ name: 'admin-writing-style-writing-profiles-list' }"
        >
          Quay lại danh sách
        </VBtn>
      </VCardText>
    </VCard>

    <!-- 2. Bố cục 2 cột chính (5/12 Trái + 7/12 Phải) -->
    <VRow v-else>
      <!-- Cột trái: Thiết lập Agent phân tích -->
      <VCol
        cols="12"
        lg="5"
      >
        <VCard>
          <VCardItem>
            <template #prepend>
              <VAvatar
                color="primary"
                variant="tonal"
                rounded
                size="38"
              >
                <VIcon
                  icon="tabler-wand"
                  size="20"
                />
              </VAvatar>
            </template>

            <VCardTitle class="text-subtitle-1 font-weight-medium">
              Thiết lập Agent phân tích
            </VCardTitle>
            <VCardSubtitle class="text-body-2">
              Nhập tên hồ sơ, loại nội dung và nạp 1–{{ maxSamples }} bài mẫu để trích xuất DNA.
            </VCardSubtitle>
          </VCardItem>

          <VCardText>
            <VRow class="mb-4">
              <VCol
                cols="12"
                sm="6"
              >
                <AppTextField
                  v-model="form.name"
                  label="Tên Writing Profile *"
                  placeholder="Nhập tên hồ sơ văn phong..."
                  @blur="handleNameBlur"
                />
              </VCol>

              <VCol
                cols="12"
                sm="6"
              >
                <AppSelect
                  v-model="form.contentType"
                  label="Loại nội dung *"
                  :items="contentTypeOptions"
                  prepend-inner-icon="tabler-file-text"
                />
              </VCol>

              <VCol cols="12">
                <SlugField
                  :model-value="form.slug"
                  sluggable-type="writing_profile"
                  label="Slug URL"
                  placeholder="tu-dong-tao-tu-ten"
                  :suggesting="slugSuggesting"
                  :available="slugAvailable"
                  :taken-by="slugTakenBy"
                  @update:model-value="handleSlugInput"
                  @request-suggest="suggestSlugFromName(true)"
                />
              </VCol>

              <VCol
                cols="12"
                :sm="textModelOptions.length ? 6 : 12"
              >
                <AppSelect
                  v-model="form.language"
                  label="Ngôn ngữ"
                  :items="languageOptions"
                />
              </VCol>

              <VCol
                v-if="textModelOptions.length"
                cols="12"
                sm="6"
              >
                <AppSelect
                  v-model="form.aiModelId"
                  label="Model AI giải mã"
                  :items="textModelOptions"
                  clearable
                  placeholder="Mặc định Agent"
                />
              </VCol>

              <VCol cols="12">
                <AppTextarea
                  v-model="form.description"
                  label="Mô tả ngắn"
                  placeholder="Mục đích hoặc ghi chú sử dụng hồ sơ..."
                  rows="2"
                />
              </VCol>

              <VCol
                cols="12"
                sm="6"
              >
                <TaxonomyField
                  v-model="form.categoryIds"
                  type="category"
                  scope="writing_profile"
                  label="Danh mục"
                  class="writing-wrap-select-chips"
                />

                <div
                  v-if="form.dna?.category_suggestions?.length"
                  class="mt-3"
                >
                  <div class="text-caption text-medium-emphasis mb-1">
                    Gợi ý danh mục từ AI (bấm để gắn kèm khi lưu):
                  </div>
                  <div class="d-flex flex-wrap gap-2">
                    <VChip
                      v-for="cat in form.dna.category_suggestions"
                      :key="cat"
                      size="small"
                      :color="form.newCategories.includes(cat) ? 'primary' : 'info'"
                      :variant="form.newCategories.includes(cat) ? 'flat' : 'tonal'"
                      class="cursor-pointer writing-wrap-chip"
                      @click="toggleSuggestedTaxonomy('newCategories', cat)"
                    >
                      <VIcon
                        :icon="form.newCategories.includes(cat) ? 'tabler-check' : 'tabler-sparkles'"
                        size="14"
                        class="me-1 flex-shrink-0"
                      />
                      {{ cat }}
                    </VChip>
                  </div>
                </div>
              </VCol>

              <VCol
                cols="12"
                sm="6"
              >
                <TaxonomyField
                  v-model="form.tagIds"
                  type="tag"
                  scope="writing_profile"
                  label="Thẻ (Tags — gõ tên mới + Enter để tạo nhanh)"
                  allow-create
                  class="writing-wrap-select-chips"
                />

                <div
                  v-if="form.dna?.tag_suggestions?.length"
                  class="mt-3"
                >
                  <div class="text-caption text-medium-emphasis mb-1">
                    Gợi ý thẻ từ AI (bấm để gắn kèm khi lưu):
                  </div>
                  <div class="d-flex flex-wrap gap-2">
                    <VChip
                      v-for="tag in form.dna.tag_suggestions"
                      :key="tag"
                      size="small"
                      :color="form.newTags.includes(tag) ? 'primary' : 'info'"
                      :variant="form.newTags.includes(tag) ? 'flat' : 'tonal'"
                      class="cursor-pointer writing-wrap-chip"
                      @click="toggleSuggestedTaxonomy('newTags', tag)"
                    >
                      <VIcon
                        :icon="form.newTags.includes(tag) ? 'tabler-check' : 'tabler-sparkles'"
                        size="14"
                        class="me-1 flex-shrink-0"
                      />
                      {{ tag }}
                    </VChip>
                  </div>
                </div>
              </VCol>

              <VCol cols="12">
                <div class="d-flex flex-wrap gap-4">
                  <VSwitch
                    v-model="form.isActive"
                    label="Bật sử dụng"
                    color="primary"
                    hide-details
                  />
                  <VSwitch
                    v-model="form.isDefault"
                    label="Mặc định"
                    color="primary"
                    hide-details
                  />
                </div>
              </VCol>
            </VRow>

            <!-- 3 Tabs nguồn dữ liệu -->
            <VTabs
              v-model="inputSourceTab"
              show-arrows
            >
              <VTab value="paste">
                <VIcon
                  icon="tabler-clipboard-text"
                  size="18"
                  class="me-2"
                />
                Dán nội dung
              </VTab>
              <VTab value="url">
                <VIcon
                  icon="tabler-link"
                  size="18"
                  class="me-2"
                />
                Từ URL
              </VTab>
              <VTab value="file">
                <VIcon
                  icon="tabler-file-upload"
                  size="18"
                  class="me-2"
                />
                Từ File
              </VTab>
            </VTabs>

            <VDivider class="my-4" />

            <VWindow v-model="inputSourceTab">
              <!-- Tab 1: Dán nội dung -->
              <VWindowItem value="paste">
                <div class="border rounded pa-4">
                  <AppTextField
                    v-model="pasteLabel"
                    label="Nhãn bài mẫu (tùy chọn)"
                    placeholder="vd: Bài bán hàng gần nhất..."
                    density="compact"
                    class="mb-3"
                  />

                  <AppTextarea
                    v-model="pasteInputText"
                    label="Nội dung mẫu phân tích"
                    placeholder="Dán hoặc nhập nội dung mẫu (giữ nguyên xuống dòng, gạch đầu dòng) để agent phân tích văn phong..."
                    rows="5"
                    class="mb-4"
                  />

                  <div class="d-flex justify-space-between align-center flex-wrap gap-2">
                    <span class="text-caption text-medium-emphasis">
                      Số từ: {{ pasteWordCount }}
                    </span>

                    <div class="d-flex gap-2">
                      <VBtn
                        variant="tonal"
                        color="secondary"
                        prepend-icon="tabler-plus"
                        @click="addPasteSampleToQueue"
                      >
                        Thêm mẫu
                      </VBtn>

                      <VBtn
                        color="primary"
                        prepend-icon="tabler-player-play"
                        :loading="analyzing"
                        @click="runAgentWorkflow"
                      >
                        Khởi chạy agent
                      </VBtn>
                    </div>
                  </div>
                </div>
              </VWindowItem>

              <!-- Tab 2: Từ URL (nhiều đường dẫn + nút Thêm đường dẫn) -->
              <VWindowItem value="url">
                <div class="border rounded pa-4">
                  <div class="d-flex justify-space-between align-center gap-2 mb-3">
                    <span class="text-caption text-medium-emphasis">
                      Nhập tối đa {{ maxUrlRows }} đường dẫn bài viết mẫu ({{ urlRows.length }}/{{ maxUrlRows }})
                    </span>

                    <VBtn
                      size="x-small"
                      variant="tonal"
                      color="primary"
                      prepend-icon="tabler-plus"
                      :disabled="!canAddUrlRow || extractingSource"
                      @click="addUrlRow"
                    >
                      Thêm đường dẫn
                    </VBtn>
                  </div>

                  <div class="d-flex flex-column gap-3 mb-4">
                    <div
                      v-for="(row, uIdx) in urlRows"
                      :key="uIdx"
                      class="d-flex align-end gap-2"
                    >
                      <AppTextField
                        v-model="row.url"
                        :label="urlRows.length > 1 ? `Đường dẫn bài viết mẫu #${uIdx + 1}` : 'Đường dẫn bài viết mẫu'"
                        placeholder="https://example.com/bai-viet-mau"
                        prepend-inner-icon="tabler-world"
                        class="flex-grow-1"
                      >
                        <template
                          v-if="findUrlRowMatchedSample(row)"
                          #append-inner
                        >
                          <VChip
                            size="x-small"
                            color="success"
                            variant="tonal"
                            prepend-icon="tabler-check"
                            class="flex-shrink-0"
                          >
                            {{ findUrlRowMatchedSample(row).word_count || 0 }} từ
                          </VChip>
                        </template>
                      </AppTextField>

                      <IconBtn
                        v-if="urlRows.length > 1 || row.url.trim() || row.loadedUrl"
                        size="small"
                        color="error"
                        variant="text"
                        aria-label="Xóa đường dẫn"
                        class="mb-1 flex-shrink-0"
                        @click="removeUrlRow(uIdx)"
                      >
                        <VIcon
                          icon="tabler-x"
                          size="18"
                        />
                      </IconBtn>
                    </div>
                  </div>

                  <div class="d-flex justify-end flex-wrap gap-2">
                    <VBtn
                      variant="tonal"
                      color="secondary"
                      prepend-icon="tabler-download"
                      :loading="extractingSource"
                      @click="handleExtractUrl"
                    >
                      Quét URL
                    </VBtn>
                    <VBtn
                      color="primary"
                      prepend-icon="tabler-player-play"
                      :loading="analyzing || extractingSource"
                      @click="runAgentWorkflow"
                    >
                      Quét URL &amp; Chạy Agent
                    </VBtn>
                  </div>
                </div>
              </VWindowItem>

              <!-- Tab 3: Từ File -->
              <VWindowItem value="file">
                <input
                  ref="fileInputRef"
                  type="file"
                  accept=".docx,.txt,.md,.markdown"
                  class="d-none"
                  @change="handleFileSelect"
                >
                <div
                  class="upload-dropzone rounded pa-6 text-center cursor-pointer"
                  @click="triggerFileSelect"
                >
                  <VProgressCircular
                    v-if="extractingSource"
                    indeterminate
                    color="primary"
                    class="mb-2"
                  />
                  <VAvatar
                    v-else
                    color="primary"
                    variant="tonal"
                    size="48"
                    rounded
                    class="mb-3"
                  >
                    <VIcon
                      icon="tabler-cloud-upload"
                      size="24"
                    />
                  </VAvatar>

                  <div class="text-body-1 font-weight-medium mb-1">
                    {{ selectedFileName || 'Tải lên tệp bài viết mẫu (.DOCX, .TXT, .MD)' }}
                  </div>
                  <div class="text-caption text-medium-emphasis">
                    Bấm để chọn tệp mẫu — hệ thống tự trích văn bản sạch vào danh sách mẫu
                  </div>
                </div>

                <div
                  v-if="sampleTemplate"
                  class="mt-3 border rounded pa-3 d-flex flex-wrap align-center justify-space-between gap-3"
                >
                  <div class="text-caption text-medium-emphasis">
                    Tải file cấu trúc chuẩn (.txt) cho loại <strong>{{ sampleTemplate.label }}</strong> để AI kết xuất dữ liệu đúng mẫu.
                  </div>

                  <VBtn
                    variant="tonal"
                    color="primary"
                    size="small"
                    prepend-icon="tabler-download"
                    @click.stop="downloadSampleTemplate"
                  >
                    Tải file mẫu .txt
                  </VBtn>
                </div>
              </VWindowItem>
            </VWindow>

            <!-- Danh sách bài mẫu đã nạp -->
            <div
              v-if="form.samples.length"
              class="mt-4"
            >
              <div class="d-flex justify-space-between align-center mb-2">
                <span class="text-caption font-weight-semibold text-medium-emphasis">
                  Bài mẫu đã nạp ({{ form.samples.length }}/{{ maxSamples }})
                </span>
                <span class="text-caption text-medium-emphasis">
                  Tổng: {{ totalQueuedWords }} từ
                </span>
              </div>

              <div class="d-flex flex-column gap-2">
                <div
                  v-for="(sample, idx) in form.samples"
                  :key="idx"
                  class="border rounded pa-2 d-flex justify-space-between align-center gap-2"
                >
                  <div
                    class="d-flex align-center gap-2 flex-grow-1 overflow-hidden"
                    style="min-inline-size: 0;"
                  >
                    <VChip
                      size="x-small"
                      color="primary"
                      variant="tonal"
                      class="flex-shrink-0"
                    >
                      {{ sample.source_type }}
                    </VChip>
                    <span class="text-body-2 text-truncate">
                      {{ sample.source_label || `Mẫu #${idx + 1}` }}
                    </span>
                  </div>

                  <div class="d-flex align-center gap-2 flex-shrink-0">
                    <span class="text-caption text-medium-emphasis">
                      {{ sample.word_count || 0 }} từ
                    </span>
                    <IconBtn
                      size="x-small"
                      color="error"
                      aria-label="Xóa mẫu"
                      @click="removeSample(idx)"
                    >
                      <VIcon
                        icon="tabler-x"
                        size="15"
                      />
                    </IconBtn>
                  </div>
                </div>
              </div>
            </div>
          </VCardText>
        </VCard>
      </VCol>

      <!-- Cột phải: Thông tin văn phong (Writing Profile) 9 tabs nối data thật -->
      <VCol
        cols="12"
        lg="7"
      >
        <WritingProfileResultCard
          v-model:overrides="form.overrides"
          :dna="form.dna"
          :metrics="form.metrics"
          :blueprint="activeBlueprint"
          :profile-name="form.name"
          :content-type-label="selectedContentTypeLabel"
          :warnings="analyzeWarnings"
          :analyzing="analyzing"
        />
      </VCol>
    </VRow>

    <!-- Dialog xem System Prompt DNA (chuẩn AppDialogLayout 3 vùng) -->
    <VDialog
      v-model="promptDialog"
      max-width="680"
      scrollable
    >
      <AppDialogLayout
        :title="isUsingStaticPrompt ? 'System Prompt DNA — Mẫu xem trước' : `System Prompt DNA — ${form.name || 'Writing Profile'}`"
        :subtitle="isUsingStaticPrompt ? 'Hiển thị mẫu tĩnh minh họa trước khi chạy AI Agent' : 'Chuỗi hướng dẫn hệ thống biên dịch tự động từ 7 trục DNA'"
        @close="promptDialog = false"
      >
        <div class="pa-6">
          <div class="border rounded pa-4 prompt-code-box text-body-2 bg-var-theme-background">
            {{ displayPromptText }}
          </div>
        </div>

        <template #footer>
          <VCardActions class="justify-end px-6 py-3">
            <VBtn
              variant="tonal"
              color="secondary"
              prepend-icon="tabler-copy"
              @click="copySystemPrompt"
            >
              Sao chép
            </VBtn>
            <VBtn
              color="primary"
              @click="promptDialog = false"
            >
              Đóng
            </VBtn>
          </VCardActions>
        </template>
      </AppDialogLayout>
    </VDialog>
  </div>
</template>

<style scoped>
.upload-dropzone {
  border: 1px dashed rgba(var(--v-theme-primary), 0.45);
  background: rgba(var(--v-theme-primary), 0.04);
}

.prompt-code-box {
  white-space: pre-wrap;
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
}
</style>
