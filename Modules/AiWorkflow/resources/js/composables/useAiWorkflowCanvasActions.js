/**
 * =====================================================================
 * CHỨC NĂNG FILE: Lưu, kiểm định, xuất bản và bảo vệ thay đổi chưa lưu trên Canvas.
 * CÁC HÀM/METHOD TRONG FILE: handleValidateGraph, handleSaveDraft, handlePublish, handleEnsureSavedForSandbox, handleOpenRuns, goBackList, onKeyDown.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Canvas store, viewport và API store →
 * các handler UI; lỗi API hiển thị snackbar, không bỏ qua lỗi lưu/kiểm định.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { onBeforeUnmount, onMounted, shallowRef } from 'vue'
import { onBeforeRouteLeave, useRouter } from 'vue-router'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import { useAiWorkflowGraphValidation } from './useAiWorkflowGraphValidation'

/** INPUT: store và viewport. OUTPUT: handler lưu/xuất bản; gắn và dọn phím tắt. */
export function useAiWorkflowCanvasActions({ store, canvasStore, workflowId, currentFlowViewport }) {
  const router = useRouter()
  const snackbar = useSnackbar()
  const { runGraphValidation } = useAiWorkflowGraphValidation()
  const validationDialogOpen = shallowRef(false)

  /** Kiểm định và mở danh sách lỗi. INPUT: tham số handler. OUTPUT: trạng thái/UI; SIDE EFFECT: store/API tương ứng. */
  async function handleValidateGraph(showDialogOnValid = true) {
    const outcome = await runGraphValidation(currentFlowViewport())
    if (!outcome.ok) {
      snackbar.error(outcome.message || 'Không thể kiểm định sơ đồ.')

      return outcome
    }

    if (outcome.valid) {
      if (showDialogOnValid)
        snackbar.success('Sơ đồ hợp lệ 100%, sẵn sàng xuất bản!')
    } else {
      validationDialogOpen.value = true
    }

    return outcome
  }

  /** Lưu workflow và trả trạng thái thành công. INPUT: tham số handler. OUTPUT: trạng thái/UI; SIDE EFFECT: store/API tương ứng. */
  async function handleSaveDraft(silent = false) {
    if (!workflowId.value || !canvasStore.workflow)
      return false

    const name = String(canvasStore.workflow.name || '').trim()
    if (!name) {
      snackbar.warning('Tên quy trình không được để trống.')
      canvasStore.openSettingsInspector()

      return false
    }

    try {
      const updated = await store.updateWorkflow(workflowId.value, {
        name,
        description: canvasStore.workflow.description || null,
        module_scope: canvasStore.workflow.module_scope || 'omni_inbox',
        trigger_type: canvasStore.workflow.trigger_type || 'inbox_message',
        settings_json: canvasStore.workflow.settings_json || null,
        variables_schema_json: canvasStore.declaredSlots,
        graph_json: canvasStore.serializeGraph(currentFlowViewport()),
      })

      canvasStore.markSaved(updated)
      if (!silent)
        snackbar.success('Đã lưu bản nháp quy trình.')

      return true
    } catch (error) {
      snackbar.error(firstErrorMessage(error))

      return false
    }
  }

  /** Lưu, kiểm định rồi xuất bản phiên bản. INPUT: tham số handler. OUTPUT: trạng thái/UI; SIDE EFFECT: store/API tương ứng. */
  async function handlePublish() {
    if (!workflowId.value)
      return

    if (canvasStore.isDirty) {
      const saved = await handleSaveDraft(true)
      if (!saved)
        return
    }

    const check = await handleValidateGraph(false)
    if (!check.ok || !check.valid)
      return

    try {
      const res = await store.publishWorkflow(workflowId.value)
      if (res?.workflow)
        canvasStore.markSaved(res.workflow)

      const ver = res?.version?.version

      snackbar.success(ver ? `Đã xuất bản chính thức phiên bản v${ver}!` : 'Đã xuất bản quy trình thành công!')
    } catch (error) {
      const rawGraphErrs = error?.errors?.validation_errors
      if (Array.isArray(rawGraphErrs) && rawGraphErrs.length > 0) {
        canvasStore.setValidationErrors(rawGraphErrs)
        validationDialogOpen.value = true
      }

      snackbar.error(firstErrorMessage(error))
    }
  }

  /** Lưu nháp trước khi chạy Sandbox. INPUT: tham số handler. OUTPUT: trạng thái/UI; SIDE EFFECT: store/API tương ứng. */
  async function handleEnsureSavedForSandbox(done) {
    const saved = await handleSaveDraft(true)

    done(saved)
  }

  /** Mở lịch sử phiên chạy. INPUT: tham số handler. OUTPUT: trạng thái/UI; SIDE EFFECT: store/API tương ứng. */
  function handleOpenRuns() {
    if (!workflowId.value)
      return

    router.push({ name: 'admin-ai-workflow-workflows-id-runs', params: { id: workflowId.value } })
  }

  /** Quay về danh sách quy trình. INPUT: tham số handler. OUTPUT: trạng thái/UI; SIDE EFFECT: store/API tương ứng. */
  function goBackList() {
    router.push({ name: 'admin-ai-workflow-workflows' })
  }

  /** Lưu nháp khi nhấn Ctrl/Cmd+S. INPUT: tham số handler. OUTPUT: trạng thái/UI; SIDE EFFECT: store/API tương ứng. */
  function onKeyDown(event) {
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
      event.preventDefault()
      handleSaveDraft(false)
    }
  }

  onBeforeRouteLeave(() => {
    if (!canvasStore.isDirty)
      return true

    return window.confirm('Quy trình đang có thay đổi chưa lưu nháp. Bạn có chắc muốn rời khỏi bảng vẽ?')
  })
  onMounted(() => window.addEventListener('keydown', onKeyDown))
  onBeforeUnmount(() => window.removeEventListener('keydown', onKeyDown))

  return { validationDialogOpen, handleValidateGraph, handleSaveDraft, handlePublish, handleEnsureSavedForSandbox, handleOpenRuns, goBackList }
}
