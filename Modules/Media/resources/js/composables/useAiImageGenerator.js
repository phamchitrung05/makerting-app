/**
 * =====================================================================
 * CHỨC NĂNG FILE: Composable điều phối state, API & polling cho AiGenerateImageDialog.
 * =====================================================================
 * Đóng gói nạp danh sách model tạo ảnh, gợi ý prompt từ mô tả/ảnh tham chiếu,
 * kéo thả & validate ảnh tham chiếu cục bộ, gửi job tạo ảnh + polling trạng thái,
 * lưu ảnh preview vào thư viện Media và tải file về máy.
 *
 * INPUT: `{ props, emit, isOpen, onFocusPrompt }`
 * OUTPUT: state reactive, computed và các action điều khiển 2 cột cấu hình/kết quả.
 * =====================================================================
 */
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import {
  MEDIA_AI_FALLBACK_ASPECT_RATIOS,
  MEDIA_AI_VISUAL_STYLES,
} from '../data/mediaAiStaticData'
import { mediaApi } from '../services/mediaApi'

const MAX_REFERENCE_IMAGE_BYTES = 10 * 1024 * 1024
const ALLOWED_REFERENCE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'avif', 'gif', 'bmp']
const POLL_INTERVAL_MS = 1500
const MAX_POLL_ATTEMPTS = 240
const MAX_POLL_ERRORS = 3

function pickDefaultModelId(models, preferredId) {
  if (!Array.isArray(models) || models.length === 0)
    return null

  if (preferredId !== null && preferredId !== undefined && models.some(m => m.id === preferredId))
    return preferredId

  return models[0].id
}

function formatFileSize(bytes) {
  if (!bytes || bytes <= 0)
    return '0 KB'
  if (bytes < 1024 * 1024)
    return `${Math.max(1, Math.round(bytes / 1024))} KB`

  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`
}

function toRequestBody(fields, refImage) {
  if (!refImage?.file)
    return fields

  const form = new FormData()
  for (const [k, v] of Object.entries(fields)) {
    if (v !== undefined && v !== null && v !== '')
      form.append(k, String(v))
  }
  form.append('reference_image', refImage.file, refImage.name || 'reference.png')

  return form
}

function triggerDownload(item) {
  if (!item?.download_url || typeof document === 'undefined')
    return

  const link = document.createElement('a')

  link.href = item.download_url
  link.rel = 'noopener'
  link.download = `ai-image-${item.preview_id.slice(0, 8)}.png`
  document.body.appendChild(link)
  link.click()
  document.body.removeChild(link)
}

export function useAiImageGenerator({ props, emit, isOpen, onFocusPrompt }) {
  const snackbar = useSnackbar()

  const aspectRatios = ref([...MEDIA_AI_FALLBACK_ASPECT_RATIOS])
  const promptText = ref('')
  const aiPromptText = ref('')
  const promptError = ref('')

  const referenceImage = ref(null)
  const referenceError = ref('')

  const selectedRatio = ref('1:1')
  const selectedStyle = ref('watercolor')
  const batchCount = ref(4)

  const aiModels = ref([])
  const defaultModelId = ref(null)
  const selectedModel = ref(null)
  const modelsLoading = ref(false)
  const modelsLoaded = ref(false)
  const modelsLoadError = ref('')

  const resultViewMode = ref('grid')
  const selectedResultId = ref(null)
  const isSuggestingPrompt = ref(false)
  const isGenerating = ref(false)
  const isSaving = ref(false)
  const jobTotal = ref(0)
  const jobCompleted = ref(0)
  const generatedResults = ref([])

  let pollTimer = null
  let generationSeq = 0
  let suggestSeq = 0
  let keepSnackbarOnClose = false

  const modelSelectOptions = computed(() => aiModels.value.map(model => ({
    title: model.provider_name
      ? `${model.label || model.name} (${model.provider_name})`
      : (model.label || model.name),
    value: model.id,
  })))

  const hasNoAvailableModel = computed(() => (
    modelsLoaded.value
    && !modelsLoading.value
    && !modelsLoadError.value
    && aiModels.value.length === 0
  ))

  const currentResolutionText = computed(() => {
    const found = aspectRatios.value.find(item => item.value === selectedRatio.value)

    return found?.res || '1024 x 1024 px'
  })

  const selectedModelTitle = computed(() => {
    const found = aiModels.value.find(item => item.id === selectedModel.value)

    return found ? (found.label || found.name) : 'Mặc định hệ thống'
  })

  const selectedResult = computed(() => (
    generatedResults.value.find(item => item.preview_id === selectedResultId.value) || null
  ))

  const pendingSlotsCount = computed(() => {
    if (!isGenerating.value)
      return 0

    return Math.max(0, jobTotal.value - generatedResults.value.length)
  })

  const resultHeaderSubtitle = computed(() => {
    if (isGenerating.value)
      return `Đang tạo ${jobCompleted.value}/${jobTotal.value || batchCount.value} ảnh • ${currentResolutionText.value}`
    if (generatedResults.value.length > 0)
      return `${generatedResults.value.length} ảnh được tạo • ${currentResolutionText.value}`

    return `Chưa tạo ảnh • ${currentResolutionText.value}`
  })

  const isBusy = computed(() => isGenerating.value || isSaving.value || isSuggestingPrompt.value)

  const referenceImageMetaText = computed(() => {
    if (!referenceImage.value)
      return ''

    const parts = []
    if (referenceImage.value.width && referenceImage.value.height)
      parts.push(`${referenceImage.value.width} × ${referenceImage.value.height} px`)
    if (referenceImage.value.size)
      parts.push(formatFileSize(referenceImage.value.size))

    return parts.join(' • ')
  })

  function revokeReferencePreviewUrl() {
    const url = referenceImage.value?.previewUrl
    if (url && typeof URL !== 'undefined')
      URL.revokeObjectURL(url)
  }

  function stopPolling() {
    if (pollTimer !== null) {
      clearTimeout(pollTimer)
      pollTimer = null
    }
  }

  function clearReferenceImage() {
    revokeReferencePreviewUrl()
    referenceImage.value = null
    referenceError.value = ''
  }

  function setReferenceImage(file) {
    if (!file)
      return

    const dotIdx = file.name.lastIndexOf('.')
    const ext = dotIdx >= 0 ? file.name.slice(dotIdx + 1).toLowerCase() : ''

    if (!ALLOWED_REFERENCE_EXTENSIONS.includes(ext)) {
      referenceError.value = 'Định dạng chưa hỗ trợ. Vui lòng chọn ảnh JPG, PNG, WEBP, AVIF hoặc GIF.'

      return
    }

    if (file.size <= 0 || file.size > MAX_REFERENCE_IMAGE_BYTES) {
      referenceError.value = 'Ảnh tham chiếu phải lớn hơn 0 byte và không vượt quá 10 MB.'

      return
    }

    revokeReferencePreviewUrl()
    referenceError.value = ''

    const previewUrl = URL.createObjectURL(file)

    referenceImage.value = {
      name: file.name,
      size: file.size,
      type: file.type,
      width: null,
      height: null,
      previewUrl,
      file,
    }

    const probe = new Image()

    probe.onload = () => {
      if (referenceImage.value?.previewUrl === previewUrl) {
        referenceImage.value = {
          ...referenceImage.value,
          width: probe.naturalWidth || null,
          height: probe.naturalHeight || null,
        }
      }
    }
    probe.src = previewUrl
  }

  async function loadAiModels({ force = false } = {}) {
    if (modelsLoading.value)
      return
    if (modelsLoaded.value && !force && !modelsLoadError.value)
      return

    modelsLoading.value = true
    modelsLoadError.value = ''

    try {
      const data = await mediaApi.aiImageModels()
      const list = Array.isArray(data?.models) ? data.models : []

      const ratioList = Array.isArray(data?.aspect_ratios)
        ? data.aspect_ratios
          .filter(item => item && typeof item.value === 'string' && item.value.trim() !== '')
          .map(item => ({
            value: item.value.trim(),
            label: item.label || item.value.trim(),
            res: item.res || '',
            boxWidth: Number(item.box_width ?? item.boxWidth ?? 16) || 16, // eslint-disable-line camelcase
            boxHeight: Number(item.box_height ?? item.boxHeight ?? 16) || 16, // eslint-disable-line camelcase
          }))
        : []

      if (ratioList.length > 0) {
        aspectRatios.value = ratioList
        if (props.initialAspectRatio && ratioList.some(r => r.value === props.initialAspectRatio))
          selectedRatio.value = props.initialAspectRatio
        else if (!ratioList.some(r => r.value === selectedRatio.value))
          selectedRatio.value = ratioList[0].value
      }

      aiModels.value = list
      defaultModelId.value = data?.default_model_id ?? null
      selectedModel.value = pickDefaultModelId(
        list,
        selectedModel.value ?? defaultModelId.value,
      )
      modelsLoaded.value = true
    } catch (err) {
      modelsLoadError.value = firstErrorMessage(err) || 'Không tải được danh sách model AI tạo ảnh.'
    } finally {
      modelsLoading.value = false
    }
  }

  async function suggestPromptFromAi() {
    if (isBusy.value)
      return

    snackbar.hide()

    const cleanDescription = promptText.value.trim()
    const refImage = referenceImage.value

    if (!cleanDescription && !refImage?.file) {
      snackbar.warning('Vui lòng nhập mô tả hình ảnh hoặc tải lên ảnh tham chiếu trước khi bấm Gợi ý prompt.')

      return
    }

    const reqSeq = ++suggestSeq

    isSuggestingPrompt.value = true

    try {
      const body = toRequestBody({
        description: cleanDescription || null,
        style: selectedStyle.value,
        aspect_ratio: selectedRatio.value, // eslint-disable-line camelcase
      }, refImage)

      const result = await mediaApi.suggestAiImagePrompt(body)

      if (reqSeq !== suggestSeq || !isOpen.value)
        return

      if (result?.prompt) {
        aiPromptText.value = result.prompt
        promptError.value = ''
        onFocusPrompt?.()
        snackbar.success(
          refImage?.file
            ? 'AI đã phân tích mô tả và ảnh tham chiếu để tạo prompt gợi ý.'
            : 'AI đã gợi ý prompt chi tiết từ mô tả của bạn.',
        )
      }
    } catch (err) {
      if (reqSeq !== suggestSeq || !isOpen.value)
        return

      snackbar.fromError(err, 'Không thể gợi ý prompt từ AI.')
    } finally {
      if (reqSeq === suggestSeq)
        isSuggestingPrompt.value = false
    }
  }

  function onPromptUpdate(val) {
    aiPromptText.value = val ?? ''
    if (promptError.value && String(val ?? '').trim())
      promptError.value = ''
  }

  function applyJobSnapshot(job, modelTitleSnapshot, resolutionSnapshot) {
    const previousMap = new Map(generatedResults.value.map(item => [item.preview_id, item]))
    const incoming = Array.isArray(job?.results) ? job.results : []

    jobTotal.value = Number(job?.total) || batchCount.value
    jobCompleted.value = Number(job?.completed) || incoming.length

    generatedResults.value = incoming.map(item => {
      const prev = previousMap.get(item.preview_id)

      return {
        ...item,
        liked: prev?.liked ?? false,
        savedAssetId: item.saved_asset_id ?? prev?.savedAssetId ?? null,
        modelName: prev?.modelName || modelTitleSnapshot,
        resolutionText: (item.width && item.height)
          ? `${item.width} × ${item.height} px`
          : resolutionSnapshot,
      }
    })

    if (generatedResults.value.length > 0) {
      const stillExists = generatedResults.value.some(item => item.preview_id === selectedResultId.value)
      if (!stillExists)
        selectedResultId.value = generatedResults.value[0].preview_id
    }
  }

  function notifyJobFailed(job) {
    if (!isOpen.value)
      return

    if (generatedResults.value.length > 0 && job?.error_code === 'partial_generation') {
      snackbar.warning(job.error || 'AI chỉ tạo được một phần số ảnh yêu cầu.')

      return
    }

    snackbar.error(job?.error || 'Quá trình tạo ảnh AI thất bại. Vui lòng thử lại.')
  }

  async function pollJobStatus(jobId, runSeq, modelTitleSnapshot, resolutionSnapshot, attempt = 0, consecutiveErrors = 0) {
    if (runSeq !== generationSeq)
      return

    try {
      const job = await mediaApi.aiImageJobStatus(jobId)
      if (runSeq !== generationSeq)
        return

      applyJobSnapshot(job, modelTitleSnapshot, resolutionSnapshot)

      if (job.status === 'ready') {
        isGenerating.value = false
        stopPolling()
        if (isOpen.value)
          snackbar.success(`Đã tạo xong ${generatedResults.value.length} ảnh preview.`)

        return
      }

      if (job.status === 'failed') {
        isGenerating.value = false
        stopPolling()
        notifyJobFailed(job)

        return
      }

      if (attempt >= MAX_POLL_ATTEMPTS) {
        isGenerating.value = false
        stopPolling()
        if (isOpen.value)
          snackbar.error('Hết thời gian chờ AI xử lý. Vui lòng kiểm tra queue worker hoặc thử tạo lại.')

        return
      }

      pollTimer = setTimeout(() => {
        pollJobStatus(jobId, runSeq, modelTitleSnapshot, resolutionSnapshot, attempt + 1, 0)
      }, POLL_INTERVAL_MS)
    } catch (err) {
      if (runSeq !== generationSeq)
        return

      const status = Number(err?.status ?? err?.response?.status ?? 0)
      const isTerminalStatus = status === 401 || status === 403 || status === 404
      const nextErrors = consecutiveErrors + 1

      if (!isTerminalStatus && nextErrors < MAX_POLL_ERRORS && attempt < MAX_POLL_ATTEMPTS) {
        pollTimer = setTimeout(() => {
          pollJobStatus(jobId, runSeq, modelTitleSnapshot, resolutionSnapshot, attempt + 1, nextErrors)
        }, POLL_INTERVAL_MS)

        return
      }

      isGenerating.value = false
      stopPolling()
      if (isOpen.value)
        snackbar.fromError(err, 'Không thể kiểm tra tiến độ tạo ảnh AI.')
    }
  }

  async function generateImages() {
    if (isBusy.value)
      return

    snackbar.hide()

    const cleanPrompt = aiPromptText.value.trim()

    if (!cleanPrompt) {
      promptError.value = 'Vui lòng nhập prompt mô tả hình ảnh cần tạo.'
      onFocusPrompt?.()

      return
    }

    promptError.value = ''

    if (hasNoAvailableModel.value) {
      snackbar.warning('Chưa có model AI tạo ảnh nào đang bật trong CoreAi.')

      return
    }

    stopPolling()

    const runSeq = ++generationSeq
    const modelTitleSnapshot = selectedModelTitle.value
    const resolutionSnapshot = currentResolutionText.value

    isGenerating.value = true
    jobTotal.value = batchCount.value
    jobCompleted.value = 0
    generatedResults.value = []
    selectedResultId.value = null

    try {
      const body = toRequestBody({
        prompt: cleanPrompt,
        description: promptText.value.trim() || null,
        style: selectedStyle.value || null,
        aspect_ratio: selectedRatio.value, // eslint-disable-line camelcase
        ai_model_id: selectedModel.value || null, // eslint-disable-line camelcase
        count: batchCount.value,
      }, referenceImage.value)

      const job = await mediaApi.generateAiImages(body)

      if (runSeq !== generationSeq)
        return

      applyJobSnapshot(job, modelTitleSnapshot, resolutionSnapshot)

      if (job.status === 'ready') {
        isGenerating.value = false
        if (isOpen.value)
          snackbar.success(`Đã tạo xong ${generatedResults.value.length} ảnh preview.`)

        return
      }

      if (job.status === 'failed') {
        isGenerating.value = false
        notifyJobFailed(job)

        return
      }

      pollTimer = setTimeout(() => {
        pollJobStatus(job.job_id, runSeq, modelTitleSnapshot, resolutionSnapshot, 1, 0)
      }, POLL_INTERVAL_MS)
    } catch (err) {
      if (runSeq !== generationSeq)
        return

      isGenerating.value = false
      if (isOpen.value)
        snackbar.fromError(err, 'Không thể gửi yêu cầu tạo ảnh AI.')
    }
  }

  function buildSaveTitle() {
    const raw = (promptText.value || aiPromptText.value || 'Ảnh AI tạo').replace(/\s+/g, ' ').trim()

    return raw.length > 120 ? raw.slice(0, 120) : raw
  }

  async function saveToLibrary() {
    const target = selectedResult.value
    if (!target || isBusy.value)
      return

    if (target.savedAssetId) {
      snackbar.info('Ảnh này đã được lưu vào thư viện trước đó.')

      return
    }

    isSaving.value = true
    snackbar.hide()

    try {
      const title = buildSaveTitle()

      const asset = await mediaApi.saveAiImage({
        preview_id: target.preview_id, // eslint-disable-line camelcase
        folder: props.folder || 'root',
        title,
        alt_text: title, // eslint-disable-line camelcase
        description: promptText.value.trim() || null,
        style: selectedStyle.value || null,
      })

      target.savedAssetId = asset.id
      keepSnackbarOnClose = true
      if (isOpen.value)
        snackbar.success(`Đã lưu "${asset.title}" vào thư viện Media.`)
      emit('saved', asset)
    } catch (err) {
      if (isOpen.value)
        snackbar.fromError(err, 'Lưu ảnh vào thư viện thất bại.')
    } finally {
      isSaving.value = false
    }
  }

  function downloadSelected() {
    if (!selectedResult.value || isBusy.value)
      return

    triggerDownload(selectedResult.value)
  }

  function downloadItem(item) {
    if (!item || isBusy.value)
      return

    selectedResultId.value = item.preview_id
    triggerDownload(item)
  }

  function toggleLike(item) {
    item.liked = !item.liked
  }

  function closeDialog() {
    if (!isBusy.value)
      isOpen.value = false
  }

  function resetAfterLeave() {
    generationSeq += 1
    suggestSeq += 1
    stopPolling()
    clearReferenceImage()
    isSuggestingPrompt.value = false
    isGenerating.value = false
    isSaving.value = false
    jobTotal.value = 0
    jobCompleted.value = 0
    promptText.value = ''
    aiPromptText.value = ''
    promptError.value = ''
    selectedRatio.value = aspectRatios.value[0]?.value || '1:1'
    selectedStyle.value = 'watercolor'
    selectedModel.value = pickDefaultModelId(aiModels.value, defaultModelId.value)
    batchCount.value = 4
    resultViewMode.value = 'grid'
    selectedResultId.value = null
    generatedResults.value = []
  }

  watch(isOpen, open => {
    if (open) {
      keepSnackbarOnClose = false
      if (props.initialPrompt && !aiPromptText.value.trim())
        aiPromptText.value = props.initialPrompt
      if (props.initialStyle && MEDIA_AI_VISUAL_STYLES.some(s => s.value === props.initialStyle))
        selectedStyle.value = props.initialStyle
      if (props.initialAspectRatio && aspectRatios.value.some(r => r.value === props.initialAspectRatio))
        selectedRatio.value = props.initialAspectRatio

      loadAiModels()
    }
    else {
      generationSeq += 1
      suggestSeq += 1
      isSuggestingPrompt.value = false
      stopPolling()
      if (!keepSnackbarOnClose)
        snackbar.hide()
      keepSnackbarOnClose = false
    }
  })

  onBeforeUnmount(() => {
    generationSeq += 1
    suggestSeq += 1
    stopPolling()
    if (isOpen.value)
      snackbar.hide()
    revokeReferencePreviewUrl()
  })

  return {
    aspectRatios,
    promptText,
    aiPromptText,
    promptError,
    referenceImage,
    referenceError,
    referenceImageMetaText,
    selectedRatio,
    selectedStyle,
    batchCount,
    selectedModel,
    modelSelectOptions,
    modelsLoading,
    modelsLoadError,
    hasNoAvailableModel,
    currentResolutionText,
    selectedModelTitle,
    resultViewMode,
    selectedResultId,
    selectedResult,
    isSuggestingPrompt,
    isGenerating,
    isSaving,
    isBusy,
    pendingSlotsCount,
    resultHeaderSubtitle,
    generatedResults,
    loadAiModels,
    setReferenceImage,
    clearReferenceImage,
    suggestPromptFromAi,
    onPromptUpdate,
    generateImages,
    saveToLibrary,
    downloadSelected,
    downloadItem,
    toggleLike,
    closeDialog,
    resetAfterLeave,
  }
}
