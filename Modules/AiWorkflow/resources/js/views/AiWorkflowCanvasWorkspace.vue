<!--
  =====================================================================
  CHỨC NĂNG FILE: Không gian thiết kế quy trình trực quan 3 vùng
  (`AiWorkflowCanvasWorkspace.vue` — `@vue-flow/core` Custom Vuexy Theme).
  =====================================================================
  Bố cục:
  - Thanh trên (`AiWorkflowCanvasToolbar`): điều hướng, căn chỉnh tự động (`Dagre`),
  kiểm tra lỗi, lịch sử phiên bản, lưu nháp (`Ctrl+S`), xuất bản.
  - Cột trái (`AiWorkflowNodePalette`): kéo-thả hoặc click thêm 8 loại Node.
  - Vùng giữa (`VueFlow`): Background chấm bi, Controls, MiniMap, 8 thẻ Custom Node
  đồng bộ Vuetify Light/Dark Mode.
  - Cột phải (`AiWorkflowNodeInspectorDrawer`): form cấu hình chi tiết từng Node / Dây nối / Cài đặt.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { Background } from '@vue-flow/background'
import { Controls } from '@vue-flow/controls'
import '@vue-flow/controls/dist/style.css'
import { VueFlow, useVueFlow } from '@vue-flow/core'
import '@vue-flow/core/dist/style.css'
import '@vue-flow/core/dist/theme-default.css'
import { MiniMap } from '@vue-flow/minimap'
import '@vue-flow/minimap/dist/style.css'
import { computed, markRaw, nextTick, onBeforeUnmount, onMounted, shallowRef, watch } from 'vue'
import { onBeforeRouteLeave, useRoute, useRouter } from 'vue-router'
import { useTheme } from 'vuetify'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import AiWorkflowCanvasToolbar from '../components/AiWorkflowCanvasToolbar.vue'
import AiWorkflowNodeInspectorDrawer from '../components/AiWorkflowNodeInspectorDrawer.vue'
import AiWorkflowNodePalette from '../components/AiWorkflowNodePalette.vue'
import AiWorkflowSandboxDrawer from '../components/AiWorkflowSandboxDrawer.vue'
import AiWorkflowValidationDialog from '../components/dialogs/AiWorkflowValidationDialog.vue'
import AiWorkflowVersionsDialog from '../components/dialogs/AiWorkflowVersionsDialog.vue'
import AiWorkflowAgentStepNode from '../components/nodes/AiWorkflowAgentStepNode.vue'
import AiWorkflowCollectBriefNode from '../components/nodes/AiWorkflowCollectBriefNode.vue'
import AiWorkflowConditionNode from '../components/nodes/AiWorkflowConditionNode.vue'
import AiWorkflowFollowupNode from '../components/nodes/AiWorkflowFollowupNode.vue'
import AiWorkflowHandoffNode from '../components/nodes/AiWorkflowHandoffNode.vue'
import AiWorkflowRouterNode from '../components/nodes/AiWorkflowRouterNode.vue'
import AiWorkflowToolActionNode from '../components/nodes/AiWorkflowToolActionNode.vue'
import AiWorkflowTriggerNode from '../components/nodes/AiWorkflowTriggerNode.vue'
import { useAiWorkflowAutoLayout } from '../composables/useAiWorkflowAutoLayout'
import { useAiWorkflowGraphValidation } from '../composables/useAiWorkflowGraphValidation'
import { useAiWorkflowLiveTrace } from '../composables/useAiWorkflowLiveTrace'
import { useAiWorkflowStore } from '../stores/aiWorkflow'
import { useAiWorkflowCanvasStore } from '../stores/aiWorkflowCanvas'

defineOptions({ name: 'AiWorkflowCanvasWorkspace' })

const CANVAS_ID = 'ai-workflow-canvas'

const route = useRoute()
const router = useRouter()
const theme = useTheme()
const snackbar = useSnackbar()
const store = useAiWorkflowStore()
const canvasStore = useAiWorkflowCanvasStore()
const { computeAutoLayoutPositions } = useAiWorkflowAutoLayout()
const { runGraphValidation } = useAiWorkflowGraphValidation()
const { playSteps, stopTrace, connect: connectLiveTrace, disconnect: disconnectLiveTrace } = useAiWorkflowLiveTrace()

const {
  screenToFlowCoordinate,
  fitView,
  setCenter,
  setViewport,
  toObject,
} = useVueFlow(CANVAS_ID)

const nodeTypes = {
  trigger: markRaw(AiWorkflowTriggerNode),
  ai_router: markRaw(AiWorkflowRouterNode),
  collect_brief: markRaw(AiWorkflowCollectBriefNode),
  tool_action: markRaw(AiWorkflowToolActionNode),
  condition: markRaw(AiWorkflowConditionNode),
  agent_step: markRaw(AiWorkflowAgentStepNode),
  followup_wait: markRaw(AiWorkflowFollowupNode),
  handoff_escalate: markRaw(AiWorkflowHandoffNode),
}

const paletteOpen = shallowRef(true)
const sandboxOpen = shallowRef(false)
const versionsDialogOpen = shallowRef(false)
const validationDialogOpen = shallowRef(false)
const initialLoading = shallowRef(false)

let quickAddOffset = 0

const isDark = computed(() => Boolean(theme.global.current.value.dark))
const patternColor = computed(() => (isDark.value ? 'rgba(255, 255, 255, 0.14)' : 'rgba(47, 43, 61, 0.16)'))

const workflowId = computed(() => Number(route.params.id || 0))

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

watch(
  () => route.params.id,
  nextId => {
    if (nextId)
      loadWorkspace(nextId)
  },
  { immediate: true },
)

function currentFlowViewport() {
  const snapshot = toObject()

  return snapshot?.viewport || canvasStore.viewport
}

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

function onDragOver(event) {
  event.preventDefault()
  if (event.dataTransfer)
    event.dataTransfer.dropEffect = 'move'
}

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

function onNodesChange(changes) {
  for (const ch of changes) {
    if (ch.type === 'remove') {
      if (canvasStore.selectedNodeId === ch.id)
        canvasStore.closeInspector()

      canvasStore.isDirty = true
    }
  }
}

function onEdgesChange(changes) {
  for (const ch of changes) {
    if (ch.type === 'remove') {
      if (canvasStore.selectedEdgeId === ch.id)
        canvasStore.closeInspector()

      canvasStore.isDirty = true
    }
  }
}

function onNodeDragStop({ node }) {
  if (node?.id && node?.position)
    canvasStore.updateNodePosition(node.id, node.position)
}

async function handleAutoLayout() {
  if (canvasStore.nodes.length === 0)
    return

  const posMap = computeAutoLayoutPositions(canvasStore.nodes, canvasStore.edges, 'LR')

  canvasStore.applyLayoutPositions(posMap)
  await nextTick()
  fitView({ padding: 0.18, duration: 280, maxZoom: 1 })
  snackbar.success('Đã căn chỉnh bố cục sơ đồ tự động.')
}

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

function handleTraceSteps(steps = []) {
  playSteps(steps, {
    stepDelayMs: 560,
    onStepFocus: focusNodeWithoutSelect,
  })
}

async function handleEnsureSavedForSandbox(done) {
  const saved = await handleSaveDraft(true)

  done(saved)
}

function handleOpenRuns() {
  if (!workflowId.value)
    return

  router.push({ name: 'admin-ai-workflow-workflows-id-runs', params: { id: workflowId.value } })
}

function handleOpenSandbox() {
  sandboxOpen.value = !sandboxOpen.value
  if (sandboxOpen.value)
    canvasStore.closeInspector()
  else
    stopTrace()
}

function onVersionsUpdated(updatedWorkflow) {
  if (updatedWorkflow)
    canvasStore.hydrateFromWorkflow(updatedWorkflow)
  else
    loadWorkspace(workflowId.value)
}

function goBackList() {
  router.push({ name: 'admin-ai-workflow-workflows' })
}

function onKeyDown(event) {
  if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
    event.preventDefault()
    handleSaveDraft(false)
  }
}

onBeforeRouteLeave(() => {
  if (!canvasStore.isDirty)
    return true

  // eslint-disable-next-line no-alert
  return window.confirm('Quy trình đang có thay đổi chưa lưu nháp. Bạn có chắc muốn rời khỏi bảng vẽ?')
})

onMounted(() => {
  window.addEventListener('keydown', onKeyDown)
})

onBeforeUnmount(() => {
  window.removeEventListener('keydown', onKeyDown)
  stopTrace()
  disconnectLiveTrace()
})
</script>

<template>
  <VCard class="wf-canvas-shell d-flex flex-column overflow-hidden">
    <AiWorkflowCanvasToolbar
      :workflow="canvasStore.workflow"
      :is-dirty="canvasStore.isDirty"
      :saving="store.saving"
      :validating="canvasStore.validating"
      :error-count="canvasStore.validationErrors.length"
      :palette-open="paletteOpen"
      @back="goBackList"
      @toggle-palette="paletteOpen = !paletteOpen"
      @open-settings="canvasStore.openSettingsInspector()"
      @auto-layout="handleAutoLayout"
      @validate="() => handleValidateGraph(true)"
      @open-runs="handleOpenRuns"
      @open-sandbox="handleOpenSandbox"
      @open-versions="versionsDialogOpen = true"
      @save-draft="() => handleSaveDraft(false)"
      @publish="handlePublish"
    />

    <div class="wf-canvas-body d-flex flex-grow-1 min-h-0 position-relative">
      <!-- Cột trái: Thư viện 8 loại Node kéo-thả -->
      <AiWorkflowNodePalette
        v-show="paletteOpen"
        :catalog-nodes="store.catalog.node_types"
        class="flex-shrink-0"
        @add-node="handleAddNodeByClick"
      />

      <!-- Vùng giữa: Bảng vẽ VueFlow -->
      <div
        class="wf-flow-stage flex-grow-1 h-100 position-relative"
        @dragover="onDragOver"
        @drop="onDrop"
      >
        <div
          v-if="initialLoading"
          class="wf-flow-loading d-flex align-center justify-center gap-2"
        >
          <VProgressCircular
            indeterminate
            color="primary"
            size="28"
          />
          <span class="text-body-2 text-medium-emphasis">Đang nạp sơ đồ quy trình...</span>
        </div>

        <VueFlow
          :id="CANVAS_ID"
          v-model:nodes="canvasStore.nodes"
          v-model:edges="canvasStore.edges"
          :node-types="nodeTypes"
          :default-viewport="canvasStore.viewport"
          :min-zoom="0.25"
          :max-zoom="1.8"
          :snap-to-grid="true"
          :snap-grid="[12, 12]"
          :delete-key-code="['Delete']"
          class="wf-vue-flow"
          @connect="canvasStore.connectNodes"
          @node-click="({ node }) => canvasStore.selectNode(node.id)"
          @edge-click="({ edge }) => canvasStore.selectEdge(edge.id)"
          @pane-click="() => canvasStore.closeInspector()"
          @node-drag-stop="onNodeDragStop"
          @nodes-change="onNodesChange"
          @edges-change="onEdgesChange"
        >
          <Background
            :pattern-color="patternColor"
            :gap="20"
            :size="1.25"
          />

          <Controls position="bottom-left" />

          <MiniMap
            position="bottom-right"
            pannable
            zoomable
          />
        </VueFlow>
      </div>

      <!-- Cột phải: Sandbox Drawer (khi bật) hoặc Inspector Node / Edge / Settings -->
      <AiWorkflowSandboxDrawer
        v-if="sandboxOpen"
        :workflow-id="workflowId"
        class="flex-shrink-0"
        @close="handleOpenSandbox"
        @trace-steps="handleTraceSteps"
        @stop-trace="stopTrace"
        @ensure-saved="handleEnsureSavedForSandbox"
      />

      <AiWorkflowNodeInspectorDrawer
        v-else
        class="flex-shrink-0"
        @validate-expression="() => handleValidateGraph(true)"
      />
    </div>

    <AiWorkflowValidationDialog
      v-model="validationDialogOpen"
      :errors="canvasStore.validationErrors"
      :nodes="canvasStore.nodes"
      @focus-node="handleFocusErrorNode"
    />

    <AiWorkflowVersionsDialog
      v-model="versionsDialogOpen"
      :workflow="canvasStore.workflow"
      @updated="onVersionsUpdated"
    />
  </VCard>
</template>

<style scoped>
.wf-canvas-shell {
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  block-size: calc(100vh - 134px);
  min-block-size: 620px;
}

.wf-canvas-body {
  min-block-size: 0;
}

.wf-flow-stage {
  background-color: rgba(var(--v-theme-on-surface), 0.02);
  min-inline-size: 0;
}

.wf-flow-loading {
  position: absolute;
  z-index: 10;
  background-color: rgba(var(--v-theme-surface), 0.78);
  inset: 0;
}

.wf-vue-flow :deep(.vue-flow__edge-textbg) {
  fill: rgb(var(--v-theme-surface));
  stroke: rgba(var(--v-border-color), calc(var(--v-border-opacity) * 1.4));
  stroke-width: 1px;
}

.wf-vue-flow :deep(.vue-flow__edge-text) {
  fill: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity));
  font-size: 11px;
  font-weight: 600;
}

.wf-vue-flow :deep(.vue-flow__controls) {
  overflow: hidden;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 8px;
  background-color: rgb(var(--v-theme-surface));
  box-shadow: 0 3px 12px rgba(0, 0, 0, 0.08);
}

.wf-vue-flow :deep(.vue-flow__controls-button) {
  border-block-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background-color: rgb(var(--v-theme-surface));
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity));
  fill: currentcolor;
}

.wf-vue-flow :deep(.vue-flow__controls-button:hover) {
  background-color: rgba(var(--v-theme-primary), 0.1);
}

.wf-vue-flow :deep(.vue-flow__minimap) {
  overflow: hidden;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 10px;
  background-color: rgb(var(--v-theme-surface));
  box-shadow: 0 3px 12px rgba(0, 0, 0, 0.08);
}

.wf-vue-flow :deep(.vue-flow__minimap-mask) {
  fill: rgba(var(--v-theme-on-surface), 0.06);
}

.wf-vue-flow :deep(.vue-flow__minimap-node) {
  fill: rgba(var(--v-theme-primary), 0.25);
  stroke: rgba(var(--v-theme-primary), 0.6);
}

.min-h-0 {
  min-block-size: 0;
}
</style>
