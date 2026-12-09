/*
 * =====================================================================
 * CHỨC NĂNG FILE: Composable quản lý trạng thái và vòng đời polling
 * của "Phòng thử DNA" trong `WritingProfileDetailDialog.vue`.
 * =====================================================================
 *
 * Tuân thủ `docs/architecture/FRONTEND_FOLDER_NAMING_STANDARD.md`:
 * - Gom toàn bộ state kịch bản viết thử, đa tác vụ polling TaskCenter
 *   (`AbortController` + `setTimeout`), lịch sử phiên theo `profileId`
 *   và tiện ích sao chép clipboard khỏi dialog shell.
 *
 * CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
 * - Computed: isUsable, platformOptions, textModelOptions,
 *   selectedModelSupportsTool, currentHistory, hasPendingLabRuns,
 *   latestPendingStatus, canRunLab, labBriefPreview.
 * - Functions: updateLabField, stopTaskPolling, removePendingRun,
 *   stopAllLabPolling, resetLabForm, initLabDefaults, resetLabStateOnLeave,
 *   handleTriggerLab, selectHistoryRun, copyText.
 * - Watchers: currentProfile.id (reset phiên thử), default_text_model_id,
 *   onUnmounted (cleanup toàn bộ timer & AbortController).
 *
 * INPUT/OUTPUT CỦA COMPOSABLE (tổng thể):
 * - INPUT : `{ profile, contentTypes, isOpen }`.
 * - OUTPUT: state, computed và action phục vụ `WritingProfileDetailDialog`
 *   & `WritingProfileLabTab`.
 * =====================================================================
 */

/* eslint-disable camelcase */
import { computed, onUnmounted, reactive, ref, toValue, watch } from 'vue'
import { useTaskCenterStore } from '@modules/TaskCenter/resources/js/stores/taskCenter'
import { useSnackbar } from '@/composables/useSnackbar'
import {
  WRITING_FALLBACK_CONTENT_TYPES,
  WRITING_LAB_LENGTH_OPTIONS,
} from '../data/writingStyleStaticData'
import { useWritingStyleStore } from '../stores/writingStyle'
import { contentTypeLabel } from '../utils/writingDna'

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

export function useWritingProfileLab({ profile, contentTypes, isOpen } = {}) {
  const snackbar = useSnackbar()
  const store = useWritingStyleStore()
  const taskCenterStore = useTaskCenterStore()

  const currentProfile = computed(() => toValue(profile) || null)

  const contentTypesList = computed(() => {
    const list = toValue(contentTypes)

    return Array.isArray(list) ? list : []
  })

  const labForm = reactive({
    topic: '',
    platform: 'social_post',
    providedFactsText: '',
    cta: '',
    length: 'medium',
    instructions: '',
    aiModelId: null,
  })

  const labSubmitting = ref(false)
  const pendingLabRuns = ref([])
  const labError = ref('')
  const labWarnings = ref([])
  const labResult = ref(null)
  const labHistoryByProfile = reactive({})

  const pollTimersByTask = new Map()
  const pollControllersByTask = new Map()

  const isUsable = computed(() => {
    const validStatus = ['analyzed', 'active'].includes(String(currentProfile.value?.status || ''))

    return validStatus && currentProfile.value?.is_active !== false
  })

  const platformOptions = computed(() => {
    if (contentTypesList.value.length)
      return contentTypesList.value.map(item => ({ title: item.label, value: item.value }))

    return WRITING_FALLBACK_CONTENT_TYPES
  })

  const textModelOptions = computed(() => {
    const models = Array.isArray(store.options?.text_models) ? store.options.text_models : []

    return models.map(m => {
      const suffix = [
        m.provider_name || m.provider_key,
        m.is_default ? 'Mặc định' : null,
        m.supports_tool_calling === false ? 'Thiếu tool_calling' : null,
      ].filter(Boolean).join(' • ')

      return {
        title: suffix ? `${m.name || m.remote_model_id} (${suffix})` : (m.name || m.remote_model_id),
        value: m.id,
        supportsToolCalling: m.supports_tool_calling !== false,
      }
    })
  })

  const selectedModelSupportsTool = computed(() => {
    if (!labForm.aiModelId)
      return true

    const found = textModelOptions.value.find(item => item.value === labForm.aiModelId)

    return found ? found.supportsToolCalling : true
  })

  const currentHistory = computed(() => {
    const id = currentProfile.value?.id
    if (!id || !Array.isArray(labHistoryByProfile[id]))
      return []

    return labHistoryByProfile[id]
  })

  const hasPendingLabRuns = computed(() => pendingLabRuns.value.length > 0)

  const latestPendingStatus = computed(() => pendingLabRuns.value[0]?.status || 'queued')

  const canRunLab = computed(() => Boolean(isUsable.value && !labSubmitting.value && labForm.topic.trim().length >= 3))

  const labBriefPreview = computed(() => {
    if (!currentProfile.value)
      return ''

    const lines = [
      `Áp dụng Writing Profile #${currentProfile.value.id} (${currentProfile.value.name})`,
      labForm.topic.trim() ? `Chủ đề: ${labForm.topic.trim()}` : '',
      labForm.platform ? `Kênh / Định dạng: ${contentTypeLabel(labForm.platform, contentTypesList.value)}` : '',
      labForm.length ? `Độ dài: ${WRITING_LAB_LENGTH_OPTIONS.find(o => o.value === labForm.length)?.title || labForm.length}` : '',
      labForm.cta.trim() ? `CTA: ${labForm.cta.trim()}` : '',
      labForm.providedFactsText.trim() ? `Dữ kiện cung cấp:\n${labForm.providedFactsText.trim()}` : '',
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
   * CHỨC NĂNG: Dừng timer và hủy AbortController của một task Phòng thử DNA cụ thể.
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
   * CHỨC NĂNG: Gỡ task khỏi danh sách theo dõi đang chạy.
   */
  function removePendingRun(taskRunId) {
    stopTaskPolling(taskRunId)
    pendingLabRuns.value = pendingLabRuns.value.filter(item => item.task_run_id !== taskRunId)
  }

  /**
   * CHỨC NĂNG: Dừng toàn bộ polling đang chạy khi đóng dialog hoặc chuyển hồ sơ.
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
   * CHỨC NĂNG: Đặt lại form kịch bản Phòng thử DNA về mặc định theo hồ sơ hiện tại.
   */
  function resetLabForm() {
    labForm.topic = ''
    labForm.platform = currentProfile.value?.content_type || 'social_post'
    labForm.providedFactsText = ''
    labForm.cta = ''
    labForm.length = 'medium'
    labForm.instructions = ''
    labForm.aiModelId = store.options?.default_text_model_id ?? null
  }

  /**
   * CHỨC NĂNG: Khởi tạo lại trạng thái Phòng thử DNA khi chọn hồ sơ khác.
   */
  function initLabDefaults() {
    resetLabForm()

    const id = currentProfile.value?.id
    const history = id ? labHistoryByProfile[id] : null

    labResult.value = Array.isArray(history) && history.length ? history[0] : null
    labError.value = ''
    labWarnings.value = []
  }

  /**
   * CHỨC NĂNG: Dọn trạng thái tạm khi dialog đóng hẳn.
   */
  function resetLabStateOnLeave() {
    stopAllLabPolling()
    labSubmitting.value = false
    labError.value = ''
    labWarnings.value = []
  }

  /**
   * CHỨC NĂNG: Sao chép văn bản vào bộ nhớ tạm kèm snackbar phản hồi.
   */
  async function copyText(text, label = 'nội dung') {
    const clean = String(text || '').trim()
    if (!clean)
      return

    try {
      await navigator.clipboard.writeText(clean)
      snackbar.success(`Đã sao chép ${label} vào bộ nhớ tạm.`)
    } catch {
      snackbar.info('Trình duyệt không cho phép sao chép tự động.')
    }
  }

  /**
   * CHỨC NĂNG: Lập lịch poll trạng thái phiên chạy Phòng thử DNA mỗi 2 giây.
   */
  function scheduleLabPoll(taskRunId, profileId, attempt = 0) {
    stopTaskPolling(taskRunId)

    const timer = setTimeout(() => {
      pollLabStatus(taskRunId, profileId, attempt)
    }, LAB_POLL_INTERVAL_MS)

    pollTimersByTask.set(taskRunId, timer)
  }

  /**
   * CHỨC NĂNG: Gọi API đọc trạng thái & kết quả bài viết thử của Phòng thử DNA.
   */
  async function pollLabStatus(taskRunId, profileId, attempt = 0) {
    const controller = new AbortController()

    pollControllersByTask.set(taskRunId, controller)

    try {
      const res = await store.fetchDnaLabStatus(taskRunId, { signal: controller.signal })
      if (!toValue(isOpen) || currentProfile.value?.id !== profileId) {
        removePendingRun(taskRunId)

        return
      }

      if (['queued', 'running'].includes(res.status)) {
        pendingLabRuns.value = pendingLabRuns.value.map(item => (
          item.task_run_id === taskRunId ? { ...item, status: res.status || 'running' } : item
        ))

        if (attempt >= LAB_POLL_MAX_ATTEMPTS) {
          removePendingRun(taskRunId)
          labError.value = 'Phiên chạy mất quá nhiều thời gian phản hồi. Vui lòng kiểm tra hàng đợi trong TaskCenter.'

          return
        }

        scheduleLabPoll(taskRunId, profileId, attempt + 1)

        return
      }

      removePendingRun(taskRunId)
      labResult.value = res
      labWarnings.value = Array.isArray(res.warnings) ? res.warnings : (res.warning ? [res.warning] : [])
      labError.value = ''

      if (res.status === 'failed' || res.status === 'cancelled') {
        labError.value = res.error_message || 'Agent chạy Phòng thử DNA thất bại.'
        snackbar.error(labError.value)

        return
      }

      const current = Array.isArray(labHistoryByProfile[profileId]) ? labHistoryByProfile[profileId] : []

      labHistoryByProfile[profileId] = [res, ...current.filter(item => item.task_run_id !== res.task_run_id)].slice(0, 8)

      if (res.generated?.content && !labWarnings.value.length)
        snackbar.success('Đã viết thử bài theo DNA văn phong thành công.')
      else if (labWarnings.value.length)
        snackbar.warning(labWarnings.value[0])
    } catch (err) {
      if (err?.name === 'AbortError')
        return

      removePendingRun(taskRunId)
      labError.value = resolveApiErrorMessage(err, 'Không thể đọc trạng thái Phòng thử DNA.')
    }
  }

  /**
   * CHỨC NĂNG: Gửi kịch bản viết thử vào hàng đợi TaskCenter và bắt đầu poll kết quả.
   */
  async function handleTriggerLab() {
    const target = currentProfile.value
    if (!canRunLab.value || !target?.id)
      return

    labSubmitting.value = true
    labError.value = ''
    labWarnings.value = []

    const payload = {
      topic: labForm.topic.trim(),
      platform: labForm.platform || 'social_post',
      length: labForm.length || 'medium',
    }

    if (labForm.providedFactsText.trim())
      payload.provided_facts = labForm.providedFactsText.trim()
    if (labForm.cta.trim())
      payload.cta = labForm.cta.trim()
    if (labForm.instructions.trim())
      payload.instructions = labForm.instructions.trim()
    if (labForm.aiModelId)
      payload.ai_model_id = labForm.aiModelId

    try {
      const dispatched = await store.runDnaLab(target.id, payload)

      taskCenterStore.startPolling(4000, false)
      snackbar.success('Đã đưa yêu cầu viết thử vào hàng đợi TaskCenter.')

      if (dispatched.task_run_id) {
        pendingLabRuns.value = [
          {
            task_run_id: dispatched.task_run_id,
            topic: payload.topic,
            platform: payload.platform,
            status: dispatched.status || 'queued',
          },
          ...pendingLabRuns.value,
        ]
        scheduleLabPoll(dispatched.task_run_id, target.id, 0)
      }
    } catch (err) {
      labError.value = resolveApiErrorMessage(err, 'Không thể khởi chạy Phòng thử DNA.')
      snackbar.error(labError.value)
    } finally {
      labSubmitting.value = false
    }
  }

  /**
   * CHỨC NĂNG: Chọn lại một lượt chạy từ lịch sử phiên để đối chiếu.
   */
  function selectHistoryRun(item) {
    labResult.value = item
    labError.value = item?.error_message || ''
    labWarnings.value = Array.isArray(item?.warnings) ? item.warnings : (item?.warning ? [item.warning] : [])
  }

  watch(() => store.options?.default_text_model_id, defaultId => {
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
    labWarnings,
    labResult,
    isUsable,
    platformOptions,
    textModelOptions,
    selectedModelSupportsTool,
    currentHistory,
    hasPendingLabRuns,
    latestPendingStatus,
    canRunLab,
    labBriefPreview,
    updateLabField,
    stopAllLabPolling,
    initLabDefaults,
    resetLabStateOnLeave,
    handleTriggerLab,
    selectHistoryRun,
    copyText,
  }
}
