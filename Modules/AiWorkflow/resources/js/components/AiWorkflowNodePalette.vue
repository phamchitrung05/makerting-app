<!--
  =====================================================================
  CHỨC NĂNG FILE: Ngăn kéo-thả node theo catalog bên trái Bảng vẽ Canvas
  (`AiWorkflowNodePalette.vue`).
  =====================================================================
  CÁC HÀM/METHOD TRONG FILE: groupsWithItems; onDragStart.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể): catalogNodes → nhóm UI, addNode và MIME kéo-thả.
  Chia 4 nhóm rõ ràng: Kích hoạt, Trí tuệ AI, Công cụ & Logic PHP,
  Chờ & Chuyển giao. Hỗ trợ cả kéo-thả (`dragstart`) vào vị trí con trỏ
  lẫn click 1 chạm để thêm nhanh vào giữa màn hình.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, shallowRef } from 'vue'
import {
  AI_WORKFLOW_EXECUTION_MODE_META,
  AI_WORKFLOW_PALETTE_GROUPS,
  getWorkflowNodeMeta,
  normalizeAiWorkflowGroup,
} from '../utils/aiWorkflowMeta'

const props = defineProps({
  catalogNodes: { type: Array, default: () => [] },
})

const emit = defineEmits(['addNode'])

defineOptions({ name: 'AiWorkflowNodePalette' })

const keyword = shallowRef('')

// Gom toàn bộ catalog vào bốn nhóm; dữ liệu tĩnh chỉ dùng khi catalog chưa tải.
const groupsWithItems = computed(() => {
  const q = String(keyword.value || '').trim().toLowerCase()

  const source = props.catalogNodes.length ? props.catalogNodes : AI_WORKFLOW_PALETTE_GROUPS.flatMap(group =>
    group.types.map(value => ({ value, group_key: group.key })),
  )

  return AI_WORKFLOW_PALETTE_GROUPS.map(group => ({
    ...group,
    items: source.filter(node => normalizeAiWorkflowGroup(node.group_key) === group.key)
      .map(node => ({ type: node.value, ...getWorkflowNodeMeta(node.value, props.catalogNodes) }))
      .filter(item => !q || [item.label, item.description, item.type].some(text => String(text).toLowerCase().includes(q))),
  })).filter(group => group.items.length)
})

/** INPUT: sự kiện kéo và loại node. OUTPUT: MIME kéo-thả cho Canvas. */
function onDragStart(event, nodeType) {
  if (!event.dataTransfer)
    return

  event.dataTransfer.setData('application/ai-workflow-node', nodeType)
  event.dataTransfer.effectAllowed = 'move'
}
</script>

<template>
  <aside class="wf-palette d-flex flex-column h-100">
    <div class="px-3 pt-3 pb-2">
      <div class="text-subtitle-2 font-weight-semibold text-high-emphasis mb-2">
        Thư viện Khối xử lý (Nodes)
      </div>

      <AppTextField
        v-model="keyword"
        placeholder="Tìm nhanh loại Node..."
        prepend-inner-icon="tabler-search"
        clearable
        density="compact"
        hide-details
      />
    </div>

    <VDivider />

    <div class="wf-palette__scroll flex-grow-1 pa-3">
      <div
        v-for="group in groupsWithItems"
        :key="group.key"
        class="mb-4"
      >
        <div class="text-caption font-weight-bold text-uppercase text-disabled mb-2">
          {{ group.title }}
        </div>

        <div class="d-flex flex-column gap-2">
          <div
            v-for="item in group.items"
            :key="item.type"
            class="wf-palette-item pa-2 rounded-lg cursor-grab"
            draggable="true"
            title="Kéo vào bảng vẽ hoặc bấm để thêm nhanh"
            @dragstart="e => onDragStart(e, item.type)"
            @click="emit('addNode', item.type)"
          >
            <div class="d-flex align-start gap-2">
              <VAvatar
                :color="item.color"
                variant="tonal"
                size="30"
                rounded="lg"
                class="flex-shrink-0 mt-1"
              >
                <VIcon
                  :icon="item.icon"
                  size="16"
                />
              </VAvatar>

              <div class="min-w-0 flex-grow-1">
                <div class="d-flex align-center justify-space-between gap-1">
                  <span class="text-body-2 font-weight-semibold text-high-emphasis text-truncate">
                    {{ item.shortLabel }}
                  </span>

                  <VChip
                    size="x-small"
                    :color="AI_WORKFLOW_EXECUTION_MODE_META[item.executionMode]?.color || 'info'"
                    variant="tonal"
                  >
                    {{ AI_WORKFLOW_EXECUTION_MODE_META[item.executionMode]?.label || 'PHP' }}
                  </VChip>
                </div>

                <div class="text-caption text-medium-emphasis wf-palette-item__desc mt-1">
                  {{ item.description }}
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>

      <div class="text-caption text-disabled text-center pt-1">
        Kéo thẻ thả vào bảng vẽ hoặc bấm để thêm nhanh
      </div>
    </div>
  </aside>
</template>

<style scoped>
.wf-palette {
  border-inline-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background-color: rgb(var(--v-theme-surface));
  inline-size: 270px;
}

.wf-palette__scroll {
  overflow-y: auto;
}

.wf-palette-item {
  border: 1px solid rgba(var(--v-border-color), calc(var(--v-border-opacity) * 0.9));
  background-color: rgba(var(--v-theme-on-surface), 0.015);
  transition: border-color 0.15s ease, background-color 0.15s ease, transform 0.15s ease;
  user-select: none;
}

.wf-palette-item:hover {
  border-color: rgba(var(--v-theme-primary), 0.55);
  background-color: rgba(var(--v-theme-primary), 0.04);
  transform: translateY(-1px);
}

.wf-palette-item__desc {
  display: -webkit-box;
  overflow: hidden;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  line-height: 1.35;
}

.cursor-grab {
  cursor: grab;
}

.cursor-grab:active {
  cursor: grabbing;
}

.min-w-0 {
  min-inline-size: 0;
}
</style>
