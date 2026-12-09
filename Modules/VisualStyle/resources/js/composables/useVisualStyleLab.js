/*
 * =====================================================================
 * CHỨC NĂNG FILE: Composable quản lý trạng thái và vòng đời polling
 * của "Phòng thử DNA" trong `VisualStyleDetailDialog.vue`.
 * =====================================================================
 *
 * Tuân thủ `docs/architecture/FRONTEND_FOLDER_NAMING_STANDARD.md`:
 * - Tách toàn bộ state thử nghiệm DNA, đa tác vụ polling TaskCenter
 *   (`AbortController` + `setTimeout`), lịch sử phiên theo `styleId`
 *   và tiện ích copy clipboard khỏi dialog shell.
 *
 * CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
 * - Computed: isUsable, hasReferenceImage, aspectRatioItems, imageModelItems,
 *   shotItems, currentStyleHistory, activeGenerated, hasPendingLabRuns,
 *   latestPendingStatus, canRunLab, labBriefPreview.
 * - Functions: updateLabField, stopTaskPolling, removePendingRun,
 *   stopAllLabPolling, resetLabForm, initLabDefaults, resetLabStateOnLeave,
 *   handleTriggerLab, selectHistoryRun, copyText.
 * - Watchers: isOpen (tải options), styleItem.id (reset phiên thử),
 *   default_image_model_id (gán model mặc định), onUnmounted (cleanup polling).
 *
 * INPUT/OUTPUT CỦA COMPOSABLE (tổng thể):
 * - INPUT : `{ styleItem, aspectRatios, isOpen, onStyleSwitch }`.
 * - OUTPUT: state, computed và action phục vụ `VisualStyleDetailDialog`
 *   và `VisualStyleDetailLabTab`.
 * =====================================================================
 */

/* eslint-disable camelcase */
import { computed, onUnmounted, reactive, ref, toValue, watch } from 'vue'
import { useTaskCenterStore } from '@modules/TaskCenter/resources/js/stores/taskCenter'
import { useSnackbar } from '@/composables/useSnackbar'
import { useVisualStyleStore } from '../stores/visualStyle'

const LAB_POLL_INTERVAL_MS = 2000
const LAB_POLL_MAX_ATTEMPTS = 120

/**
 * CHỨC NĂNG: Trích thông báo lỗi thân thiện từ ngoại lệ `$api`.
 */
function resolveApiErrorMessage(err, fallback = 'Không thể thực hiện yêu cầu.') {
  const data = err?.data || err?.response?._data || {}
  if (data?.errors && typeof data.errors === 'object') {
    const first = Object.values(data.errors).flat().find(Boolean)
    if (first)
      return String(first)
  }

  return data?.message || err?.message || fallback
}

export function useVisualStyleLab({ styleItem, aspectRatios, isOpen, onStyleSwitch } = {}) {
  const snackbar = useSnackbar()
  const store = useVisualStyleStore()
  const taskCenterStore = useTaskCenterStore()

  const currentStyleItem = computed(() => toValue(styleItem) || null)

  const fallbackAspectRatios = computed(() => {
    const list = toValue(aspectRatios)

    return Array.isArray(list) && list.length ? list : ['1:1', '4:3', '3:4', '16:9', '9:16']
  })

  const labForm = reactive({
    subject: '',
    aspectRatio: '16:9',
    aiModelId: null,
    shotCode: null,
    useReference: true,
    instructions: '',
  })

  const labSubmitting = ref(false)
  const pendingLabRuns = ref([])
  const labError = ref('')
  const labWarning = ref('')
  const labResult = ref(null)
  const labHistoryByStyle = reactive({})

  const pollTimersByTask = new Map()
  const pollControllersByTask = new Map()

  const isUsable = computed(() => {
    const validStatus = ['analyzed', 'active'].includes(String(currentStyleItem.value?.status || ''))

    return validStatus && currentStyleItem.value?.isEnabled !== false
  })

  const hasReferenceImage = computed(() => {
    return Boolean(currentStyleItem.value?.thumbnailUrl || currentStyleItem.value?._raw?.reference_media_id)
  })

  const aspectRatioItems = computed(() => {
    const fromMedia = store.options?.image_aspect_ratios
    if (Array.isArray(fromMedia) && fromMedia.length) {
      return fromMedia.map(item => ({
        title: item.res ? `${item.value} — ${item.label} (${item.res})` : `${item.value} — ${item.label || item.value}`,
        value: item.value,
      }))
    }

    return fallbackAspectRatios.value.map(ratio => ({ title: ratio, value: ratio }))
  })

  const imageModelItems = computed(() => {
    const models = Array.isArray(store.options?.image_models) ? store.options.image_models : []

    return models.map(m => ({
      title: m.is_default
        ? `${m.name || m.remote_model_id} (${m.provider_name || m.provider_key}) — Mặc định`
        : `${m.name || m.remote_model_id} (${m.provider_name || m.provider_key})`,
      value: m.id,
    }))
  })

  const shotItems = computed(() => {
    const shots = Array.isArray(currentStyleItem.value?.shots) ? currentStyleItem.value.shots : []

    return shots
      .filter(s => s && s.is_active !== false && s.code)
      .map(s => ({
        title: s.suggested_aspect_ratio ? `${s.name || s.code} (${s.suggested_aspect_ratio})` : (s.name || s.code),
        value: s.code,
      }))
  })

  const currentStyleHistory = computed(() => {
    const id = currentStyleItem.value?.id
    if (!id || !Array.isArray(labHistoryByStyle[id]))
      return []

    return labHistoryByStyle[id]
  })

  const activeGenerated = computed(() => labResult.value?.generated || null)

  const hasPendingLabRuns = computed(() => pendingLabRuns.value.length > 0)

  const latestPendingStatus = computed(() => pendingLabRuns.value[0]?.status || 'queued')

  const canRunLab = computed(() => {
    return Boolean(isUsable.value && !labSubmitting.value && labForm.subject.trim().length >= 3)
  })

  const labBriefPreview = computed(() => {
    if (!currentStyleItem.value)
      return ''

    const lines = [
      `Áp dụng Visual Style #${currentStyleItem.value.id} (${currentStyleItem.value.name})`,
      labForm.subject.trim() ? `Chủ thể: ${labForm.subject.trim()}` : '',
      labForm.aspectRatio ? `Tỷ lệ khung hình: ${labForm.aspectRatio}` : '',
      labForm.shotCode ? `Góc chụp (shot): ${labForm.shotCode}` : '',
      `Ảnh tham chiếu: ${hasReferenceImage.value && labForm.useReference ? 'Có sử dụng' : 'Không (chỉ dùng DNA văn bản)'}`,
      labForm.instructions.trim() ? `Chỉ dẫn thêm: ${labForm.instructions.trim()}` : '',
    ].filter(Boolean)

    return lines.join('\n')
  })

  /**
   * CHỨC NĂNG: Cập nhật một trường trong `labForm` từ component con mà không mutate prop.
   */
  function updateLabField(field, value) {
    if (Object.prototype.hasOwnProperty.call(labForm, field))
      labForm[field] = value
  }

  /**
   * CHỨC NĂNG: Dừng timer và hủy request polling cho một task Phòng thử DNA cụ thể.
   */
  function stopTaskPolling(taskRunId) {
    const timer = pollTimersByTask.get(taskRunId)
    if (timer) {
      clearTimeout(timer)
      pollTimersByTask.delete(taskRunId)
    }

    const controller = pollControllersByTask.get(taskRunId)
    if (controller) {
      controller.abort()
      pollControllersByTask.delete(taskRunId)
    }
  }

  /**
   * CHỨC NĂNG: Gỡ một task khỏi danh sách theo dõi đang chạy trong phiên mở dialog.
   */
  function removePendingRun(taskRunId) {
    stopTaskPolling(taskRunId)
    pendingLabRuns.value = pendingLabRuns.value.filter(item => item.task_run_id !== taskRunId)
  }

  /**
   * CHỨC NĂNG: Dừng toàn bộ bộ đếm và hủy mọi request polling Phòng thử DNA đang chạy.
   */
  function stopAllLabPolling() {
    for (const timer of pollTimersByTask.values())
      clearTimeout(timer)
    pollTimersByTask.clear()

    for (const controller of pollControllersByTask.values())
      controller.abort()
    pollControllersByTask.clear()

    pendingLabRuns.value = []
  }

  /**
   * CHỨC NĂNG: Đặt lại form nhập kịch bản Phòng thử DNA để tạo yêu cầu tiếp theo.
   */
  function resetLabForm() {
    labForm.subject = ''
    labForm.instructions = ''
    labForm.shotCode = null
    labForm.useReference = hasReferenceImage.value
    labForm.aspectRatio = aspectRatioItems.value.some(i => i.value === '16:9')
      ? '16:9'
      : (aspectRatioItems.value[0]?.value || '1:1')
    labForm.aiModelId = store.options?.default_image_model_id ?? null
  }

  /**
   * CHỨC NĂNG: Khởi tạo giá trị mặc định cho form Phòng thử DNA theo style hiện tại.
   */
  function initLabDefaults() {
    resetLabForm()

    const id = currentStyleItem.value?.id
    const history = id ? labHistoryByStyle[id] : null

    labResult.value = Array.isArray(history) && history.length ? history[0] : null
    labError.value = ''
    labWarning.value = ''
  }

  /**
   * CHỨC NĂNG: Dọn trạng thái tạm khi dialog đóng hẳn (tác vụ đã gửi vẫn chạy nền trong TaskCenter).
   */
  function resetLabStateOnLeave() {
    stopAllLabPolling()
    labSubmitting.value = false
    labError.value = ''
    labWarning.value = ''
  }

  /**
   * CHỨC NĂNG: Lập lịch poll trạng thái phiên chạy Phòng thử DNA mỗi 2 giây.
   */
  function scheduleLabPoll(taskRunId, styleId, attempt = 0) {
    stopTaskPolling(taskRunId)

    const timer = setTimeout(() => {
      pollLabStatus(taskRunId, styleId, attempt)
    }, LAB_POLL_INTERVAL_MS)

    pollTimersByTask.set(taskRunId, timer)
  }

  /**
   * CHỨC NĂNG: Gọi API đọc trạng thái & kết quả ảnh của Phòng thử DNA khi dialog đang mở.
   */
  async function pollLabStatus(taskRunId, styleId, attempt = 0) {
    const controller = new AbortController()

    pollControllersByTask.set(taskRunId, controller)

    try {
      const res = await store.fetchDnaLabStatus(taskRunId, { signal: controller.signal })
      if (!toValue(isOpen) || currentStyleItem.value?.id !== styleId) {
        removePendingRun(taskRunId)

        return
      }

      if (['queued', 'running'].includes(res.status)) {
        pendingLabRuns.value = pendingLabRuns.value.map(item => (
          item.task_run_id === taskRunId
            ? { ...item, status: res.status || 'running' }
            : item
        ))

        if (attempt >= LAB_POLL_MAX_ATTEMPTS) {
          removePendingRun(taskRunId)
          labError.value = 'Phiên chạy mất quá nhiều thời gian phản hồi. Vui lòng kiểm tra hàng đợi trong TaskCenter.'

          return
        }

        scheduleLabPoll(taskRunId, styleId, attempt + 1)

        return
      }

      removePendingRun(taskRunId)
      labResult.value = res
      labWarning.value = res.warning || ''
      labError.value = ''

      if (res.status === 'failed' || res.status === 'cancelled') {
        labError.value = res.error_message || 'Agent chạy thử DNA thất bại.'
        snackbar.error(labError.value)

        return
      }

      const current = Array.isArray(labHistoryByStyle[styleId]) ? labHistoryByStyle[styleId] : []

      labHistoryByStyle[styleId] = [res, ...current.filter(item => item.task_run_id !== res.task_run_id)].slice(0, 8)

      if (res.generated?.url)
        snackbar.success('Đã tạo ảnh thử DNA thành công và lưu vào Media.')
      else if (res.warning)
        snackbar.warning(res.warning)
    } catch (err) {
      if (err?.name === 'AbortError')
        return

      removePendingRun(taskRunId)
      labError.value = resolveApiErrorMessage(err, 'Không thể đọc trạng thái Phòng thử DNA.')
    }
  }

  /**
   * CHỨC NĂNG: Đẩy kịch bản thử DNA vào hàng đợi TaskCenter, reset form ngay để tạo tiếp.
   */
  async function handleTriggerLab() {
    if (!canRunLab.value || !currentStyleItem.value?.id)
      return

    const styleId = currentStyleItem.value.id

    labSubmitting.value = true
    labError.value = ''
    labWarning.value = ''

    const payload = {
      subject: labForm.subject.trim(),
      aspect_ratio: labForm.aspectRatio,
      use_reference: hasReferenceImage.value ? Boolean(labForm.useReference) : false,
    }

    if (labForm.instructions.trim())
      payload.instructions = labForm.instructions.trim()
    if (labForm.shotCode)
      payload.shot_code = labForm.shotCode
    if (labForm.aiModelId)
      payload.ai_model_id = labForm.aiModelId

    try {
      const dispatched = await store.runDnaLab(styleId, payload)

      taskCenterStore.startPolling(4000, false)
      resetLabForm()
      snackbar.success('Đã đưa yêu cầu tạo ảnh vào hàng đợi TaskCenter.')

      if (dispatched.task_run_id) {
        pendingLabRuns.value = [
          {
            task_run_id: dispatched.task_run_id,
            subject: payload.subject,
            status: dispatched.status || 'queued',
          },
          ...pendingLabRuns.value,
        ]
        scheduleLabPoll(dispatched.task_run_id, styleId, 0)
      }
    } catch (err) {
      labError.value = resolveApiErrorMessage(err, 'Không thể khởi chạy Phòng thử DNA.')
    } finally {
      labSubmitting.value = false
    }
  }

  /**
   * CHỨC NĂNG: Chọn lại một lượt chạy từ lịch sử phiên để xem đối chiếu.
   */
  function selectHistoryRun(item) {
    labResult.value = item
    labError.value = item?.error_message || ''
    labWarning.value = item?.warning || ''
  }

  /**
   * CHỨC NĂNG: Sao chép văn bản vào clipboard và báo snackbar.
   */
  async function copyText(text, label = 'Prompt') {
    const clean = String(text || '').trim()
    if (!clean)
      return

    try {
      await navigator.clipboard.writeText(clean)
      snackbar.success(`Đã sao chép ${label} vào bộ nhớ tạm.`)
    } catch {
      snackbar.warning('Trình duyệt không cho phép sao chép tự động.')
    }
  }

  watch(() => toValue(isOpen), open => {
    if (open && !store.options)
      store.fetchOptions().catch(() => {})
  })

  watch(() => currentStyleItem.value?.id, () => {
    stopAllLabPolling()
    labSubmitting.value = false
    onStyleSwitch?.()
    initLabDefaults()
  }, { immediate: true })

  watch(() => store.options?.default_image_model_id, defaultId => {
    if (labForm.aiModelId === null && defaultId)
      labForm.aiModelId = defaultId
  })

  onUnmounted(() => {
    stopAllLabPolling()
  })

  return {
    labForm,
    labSubmitting,
    pendingLabRuns,
    labError,
    labWarning,
    labResult,
    isUsable,
    hasReferenceImage,
    aspectRatioItems,
    imageModelItems,
    shotItems,
    currentStyleHistory,
    activeGenerated,
    hasPendingLabRuns,
    latestPendingStatus,
    canRunLab,
    labBriefPreview,
    updateLabField,
    stopAllLabPolling,
    resetLabStateOnLeave,
    handleTriggerLab,
    selectHistoryRun,
    copyText,
  }
}
