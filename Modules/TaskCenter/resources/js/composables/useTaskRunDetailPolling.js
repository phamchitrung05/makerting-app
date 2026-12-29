/*
 * =====================================================================
 * CHỨC NĂNG FILE: Composable quản lý nạp chi tiết, theo dõi đồng bộ tiến độ
 * và hủy tiến trình cho `TaskRunDetailDialog.vue`.
 * =====================================================================
 *
 * Tuân thủ `docs/architecture/FRONTEND_FOLDER_NAMING_STANDARD.md`:
 * - Gom toàn bộ state nạp `/tasks/{id}`, watcher đồng bộ theo `useTaskCenterStore`,
 *   tác vụ hủy tiến trình và các computed metadata hiển thị ra khỏi dialog shell.
 *
 * CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
 * - Computed: currentStatusMeta, currentCategoryMeta, progressValue,
 *   lifecycleSteps, doneStepsCount, statCards, metaJsonText, headerSubtitle,
 *   elapsedText, imagePreview, hasImageColumn, detailColMd, trackedStoreTask.
 * - Functions: loadDetail, handleCancelTask, resetDetailState.
 * - Watchers: [isOpen, taskId] (nạp lần đầu), trackedStoreTask status/progress
 *   (tự refresh khi polling nền cập nhật tiến trình).
 *
 * INPUT/OUTPUT CỦA COMPOSABLE (tổng thể):
 * - INPUT : `{ taskId, initialTask, isOpen, onCancelled }`.
 * - OUTPUT: state reactive, computed và actions phục vụ `TaskRunDetailDialog`.
 * =====================================================================
 */

import { computed, ref, toValue, watch } from 'vue'
import { useTaskCenterStore } from '../stores/taskCenter'
import {
  buildTaskLifecycleSteps,
  buildTaskStatCards,
  canCancelTask,
  formatTaskDuration,
  formatTaskJson,
  getTaskCategoryMeta,
  getTaskStatusMeta,
} from '../utils/taskRunUi'

export function useTaskRunDetailPolling({ taskId, initialTask, isOpen, onCancelled, onSynced } = {}) {
  const store = useTaskCenterStore()

  const loading = ref(false)
  const detailLoaded = ref(false)
  const cancelling = ref(false)
  const errorText = ref('')
  const detail = ref(null)

  const currentStatusMeta = computed(() => getTaskStatusMeta(detail.value?.status))
  const currentCategoryMeta = computed(() => getTaskCategoryMeta(detail.value?.category))
  const progressValue = computed(() => Math.min(100, Math.max(0, Number(detail.value?.progress ?? 0))))

  const lifecycleSteps = computed(() => buildTaskLifecycleSteps(detail.value))
  const doneStepsCount = computed(() => lifecycleSteps.value.filter(step => step.status === 'done').length)

  const statCards = computed(() => buildTaskStatCards(detail.value))
  const metaJsonText = computed(() => formatTaskJson(detail.value?.meta))

  const headerSubtitle = computed(() => {
    if (!detail.value)
      return 'Theo dõi thông số chi tiết và nhật ký thực thi của tiến trình'

    return `${detail.value.ui?.label || detail.value.task_type || 'Tác vụ'} · Module ${detail.value.module || 'Hệ thống'}`
  })

  const elapsedText = computed(() => {
    if (!detail.value)
      return '—'

    return formatTaskDuration(detail.value.started_at || detail.value.created_at, detail.value.completed_at)
  })

  const imagePreview = computed(() => detail.value?.image_preview || null)
  const hasImageColumn = computed(() => Boolean(detail.value?.ui?.hasImageColumn || imagePreview.value))
  const detailColMd = computed(() => (hasImageColumn.value ? 4 : 6))

  const trackedStoreTask = computed(() => {
    const id = toValue(taskId)
    if (!id)
      return null

    return store.items.find(item => item.id === id) || null
  })

  /**
   * CHỨC NĂNG: Nạp thông tin chi tiết tiến trình từ API `/tasks/{id}`.
   */
  async function loadDetail(id) {
    if (!id)
      return

    loading.value = true
    errorText.value = ''

    try {
      const res = await store.fetchTaskDetail(id)
      if (res) {
        const resolvedMeta = (res.meta && !Array.isArray(res.meta))
          ? res.meta
          : (detail.value?.meta ?? null)

        detail.value = {
          ...toValue(initialTask),
          ...res,
          meta: resolvedMeta,
        }
        store.syncTaskItem(detail.value)
        onSynced?.(detail.value)
      }
    } catch {
      errorText.value = 'Không thể tải đầy đủ chi tiết tiến trình từ máy chủ.'
    } finally {
      loading.value = false
      detailLoaded.value = true
    }
  }

  /**
   * CHỨC NĂNG: Gửi yêu cầu hủy tiến trình đang chạy và tải lại chi tiết.
   */
  async function handleCancelTask() {
    if (!detail.value?.id || !canCancelTask(detail.value))
      return

    cancelling.value = true
    try {
      await store.cancelTask(detail.value.id)
      await loadDetail(detail.value.id)
      onCancelled?.(detail.value.id)
    } finally {
      cancelling.value = false
    }
  }

  /**
   * CHỨC NĂNG: Dọn toàn bộ state tạm sau khi animation đóng dialog hoàn tất.
   */
  function resetDetailState() {
    loading.value = false
    detailLoaded.value = false
    cancelling.value = false
    errorText.value = ''
    detail.value = null
  }

  watch(
    () => [toValue(isOpen), toValue(taskId)],
    ([open, id]) => {
      if (!open || !id)
        return

      detailLoaded.value = false

      const init = toValue(initialTask)

      detail.value = init ? { ...init } : null
      loadDetail(id)
    },
    { immediate: true },
  )

  watch(
    () => [trackedStoreTask.value?.status, trackedStoreTask.value?.progress],
    ([nextStatus, nextProgress], [prevStatus, prevProgress]) => {
      const id = toValue(taskId)
      if (!toValue(isOpen) || !id || loading.value)
        return

      if (nextStatus !== prevStatus || nextProgress !== prevProgress)
        loadDetail(id)
    },
  )

  return {
    store,
    loading,
    detailLoaded,
    cancelling,
    errorText,
    detail,
    currentStatusMeta,
    currentCategoryMeta,
    progressValue,
    lifecycleSteps,
    doneStepsCount,
    statCards,
    metaJsonText,
    headerSubtitle,
    elapsedText,
    imagePreview,
    hasImageColumn,
    detailColMd,
    loadDetail,
    handleCancelTask,
    resetDetailState,
  }
}
