<!--
  =====================================================================
  CHỨC NĂNG FILE: Ghép Toolbar, Palette, VueFlow, Inspector và Sandbox.
  CÁC HÀM/METHOD TRONG FILE: nodeTypes, patternColor; currentFlowViewport.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT: route ID, catalog và Canvas store.
  - OUTPUT: Canvas với chín node lõi và fallback động cho Plugin Node;
  truyền isDirty cho phiên bản, khởi tạo Sandbox riêng theo workflowId.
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
import { computed, markRaw, shallowRef } from 'vue'
import { useRoute } from 'vue-router'
import { useTheme } from 'vuetify'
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
import { useAiWorkflowStore } from '../stores/aiWorkflow'
import { useAiWorkflowCanvasStore } from '../stores/aiWorkflowCanvas'

import AiWorkflowAiToolActionNode from '../components/nodes/AiWorkflowAiToolActionNode.vue'
import AiWorkflowGenericPluginNode from '../components/nodes/AiWorkflowGenericPluginNode.vue'
import { useAiWorkflowCanvasActions } from '../composables/useAiWorkflowCanvasActions'
import { useAiWorkflowCanvasInteraction } from '../composables/useAiWorkflowCanvasInteraction'

defineOptions({ name: 'AiWorkflowCanvasWorkspace' })

const CANVAS_ID = 'ai-workflow-canvas'
const route = useRoute()
const theme = useTheme()
const store = useAiWorkflowStore()
const canvasStore = useAiWorkflowCanvasStore()
const flow = useVueFlow(CANVAS_ID)
const paletteOpen = shallowRef(true)
const versionsDialogOpen = shallowRef(false)
const workflowId = computed(() => Number(route.params.id || 0))
const patternColor = computed(() => theme.global.current.value.dark ? 'rgba(255, 255, 255, 0.14)' : 'rgba(47, 43, 61, 0.16)')

/** INPUT: không có. OUTPUT: viewport đang hiển thị, dùng khi lưu/kiểm định. */
function currentFlowViewport() {
  return flow.toObject()?.viewport || canvasStore.viewport
}

const { validationDialogOpen, handleValidateGraph, handleSaveDraft, handlePublish, handleEnsureSavedForSandbox, handleOpenRuns, goBackList } = useAiWorkflowCanvasActions({ store, canvasStore, workflowId, currentFlowViewport })
const { sandboxOpen, initialLoading, stopTrace, handleAddNodeByClick, onDragOver, onDrop, onNodesChange, onEdgesChange, onNodeDragStop, handleAutoLayout, handleFocusErrorNode, handleTraceSteps, handleOpenSandbox, onVersionsUpdated } = useAiWorkflowCanvasInteraction({ store, canvasStore, workflowId, flow, currentFlowViewport })

const builtinNodeTypes = {
  trigger: markRaw(AiWorkflowTriggerNode),
  ai_router: markRaw(AiWorkflowRouterNode),
  collect_brief: markRaw(AiWorkflowCollectBriefNode),
  ai_tool_action: markRaw(AiWorkflowAiToolActionNode),
  tool_action: markRaw(AiWorkflowToolActionNode),
  condition: markRaw(AiWorkflowConditionNode),
  agent_step: markRaw(AiWorkflowAgentStepNode),
  followup_wait: markRaw(AiWorkflowFollowupNode),
  handoff_escalate: markRaw(AiWorkflowHandoffNode),
}

const nodeTypes = computed(() => {
  const types = { ...builtinNodeTypes }
  for (const node of store.catalog.node_types) {
    if (node.value && !Object.hasOwn(types, node.value))
      types[node.value] = markRaw(AiWorkflowGenericPluginNode)
  }

  return types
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
      <!-- Cột trái: Thư viện Node theo catalog kéo-thả -->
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
          snap-to-grid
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
        :key="workflowId"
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
      :is-dirty="canvasStore.isDirty"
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
