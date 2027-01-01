/**
 * =====================================================================
 * CHỨC NĂNG FILE: Phiên Canvas: tải dữ liệu, kéo-thả, bố cục, Sandbox và trace.
 * CÁC HÀM/METHOD TRONG FILE: loadWorkspace, handleAddNodeByClick, onDragOver, onDrop, onNodesChange, onEdgesChange, onNodeDragStop, handleAutoLayout, handleFocusErrorNode, replayRunById, focusNodeWithoutSelect, handleTraceSteps, handleOpenSandbox, onVersionsUpdated.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Canvas store, viewport và API store →
 * các handler UI; lỗi API hiển thị snackbar, không bỏ qua lỗi lưu/kiểm định.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { nextTick, onBeforeUnmount, shallowRef, watch } from 'vue'
import { useRoute } from 'vue-router'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import { useAiWorkflowAutoLayout } from './useAiWorkflowAutoLayout'
import { useAiWorkflowLiveTrace } from './useAiWorkflowLiveTrace'

/** INPUT: store, ID và API VueFlow. OUTPUT: handlers; dọn kết nối trace khi rời màn hình. */
export function useAiWorkflowCanvasInteraction({ store, canvasStore, workflowId, flow, currentFlowViewport }) {
  const route = useRoute()
  const snackbar = useSnackbar()
  const { computeAutoLayoutPositions } = useAiWorkflowAutoLayout()
  const { playSteps, stopTrace, connect: connectLiveTrace, disconnect: disconnectLiveTrace } = useAiWorkflowLiveTrace()
  const { screenToFlowCoordinate, fitView, setCenter, setViewport, toObject } = flow
  const sandboxOpen = shallowRef(false)
  const initialLoading = shallowRef(false)
  let quickAddOffset = 0

  /** Tải workflow/catalog và phát lại phiên nếu được yêu cầu. INPUT: tham số handler. OUTPUT: trạng thái/UI; SIDE EFFECT: store/API tương ứng. */
  async function loadWorkspace(id) {
    const numericId = Number(id)
    if (!numericId)
      return

    initialLoading.value = true
    try {
      const [wf] = await Promise.all([
        store.fetchWorkflow(numericId),
        store.fetchCatalog().catch(() => null),
      ])

      canvasStore.hydrateFromWorkflow(wf)
      await nextTick()

      if (wf?.graph_json?.viewport) {
        setViewport(canvasStore.viewport, { duration: 0 })
      } else if (canvasStore.nodes.length > 0) {
        fitView({ padding: 0.2, maxZoom: 1 })
      }

      connectLiveTrace(numericId)

      const replayRunId = Number(route.query.replayRunId || 0)
      if (replayRunId > 0)
        await replayRunById(numericId, replayRunId)
    } catch (error) {
      snackbar.error(firstErrorMessage(error))
    } finally {
      initialLoading.value = false
    }
  }

  /** Thêm node tại vùng nhìn thấy. INPUT: tham số handler. OUTPUT: trạng thái/UI; SIDE EFFECT: store/API tương ứng. */
  function handleAddNodeByClick(nodeType) {
    const snap = toObject()
    const vp = snap?.viewport || { x: 40, y: 40, zoom: 1 }
    const zoom = vp.zoom || 1
    const stagger = (quickAddOffset % 5) * 28

    quickAddOffset += 1

    const pos = {
      x: Math.round((-vp.x + 360) / zoom + stagger),
      y: Math.round((-vp.y + 180) / zoom + stagger),
    }

    const res = canvasStore.addNode(nodeType, pos)
    if (!res.ok)
      snackbar.warning(res.reason)
  }

  /** Cho phép thả node vào Canvas. INPUT: tham số handler. OUTPUT: trạng thái/UI; SIDE EFFECT: store/API tương ứng. */
  function onDragOver(event) {
    event.preventDefault()
    if (event.dataTransfer)
      event.dataTransfer.dropEffect = 'move'
  }

  /** Chuyển tọa độ thả và tạo node. INPUT: tham số handler. OUTPUT: trạng thái/UI; SIDE EFFECT: store/API tương ứng. */
  function onDrop(event) {
    const nodeType = event.dataTransfer?.getData('application/ai-workflow-node')
    if (!nodeType)
      return

    const flowPos = screenToFlowCoordinate({
      x: event.clientX,
      y: event.clientY,
    })

    const res = canvasStore.addNode(nodeType, {
      x: flowPos.x - 135,
      y: flowPos.y - 34,
    })

    if (!res.ok)
      snackbar.warning(res.reason)
  }

  /** Đánh dấu thay đổi khi xóa node. INPUT: tham số handler. OUTPUT: trạng thái/UI; SIDE EFFECT: store/API tương ứng. */
  function onNodesChange(changes) {
    for (const ch of changes) {
      if (ch.type === 'remove') {
        if (canvasStore.selectedNodeId === ch.id)
          canvasStore.closeInspector()

        canvasStore.isDirty = true
      }
    }
  }

  /** Đánh dấu thay đổi khi xóa dây. INPUT: tham số handler. OUTPUT: trạng thái/UI; SIDE EFFECT: store/API tương ứng. */
  function onEdgesChange(changes) {
    for (const ch of changes) {
      if (ch.type === 'remove') {
        if (canvasStore.selectedEdgeId === ch.id)
          canvasStore.closeInspector()

        canvasStore.isDirty = true
      }
    }
  }

  /** Đồng bộ vị trí sau khi kéo. INPUT: tham số handler. OUTPUT: trạng thái/UI; SIDE EFFECT: store/API tương ứng. */
  function onNodeDragStop({ node }) {
    if (node?.id && node?.position)
      canvasStore.updateNodePosition(node.id, node.position)
  }

  /** INPUT: graph và catalog trong store. OUTPUT: bố cục đủ cổng plugin; cập nhật vị trí và viewport. */
  async function handleAutoLayout() {
    if (canvasStore.nodes.length === 0)
      return

    const posMap = computeAutoLayoutPositions(canvasStore.nodes, canvasStore.edges, 'LR', store.catalog.node_types)

    canvasStore.applyLayoutPositions(posMap)
    await nextTick()
    fitView({ padding: 0.18, duration: 280, maxZoom: 1 })
    snackbar.success('Đã căn chỉnh bố cục sơ đồ tự động.')
  }

  /** Chọn node lỗi và đưa vào giữa Canvas. INPUT: tham số handler. OUTPUT: trạng thái/UI; SIDE EFFECT: store/API tương ứng. */
  function handleFocusErrorNode(nodeId) {
    const target = canvasStore.nodes.find(n => n.id === nodeId)
    if (!target)
      return

    canvasStore.selectNode(nodeId)
    setCenter(
      Number(target.position?.x ?? 0) + 140,
      Number(target.position?.y ?? 0) + 80,
      { zoom: 1, duration: 300 },
    )
  }

  /** Nạp các bước thực thi và phát lại trace. INPUT: tham số handler. OUTPUT: trạng thái/UI; SIDE EFFECT: store/API tương ứng. */
  async function replayRunById(wfId, runId) {
    try {
      const runData = await store.fetchRun(wfId, runId)
      const steps = Array.isArray(runData?.steps) ? runData.steps : []
      if (steps.length > 0) {
        playSteps(steps, {
          stepDelayMs: 650,
          onStepFocus: focusNodeWithoutSelect,
        })
        snackbar.info(`Đang phát lại ${steps.length} bước của phiên #${runId}.`)
      }
    } catch (error) {
      snackbar.error(firstErrorMessage(error))
    }
  }

  /** Đưa node trace vào giữa Canvas. INPUT: tham số handler. OUTPUT: trạng thái/UI; SIDE EFFECT: store/API tương ứng. */
  function focusNodeWithoutSelect(nodeId) {
    const target = canvasStore.nodes.find(n => n.id === nodeId)
    if (!target)
      return

    setCenter(
      Number(target.position?.x ?? 0) + 140,
      Number(target.position?.y ?? 0) + 80,
      { zoom: Math.max(0.75, Math.min(1.05, Number(currentFlowViewport()?.zoom || 0.9))), duration: 280 },
    )
  }

  /** Phát trace của Sandbox. INPUT: tham số handler. OUTPUT: trạng thái/UI; SIDE EFFECT: store/API tương ứng. */
  function handleTraceSteps(steps = []) {
    playSteps(steps, {
      stepDelayMs: 560,
      onStepFocus: focusNodeWithoutSelect,
    })
  }

  /** Bật Sandbox và dọn trace khi đóng. INPUT: tham số handler. OUTPUT: trạng thái/UI; SIDE EFFECT: store/API tương ứng. */
  function handleOpenSandbox() {
    sandboxOpen.value = !sandboxOpen.value
    if (sandboxOpen.value)
      canvasStore.closeInspector()
    else
      stopTrace()
  }

  /** INPUT: workflow vừa xuất bản/khôi phục. OUTPUT: nạp lại khi đúng ID và Canvas không có sửa đổi chưa lưu. */
  function onVersionsUpdated(updatedWorkflow) {
    if (updatedWorkflow && Number(updatedWorkflow.id) !== workflowId.value)
      return

    if (canvasStore.isDirty) {
      snackbar.warning('Đã giữ lại thay đổi chưa lưu trên Canvas. Hãy lưu bản nháp trước khi tải lại phiên bản.')

      return
    }

    if (updatedWorkflow)
      canvasStore.hydrateFromWorkflow(updatedWorkflow)
    else
      loadWorkspace(workflowId.value)
  }

  // Đổi workflow trên cùng route: nạp lại dữ liệu và viewport.
  watch(() => route.params.id, nextId => {
    stopTrace()
    disconnectLiveTrace()
    if (nextId)
      loadWorkspace(nextId)
  }, { immediate: true })
  onBeforeUnmount(() => {
    stopTrace()
    disconnectLiveTrace()
  })

  return { sandboxOpen, initialLoading, stopTrace, handleAddNodeByClick, onDragOver, onDrop, onNodesChange, onEdgesChange, onNodeDragStop, handleAutoLayout, handleFocusErrorNode, handleTraceSteps, handleOpenSandbox, onVersionsUpdated }
}
