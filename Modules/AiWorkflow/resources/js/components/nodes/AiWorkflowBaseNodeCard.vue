<!--
  =====================================================================
  CHỨC NĂNG FILE: Khung thẻ Node chuẩn Vuexy Light/Dark cho `@vue-flow/core`
  (`AiWorkflowBaseNodeCard.vue`).
  =====================================================================
  CÁC HÀM/METHOD TRONG FILE: nodeMeta, execMeta, displayTitle, outputHandles,
  nodeErrors, isTraced, isVisitedTrace, isSelected; handleDotStyle.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể): id/type/data/catalog → thẻ và cổng nối theo theme.
  Hiển thị:
  - Header phân màu theo loại Node + huy hiệu `PHP · 0 token` / `AI Agent` / `Neo chờ`.
  - Chốt cắm đầu vào (`target` bên trái, ẩn với `trigger`) và danh sách chốt cắm
  đầu ra (`source` bên phải) căn thẳng hàng từng dòng nhãn nhánh.
  - Viền cảnh báo đỏ nếu Node có lỗi từ `WorkflowGraphValidator`, và viền sáng khi
  đang được chọn hoặc đang chạy trace.
  =====================================================================
-->
<script setup>
import { Handle, Position } from '@vue-flow/core'
import { computed } from 'vue'
import { useAiWorkflowStore } from '../../stores/aiWorkflow'
import { useAiWorkflowCanvasStore } from '../../stores/aiWorkflowCanvas'
import {
  AI_WORKFLOW_EXECUTION_MODE_META,
  getNodeOutputHandles,
  getWorkflowNodeMeta,
} from '../../utils/aiWorkflowMeta'

const props = defineProps({
  nodeId: { type: String, required: true },
  nodeType: { type: String, required: true },
  data: { type: Object, default: () => ({}) },
  selected: { type: Boolean, default: false },
  hideTargetHandle: { type: Boolean, default: false },
})

defineOptions({ name: 'AiWorkflowBaseNodeCard' })

const canvasStore = useAiWorkflowCanvasStore()
const store = useAiWorkflowStore()

const nodeMeta = computed(() => getWorkflowNodeMeta(props.nodeType, store.catalog.node_types))

const execMeta = computed(() => {
  return AI_WORKFLOW_EXECUTION_MODE_META[nodeMeta.value.executionMode]
    || AI_WORKFLOW_EXECUTION_MODE_META.php
})

const displayTitle = computed(() => props.data?.label || nodeMeta.value.shortLabel)

const outputHandles = computed(() => getNodeOutputHandles({
  id: props.nodeId,
  type: props.nodeType,
  data: props.data,
}, store.catalog.node_types))

const nodeErrors = computed(() => canvasStore.errorsByNodeId[props.nodeId] || [])

const isTraced = computed(() => canvasStore.activeTraceNodeId === props.nodeId)

const isVisitedTrace = computed(() => !isTraced.value && canvasStore.visitedTraceNodeIds.includes(props.nodeId))

const isSelected = computed(() => props.selected || canvasStore.selectedNodeId === props.nodeId)

/** INPUT: tên màu Vuetify. OUTPUT: màu cổng theo theme, không sửa dữ liệu. */
function handleDotStyle(colorName) {
  return {
    backgroundColor: `rgb(var(--v-theme-${colorName || 'primary'}))`,
    borderColor: 'rgb(var(--v-theme-surface))',
  }
}
</script>

<template>
  <div
    class="wf-node-card"
    :class="[
      `wf-node-card--${nodeMeta.color}`,
      {
        'wf-node-card--selected': isSelected,
        'wf-node-card--error': nodeErrors.length > 0,
        'wf-node-card--traced': isTraced,
        'wf-node-card--visited': isVisitedTrace,
      },
    ]"
  >
    <!-- Chốt cắm dây đầu vào bên trái -->
    <Handle
      v-if="!props.hideTargetHandle"
      id="in"
      type="target"
      :position="Position.Left"
      class="wf-node-handle wf-node-handle--target"
    />

    <!-- Header thẻ Node -->
    <div class="wf-node-card__header d-flex align-center justify-space-between gap-2 px-3 py-2">
      <div class="d-flex align-center gap-2 min-w-0">
        <VAvatar
          :color="nodeMeta.color"
          variant="tonal"
          size="30"
          rounded="lg"
          class="flex-shrink-0"
        >
          <VIcon
            :icon="nodeMeta.icon"
            size="17"
          />
        </VAvatar>

        <div class="min-w-0">
          <div class="text-body-2 font-weight-semibold text-high-emphasis text-truncate">
            {{ displayTitle }}
          </div>
          <div class="text-caption text-medium-emphasis line-height-1">
            {{ nodeMeta.shortLabel }}
          </div>
        </div>
      </div>

      <VChip
        size="x-small"
        :color="execMeta.color"
        variant="tonal"
        class="flex-shrink-0 font-weight-medium"
      >
        {{ execMeta.label }}
      </VChip>
    </div>

    <!-- Nội dung tóm tắt riêng của từng loại Node -->
    <div class="wf-node-card__body px-3 py-2">
      <slot />
    </div>

    <!-- Cảnh báo lỗi kiểm định trực tiếp trên mặt thẻ -->
    <div
      v-if="nodeErrors.length > 0"
      class="wf-node-card__error px-3 py-1 text-caption font-weight-medium"
    >
      {{ nodeErrors[0].message }}
    </div>

    <!-- Cụm cổng đầu ra bên phải -->
    <div
      v-if="outputHandles.length > 0"
      class="wf-node-card__ports py-1"
    >
      <div
        v-for="port in outputHandles"
        :key="port.key"
        class="wf-node-card__port-row"
      >
        <VChip
          size="x-small"
          :color="port.color"
          variant="tonal"
          class="font-weight-medium"
        >
          {{ port.label }}
        </VChip>

        <Handle
          :id="port.key"
          type="source"
          :position="Position.Right"
          class="wf-node-handle wf-node-handle--source"
          :style="handleDotStyle(port.color)"
        />
      </div>
    </div>

    <div
      v-else
      class="wf-node-card__terminal px-3 py-1 text-caption text-medium-emphasis text-end"
    >
      Điểm kết thúc nhánh
    </div>
  </div>
</template>

<style scoped>
.wf-node-card {
  position: relative;
  border: 1.5px solid rgba(var(--v-border-color), calc(var(--v-border-opacity) * 1.15));
  border-radius: 12px;
  background-color: rgb(var(--v-theme-surface));
  box-shadow: 0 4px 14px rgba(0, 0, 0, 0.06);
  inline-size: 282px;
  transition: border-color 0.16s ease, box-shadow 0.16s ease;
}

.wf-node-card:hover {
  border-color: rgba(var(--v-theme-primary), 0.55);
}

.wf-node-card--selected {
  border-color: rgb(var(--v-theme-primary)) !important;
  box-shadow: 0 0 0 3px rgba(var(--v-theme-primary), 0.2), 0 8px 22px rgba(0, 0, 0, 0.12);
}

.wf-node-card--error {
  border-color: rgb(var(--v-theme-error)) !important;
  box-shadow: 0 0 0 3px rgba(var(--v-theme-error), 0.16);
}

.wf-node-card--traced {
  border-color: rgb(var(--v-theme-success)) !important;
  box-shadow: 0 0 0 4px rgba(var(--v-theme-success), 0.28);
}

.wf-node-card--visited {
  border-color: rgba(var(--v-theme-success), 0.65) !important;
  box-shadow: 0 0 0 2px rgba(var(--v-theme-success), 0.14);
}

.wf-node-card__header {
  border-block-end: 1px solid rgba(var(--v-border-color), calc(var(--v-border-opacity) * 0.7));
  border-start-end-radius: 10px;
  border-start-start-radius: 10px;
  background-color: rgba(var(--v-theme-on-surface), 0.02);
}

.wf-node-card__body {
  min-block-size: 38px;
}

.wf-node-card__error {
  border-block-start: 1px solid rgba(var(--v-theme-error), 0.24);
  background-color: rgba(var(--v-theme-error), 0.1);
  color: rgb(var(--v-theme-error));
}

.wf-node-card__ports,
.wf-node-card__terminal {
  border-block-start: 1px dashed rgba(var(--v-border-color), calc(var(--v-border-opacity) * 0.85));
}

.wf-node-card__port-row {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: flex-end;
  min-block-size: 26px;
  padding-inline: 10px 14px;
}

.wf-node-handle {
  border: 2px solid rgb(var(--v-theme-surface)) !important;
  border-radius: 50% !important;
  block-size: 12px !important;
  inline-size: 12px !important;
}

.wf-node-handle--target {
  background-color: rgb(var(--v-theme-primary)) !important;
  inset-block-start: 26px !important;
  inset-inline-start: -7px !important;
  transform: translateY(-50%) !important;
}

.wf-node-handle--source {
  inset-block-start: 50% !important;
  inset-inline-end: -7px !important;
  transform: translateY(-50%) !important;
}

.min-w-0 {
  min-inline-size: 0;
}

.line-height-1 {
  line-height: 1.15;
}
</style>
