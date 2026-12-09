<!--
  =====================================================================
  CHỨC NĂNG FILE: Thẻ Timeline Tree hiển thị các bước xử lý của tiến trình
  trong `TaskRunDetailDialog.vue`.
  =====================================================================

  Hiển thị danh sách bước theo `VTimeline`, hỗ trợ đóng/mở nhánh con từng bước
  hoặc mở rộng/thu gọn toàn bộ cây.

  CÁC HÀM/COMPUTED TRONG FILE:
  - stepMeta(status): Lấy metadata màu/icon cho từng trạng thái bước.
  - isStepExpanded(id) / toggleStepExpand(id) / toggleAllSteps() / resetExpanded().

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `steps` (Array lifecycleSteps).
  - OUTPUT: Expose `resetExpanded()` cho dialog cha khi đóng.
  =====================================================================
-->
<script setup>
import { computed, ref } from 'vue'
import { TASK_STEP_STATUS_META } from '../utils/taskRunUi'

const props = defineProps({
  steps: {
    type: Array,
    default: () => [],
  },
})

const expandedStepIds = ref([])

const allStepsExpanded = computed(() => {
  const expandable = props.steps.filter(step => step.children?.length > 0)

  return expandable.length > 0 && expandable.every(step => expandedStepIds.value.includes(step.id))
})

function stepMeta(status) {
  return TASK_STEP_STATUS_META[status] || TASK_STEP_STATUS_META.pending
}

function isStepExpanded(stepId) {
  return expandedStepIds.value.includes(stepId)
}

function toggleStepExpand(stepId) {
  if (expandedStepIds.value.includes(stepId))
    expandedStepIds.value = expandedStepIds.value.filter(id => id !== stepId)
  else
    expandedStepIds.value = [...expandedStepIds.value, stepId]
}

function toggleAllSteps() {
  if (allStepsExpanded.value) {
    expandedStepIds.value = []

    return
  }

  expandedStepIds.value = props.steps
    .filter(step => step.children?.length > 0)
    .map(step => step.id)
}

function resetExpanded() {
  expandedStepIds.value = []
}

defineExpose({ resetExpanded })
</script>

<template>
  <VSheet
    border
    rounded
    class="pa-4 h-100 d-flex flex-column"
  >
    <div class="d-flex align-center justify-space-between flex-wrap gap-2 mb-4 flex-shrink-0">
      <div class="d-flex align-center gap-2">
        <VIcon
          icon="tabler-git-branch"
          color="primary"
          size="18"
        />
        <span class="text-subtitle-1 font-weight-medium">
          Các bước xử lý
        </span>
        <span class="text-caption text-medium-emphasis">
          ({{ steps.length }} bước)
        </span>
      </div>

      <VBtn
        v-if="steps.some(step => step.children?.length > 0)"
        size="x-small"
        variant="text"
        color="primary"
        :prepend-icon="allStepsExpanded ? 'tabler-fold-up' : 'tabler-fold-down'"
        @click="toggleAllSteps"
      >
        {{ allStepsExpanded ? 'Thu gọn cây' : 'Mở rộng cây' }}
      </VBtn>
    </div>

    <div class="task-steps-scroll">
      <VTimeline
        side="end"
        align="start"
        truncate-line="both"
        density="compact"
        line-inset="9"
        class="task-timeline-tree"
      >
        <VTimelineItem
          v-for="step in steps"
          :key="step.id"
          :dot-color="stepMeta(step.status).color"
          size="small"
        >
          <template #icon>
            <VIcon
              :icon="stepMeta(step.status).icon"
              :class="{ 'task-spin': step.status === 'processing' }"
              size="14"
            />
          </template>

          <div class="task-tree-node">
            <!-- Nút bước cha (bấm để đóng/mở nhánh con) -->
            <VSheet
              border
              rounded
              class="task-step-card pa-3 d-flex align-center justify-space-between gap-2"
              :class="{
                'task-step-card--active': step.status === 'processing',
                'task-step-card--expandable': step.children?.length > 0,
              }"
              @click="step.children?.length ? toggleStepExpand(step.id) : null"
            >
              <div class="task-step-info d-flex align-center gap-2">
                <VIcon
                  v-if="step.children?.length"
                  :icon="isStepExpanded(step.id) ? 'tabler-chevron-down' : 'tabler-chevron-right'"
                  size="16"
                  class="text-medium-emphasis flex-shrink-0"
                />

                <VAvatar
                  :color="stepMeta(step.status).color"
                  variant="tonal"
                  size="32"
                  rounded
                  class="flex-shrink-0"
                >
                  <VIcon
                    :icon="step.icon"
                    size="17"
                  />
                </VAvatar>

                <div class="task-step-text">
                  <div class="text-body-2 font-weight-medium text-truncate">
                    {{ step.title }}
                  </div>
                  <div class="text-caption text-medium-emphasis text-truncate">
                    {{ step.subtitle }}
                  </div>
                </div>
              </div>

              <div class="flex-shrink-0 text-end">
                <VChip
                  v-if="step.status === 'processing'"
                  size="x-small"
                  color="primary"
                  variant="tonal"
                  label
                >
                  Đang xử lý
                </VChip>
                <span
                  v-else
                  class="text-caption text-medium-emphasis tabular-nums"
                >
                  {{ step.time }}
                </span>
              </div>
            </VSheet>

            <!-- Các nhánh con trong Timeline Tree -->
            <div
              v-if="step.children?.length && isStepExpanded(step.id)"
              class="task-tree-branches d-flex flex-column gap-2"
            >
              <div
                v-for="child in step.children"
                :key="child.id"
                class="task-tree-leaf d-flex align-center justify-space-between gap-2"
              >
                <div class="task-tree-leaf__main d-flex align-center gap-2">
                  <span
                    class="task-tree-leaf__dot flex-shrink-0"
                    :class="`task-log-dot--${stepMeta(child.status).color}`"
                  />
                  <span class="text-caption text-medium-emphasis flex-shrink-0">
                    {{ child.title }}:
                  </span>
                  <span
                    class="text-caption font-weight-medium text-truncate"
                    :title="child.value"
                  >
                    {{ child.value }}
                  </span>
                </div>

                <span
                  v-if="child.time"
                  class="text-caption text-medium-emphasis flex-shrink-0 tabular-nums"
                >
                  {{ child.time }}
                </span>
              </div>
            </div>
          </div>
        </VTimelineItem>
      </VTimeline>
    </div>
  </VSheet>
</template>

<style scoped>
.task-tree-node,
.task-step-info,
.task-step-text,
.task-tree-leaf__main {
  min-inline-size: 0;
  overflow: hidden;
}

.task-steps-scroll {
  block-size: 608px;
  max-block-size: 608px;
  overflow-y: auto;
  overflow-x: hidden;
  padding-inline-end: 6px;
  overscroll-behavior: contain;
}

@media (max-width: 959px) {
  .task-steps-scroll {
    block-size: auto;
    max-block-size: 502px;
  }
}

.task-timeline-tree :deep(.v-timeline-item__body) {
  inline-size: 100%;
  min-inline-size: 0;
}

.task-step-card--expandable {
  cursor: pointer;
}

.task-step-card--active {
  border-color: rgba(var(--v-theme-primary), 0.5) !important;
  background-color: rgba(var(--v-theme-primary), 0.06);
}

.task-tree-branches {
  margin-inline-start: 16px;
  margin-block-start: 8px;
  padding-inline-start: 16px;
  border-inline-start: 1.5px dashed rgba(var(--v-border-color), var(--v-border-opacity));
}

.task-tree-leaf {
  position: relative;
  padding-block: 4px;
  padding-inline: 10px;
  border-radius: 6px;
  background-color: rgba(var(--v-theme-on-surface), 0.03);
}

.task-tree-leaf::before {
  content: '';
  position: absolute;
  inset-inline-start: -16px;
  inset-block-start: 50%;
  inline-size: 12px;
  border-block-start: 1.5px dashed rgba(var(--v-border-color), var(--v-border-opacity));
}

.task-tree-leaf__dot {
  inline-size: 6px;
  block-size: 6px;
  border-radius: 50%;
  display: inline-block;
}

.task-log-dot--primary { background-color: rgb(var(--v-theme-primary)); }
.task-log-dot--info { background-color: rgb(var(--v-theme-info)); }
.task-log-dot--success { background-color: rgb(var(--v-theme-success)); }
.task-log-dot--warning { background-color: rgb(var(--v-theme-warning)); }
.task-log-dot--error { background-color: rgb(var(--v-theme-error)); }
.task-log-dot--secondary { background-color: rgb(var(--v-theme-secondary)); }

.tabular-nums {
  font-variant-numeric: tabular-nums;
}

@keyframes taskSpin {
  from { transform: rotate(0deg); }
  to { transform: rotate(360deg); }
}

.task-spin {
  animation: taskSpin 1.8s linear infinite;
}
</style>
