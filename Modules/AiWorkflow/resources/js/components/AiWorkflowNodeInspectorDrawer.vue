<!--
  =====================================================================
  CHỨC NĂNG FILE: Điều phối editor node, dây nối và cài đặt quy trình.
  CÁC HÀM/METHOD TRONG FILE: triggerOptions, variableHintTokens, activeCatalogNode; patchNodeData.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT: Canvas store, catalog.
  - OUTPUT: Cập nhật store, sự kiện validateExpression.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import { useAiWorkflowStore } from '../stores/aiWorkflow'
import { useAiWorkflowCanvasStore } from '../stores/aiWorkflowCanvas'
import { AI_WORKFLOW_TRIGGERS, getWorkflowNodeMeta } from '../utils/aiWorkflowMeta'
import AiWorkflowAgentStepEditor from './inspector/AiWorkflowAgentStepEditor.vue'
import AiWorkflowCollectBriefEditor from './inspector/AiWorkflowCollectBriefEditor.vue'
import AiWorkflowTriggerEditor from './inspector/AiWorkflowTriggerEditor.vue'
import AiWorkflowRouterEditor from './inspector/AiWorkflowRouterEditor.vue'
import AiWorkflowConditionEditor from './inspector/AiWorkflowConditionEditor.vue'
import AiWorkflowFollowupHandoffEditor from './inspector/AiWorkflowFollowupHandoffEditor.vue'
import AiWorkflowGlobalSettingsEditor from './inspector/AiWorkflowGlobalSettingsEditor.vue'
import AiWorkflowToolFieldsEditor from './inspector/AiWorkflowToolFieldsEditor.vue'
import AiWorkflowDynamicSchemaFields from './inspector/AiWorkflowDynamicSchemaFields.vue'

const emit = defineEmits(['validateExpression'])

defineOptions({ name: 'AiWorkflowNodeInspectorDrawer' })

const store = useAiWorkflowStore()
const canvasStore = useAiWorkflowCanvasStore()

const isVisible = computed(() => Boolean(canvasStore.inspectorMode))
const activeNode = computed(() => canvasStore.selectedNode)
const activeEdge = computed(() => canvasStore.selectedEdge)

const nodeMeta = computed(() => getWorkflowNodeMeta(activeNode.value?.type, store.catalog.node_types))

const nodeErrors = computed(() => {
  if (!activeNode.value?.id)
    return []

  return canvasStore.errorsByNodeId[activeNode.value.id] || []
})

const triggerOptions = computed(() => {
  if (store.catalog.triggers.length > 0) {
    return store.catalog.triggers.map(item => ({
      value: item.type,
      label: item.label || item.type,
    }))
  }

  return AI_WORKFLOW_TRIGGERS.map(item => ({
    value: item.value,
    label: item.label,
  }))
})

const variableHintTokens = computed(() => {
  const tokens = ['{{ message }}']
  for (const slot of canvasStore.declaredSlots)
    tokens.push(`{{ slots.${slot.key} }}`)

  for (const stKey of canvasStore.declaredStateKeys)
    tokens.push(`{{ state.${stKey} }}`)

  return tokens
})

const activeCatalogNode = computed(() => store.catalog.node_types.find(node => node.value === activeNode.value?.type))

/** INPUT: dữ liệu node cần đổi. OUTPUT: cập nhật store và làm mới cổng nối. */
function patchNodeData(patch) {
  if (!activeNode.value?.id)
    return

  canvasStore.updateNodeData(activeNode.value.id, patch)
}
</script>

<template>
  <aside
    v-if="isVisible"
    class="wf-inspector d-flex flex-column h-100"
  >
    <!-- 1. CHẾ ĐỘ CẤU HÌNH NODE -->
    <template v-if="canvasStore.inspectorMode === 'node' && activeNode">
      <div class="d-flex align-center justify-space-between gap-2 px-4 py-3 border-b">
        <div class="d-flex align-center gap-2 min-w-0">
          <VAvatar
            :color="nodeMeta.color"
            variant="tonal"
            size="32"
            rounded="lg"
          >
            <VIcon
              :icon="nodeMeta.icon"
              size="18"
            />
          </VAvatar>

          <div class="min-w-0">
            <div class="text-subtitle-2 font-weight-semibold text-high-emphasis text-truncate">
              {{ nodeMeta.label }}
            </div>
            <code class="text-caption text-medium-emphasis">{{ activeNode.id }}</code>
          </div>
        </div>

        <div class="d-flex align-center gap-1">
          <VBtn
            v-if="activeNode.type !== 'trigger'"
            icon="tabler-trash"
            variant="text"
            color="error"
            size="small"
            title="Xóa Node này"
            @click="canvasStore.removeNode(activeNode.id)"
          />
          <VBtn
            icon="tabler-x"
            variant="text"
            color="secondary"
            size="small"
            @click="canvasStore.closeInspector()"
          />
        </div>
      </div>

      <div class="wf-inspector__scroll flex-grow-1 pa-4 d-flex flex-column gap-4">
        <VAlert
          v-if="nodeErrors.length > 0"
          color="error"
          variant="tonal"
          density="compact"
        >
          <div
            v-for="(err, idx) in nodeErrors"
            :key="idx"
            class="text-caption"
          >
            • {{ err.message }}
          </div>
        </VAlert>

        <AppTextField
          :model-value="activeNode.data?.label || ''"
          label="Tiêu đề hiển thị trên thẻ Node"
          placeholder="Nhập tên bước dễ nhớ..."
          density="compact"
          @update:model-value="val => patchNodeData({ label: val })"
        />

        <VDivider />

        <AiWorkflowTriggerEditor
          v-if="activeNode.type === 'trigger'"
          :node-id="activeNode.id"
          :data="activeNode.data || {}"
          :trigger-options="triggerOptions"
          :has-agent-step="canvasStore.nodes.some(node => node.type === 'agent_step')"
          @patch="patchNodeData"
          @patch-workflow="canvasStore.updateWorkflowMeta"
        />
        <AiWorkflowRouterEditor
          v-else-if="activeNode.type === 'ai_router'"
          :data="activeNode.data || {}"
          @patch="patchNodeData"
        />
        <AiWorkflowCollectBriefEditor
          v-else-if="activeNode.type === 'collect_brief'"
          :data="activeNode.data || {}"
          :writing-profiles="store.catalog.writing_profiles"
          @patch="patchNodeData"
        />
        <AiWorkflowToolFieldsEditor
          v-else-if="['tool_action', 'ai_tool_action'].includes(activeNode.type)"
          :node-id="activeNode.id"
          :tool-kind="activeNode.type === 'ai_tool_action' ? 'ai' : 'php'"
          :data="activeNode.data || {}"
          :tools="store.catalog.tools"
          :variable-hints="variableHintTokens"
          @patch="patchNodeData"
        />
        <AiWorkflowConditionEditor
          v-else-if="activeNode.type === 'condition'"
          :key="activeNode.id"
          :data="activeNode.data || {}"
          :available-slots="canvasStore.declaredSlots"
          :available-state-keys="canvasStore.declaredStateKeys"
          @patch="patchNodeData"
          @validate-expression="emit('validateExpression')"
        />
        <AiWorkflowAgentStepEditor
          v-else-if="activeNode.type === 'agent_step'"
          :data="activeNode.data || {}"
          :agents="store.catalog.agents"
          :skills="store.catalog.skills"
          :tools="store.catalog.tools"
          :variable-hints="variableHintTokens"
          :available-slots="canvasStore.declaredSlots"
          :available-state-keys="canvasStore.declaredStateKeys"
          @patch="patchNodeData"
        />
        <AiWorkflowFollowupHandoffEditor
          v-else-if="['followup_wait', 'handoff_escalate'].includes(activeNode.type)"
          :type="activeNode.type"
          :data="activeNode.data || {}"
          @patch="patchNodeData"
        />
        <AiWorkflowDynamicSchemaFields
          v-else
          :schema="activeCatalogNode?.config_schema || []"
          :data="activeNode.data || {}"
          @patch="patchNodeData"
        />
      </div>
    </template>

    <!-- 2. CHẾ ĐỘ CẤU HÌNH DÂY NỐI (EDGE) -->
    <template v-else-if="canvasStore.inspectorMode === 'edge' && activeEdge">
      <div class="d-flex align-center justify-space-between px-4 py-3 border-b">
        <div>
          <div class="text-subtitle-2 font-weight-semibold text-high-emphasis">
            Cấu hình Dây nối (Edge)
          </div>
          <code class="text-caption text-medium-emphasis">{{ activeEdge.source }} → {{ activeEdge.target }}</code>
        </div>

        <VBtn
          icon="tabler-x"
          variant="text"
          color="secondary"
          size="small"
          @click="canvasStore.closeInspector()"
        />
      </div>

      <div class="pa-4 d-flex flex-column gap-4">
        <AppTextField
          :model-value="activeEdge.label || ''"
          label="Nhãn hiển thị trên dây nối"
          placeholder="Ví dụ: Đủ 3 thông số, Giá > 0đ..."
          density="compact"
          @update:model-value="val => canvasStore.updateEdgeLabel(activeEdge.id, val)"
        />

        <VBtn
          color="error"
          variant="tonal"
          prepend-icon="tabler-trash"
          @click="canvasStore.removeEdge(activeEdge.id)"
        >
          Xóa dây nối này
        </VBtn>
      </div>
    </template>

    <!-- 3. CHẾ ĐỘ CÀI ĐẶT CHUNG CỦA QUY TRÌNH -->
    <template v-else-if="canvasStore.inspectorMode === 'settings' && canvasStore.workflow">
      <div class="d-flex align-center justify-space-between px-4 py-3 border-b">
        <div class="text-subtitle-2 font-weight-semibold text-high-emphasis">
          Cài đặt Quy trình & Khung giờ Yên tĩnh
        </div>

        <VBtn
          icon="tabler-x"
          variant="text"
          color="secondary"
          size="small"
          @click="canvasStore.closeInspector()"
        />
      </div>

      <div class="wf-inspector__scroll flex-grow-1 pa-4 d-flex flex-column gap-4">
        <AiWorkflowGlobalSettingsEditor
          :workflow="canvasStore.workflow"
          @patch="canvasStore.updateWorkflowMeta"
        />
      </div>
    </template>
  </aside>
</template>

<style scoped>
.wf-inspector {
  border-inline-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background-color: rgb(var(--v-theme-surface));
  inline-size: 376px;
}

.wf-inspector__scroll {
  overflow-y: auto;
  align-content: flex-start;
}

/* Các App* của Vuexy gắn sẵn `flex-grow-1` (!important), khiến input bị kéo giãn chiều dọc
   và hở khoảng trắng lớn khi nằm trực tiếp trong container `d-flex flex-column`. */
.wf-inspector :deep(.flex-column > .app-text-field),
.wf-inspector :deep(.flex-column > .app-select),
.wf-inspector :deep(.flex-column > .app-autocomplete),
.wf-inspector :deep(.flex-column > .app-textarea),
.wf-inspector :deep(.flex-column > .v-input) {
  flex: 0 0 auto !important;
}

.wf-inspector :deep(.flex-column > *) {
  flex-shrink: 0;
}

.min-w-0 {
  min-inline-size: 0;
}
</style>
