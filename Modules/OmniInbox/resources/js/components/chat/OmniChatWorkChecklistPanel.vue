<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối tab "Công việc" (bộ sườn 3 chặng + công việc
  phát sinh) trong sidebar Live Chat (`OmniChatWorkChecklistPanel.vue`),
  tách khỏi `OmniChatContextInfoTab.vue`.
  =====================================================================

  INPUT/OUTPUT CỦA COMPONENT:
  - INPUT : `workChecklist`, `workChecklistSaving`.
  - OUTPUT: Emit `toggleWorkStage`, `addTask`, `toggleTask`, `deleteTask`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, ref } from 'vue'

const props = defineProps({
  workChecklist: {
    type: Object,
    default: () => ({
      stages: [],
      extra_tasks: [],
      completed_stages_count: 0,
      total_stages_count: 3,
    }),
  },
  workChecklistSaving: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['toggleWorkStage', 'addTask', 'toggleTask', 'deleteTask'])

const newTaskTitle = ref('')

const workStages = computed(() => (Array.isArray(props.workChecklist?.stages) ? props.workChecklist.stages : []))
const extraTasks = computed(() => (Array.isArray(props.workChecklist?.extra_tasks) ? props.workChecklist.extra_tasks : []))
const completedStagesCount = computed(() => Number(props.workChecklist?.completed_stages_count || 0))
const totalStagesCount = computed(() => Number(props.workChecklist?.total_stages_count || workStages.value.length || 3))

const stageProgressPercent = computed(() => (
  totalStagesCount.value > 0
    ? Math.round((completedStagesCount.value / totalStagesCount.value) * 100)
    : 0
))

function submitTask() {
  const title = newTaskTitle.value.trim()
  if (!title)
    return

  emit('addTask', title)
  newTaskTitle.value = ''
}

function resetForm() {
  newTaskTitle.value = ''
}

defineExpose({ resetForm })
</script>

<template>
  <div>
    <div class="d-flex justify-space-between align-center mb-2">
      <span class="text-body-2 font-weight-medium text-high-emphasis">
        Bộ sườn 3 chặng hội thoại
      </span>
      <VChip
        size="x-small"
        :color="completedStagesCount === totalStagesCount ? 'success' : 'primary'"
        variant="tonal"
        label
      >
        {{ completedStagesCount }}/{{ totalStagesCount }} chặng
      </VChip>
    </div>

    <VProgressLinear
      :model-value="stageProgressPercent"
      :color="completedStagesCount === totalStagesCount ? 'success' : 'primary'"
      height="6"
      rounded
      class="mb-3"
    />

    <div class="d-flex flex-column gap-2 mb-4">
      <div
        v-for="stage in workStages"
        :key="stage.key"
        class="pa-2 rounded border d-flex align-start gap-2 cursor-pointer omni-soft-panel"
        :class="{ 'opacity-75': workChecklistSaving }"
        @click="emit('toggleWorkStage', stage)"
      >
        <VIcon
          :icon="stage.done ? 'tabler-square-check-filled' : 'tabler-square'"
          :color="stage.done ? 'success' : 'secondary'"
          size="19"
          class="mt-1 flex-shrink-0"
        />
        <div class="min-w-0 flex-grow-1">
          <div class="d-flex flex-wrap align-center justify-space-between gap-1">
            <span
              class="text-body-2 font-weight-medium"
              :class="stage.done ? 'text-decoration-line-through text-disabled' : 'text-high-emphasis'"
            >
              {{ stage.order }}. {{ stage.title }}
            </span>

            <VChip
              v-if="stage.source === 'staff'"
              size="x-small"
              color="primary"
              variant="tonal"
              label
              prepend-icon="tabler-lock"
            >
              Nhân viên chốt
            </VChip>
            <VChip
              v-else-if="stage.source === 'ai' && stage.done"
              size="x-small"
              color="success"
              variant="tonal"
              label
              prepend-icon="tabler-sparkles"
            >
              AI nhận diện
            </VChip>
          </div>
          <div class="text-caption text-medium-emphasis mt-1">
            {{ stage.description }}
          </div>
        </div>
      </div>
    </div>

    <VDivider class="mb-3" />

    <div class="text-body-2 font-weight-medium text-high-emphasis mb-2">
      Công việc phát sinh
    </div>

    <VForm @submit.prevent="submitTask">
      <AppTextField
        v-model="newTaskTitle"
        placeholder="Thêm công việc phát sinh rồi nhấn Enter..."
        :disabled="workChecklistSaving"
        class="mb-3"
      />
    </VForm>

    <div
      v-if="extraTasks.length"
      class="d-flex flex-column gap-2"
    >
      <div
        v-for="task in extraTasks"
        :key="task.id"
        class="d-flex align-center justify-space-between gap-2 text-body-2"
      >
        <div
          class="d-flex align-center gap-2 text-truncate min-w-0 cursor-pointer flex-grow-1"
          @click="emit('toggleTask', task.id)"
        >
          <VIcon
            :icon="task.done ? 'tabler-square-check-filled' : 'tabler-square'"
            :color="task.done ? 'primary' : 'secondary'"
            size="18"
            class="flex-shrink-0"
          />
          <span
            class="text-truncate"
            :class="task.done ? 'text-decoration-line-through text-disabled' : 'text-high-emphasis'"
          >
            {{ task.title }}
          </span>
        </div>

        <div class="d-flex align-center gap-1 flex-shrink-0">
          <span class="text-caption text-disabled">
            {{ task.time }}
          </span>
          <IconBtn
            size="x-small"
            color="secondary"
            aria-label="Xóa công việc"
            @click.stop="emit('deleteTask', task.id)"
          >
            <VIcon
              icon="tabler-trash"
              size="14"
            />
          </IconBtn>
        </div>
      </div>
    </div>
    <div
      v-else
      class="text-caption text-disabled"
    >
      Chưa có công việc phát sinh nào cho hội thoại này.
    </div>
  </div>
</template>

<style scoped>
.omni-soft-panel {
  background-color: rgba(var(--v-theme-on-surface), 0.02);
}

.min-w-0 {
  min-inline-size: 0;
}
</style>
