<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối tổng quan tiến độ (Vòng chia 28 vạch + Linear Progress)
  trong `TaskRunDetailDialog.vue`.
  =====================================================================

  Hiển thị phần trăm hoàn thành bằng vòng SVG 28 vạch theo CSS theme token,
  số bước đã hoàn tất, thời lượng chạy, thanh tiến trình ngang và pill
  trạng thái hiện tại.

  CÁC HÀM/COMPUTED TRONG FILE:
  - Computed: activeGaugeTicks.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `progressValue`, `doneStepsCount`, `totalStepsCount`,
  `elapsedText`, `statusMeta`, `lastMessage`.
  - OUTPUT: Hiển thị thuần (read-only).
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import { TASK_GAUGE_TICKS } from '../utils/taskRunUi'

const props = defineProps({
  progressValue: {
    type: Number,
    default: 0,
  },
  doneStepsCount: {
    type: Number,
    default: 0,
  },
  totalStepsCount: {
    type: Number,
    default: 0,
  },
  elapsedText: {
    type: String,
    default: '—',
  },
  statusMeta: {
    type: Object,
    required: true,
  },
  lastMessage: {
    type: String,
    default: '',
  },
})

const activeGaugeTicks = computed(() => Math.round((props.progressValue / 100) * TASK_GAUGE_TICKS))
</script>

<template>
  <VSheet
    border
    rounded
    class="task-progress-hero overflow-hidden"
  >
    <div class="pa-4 d-flex align-center flex-wrap gap-4">
      <!-- Vòng tiến độ chia 28 vạch dùng CSS theme token -->
      <div class="task-segmented-gauge position-relative d-flex align-center justify-center flex-shrink-0">
        <svg
          width="96"
          height="96"
          viewBox="0 0 100 100"
        >
          <g transform="translate(50, 50)">
            <rect
              v-for="tick in TASK_GAUGE_TICKS"
              :key="tick"
              x="-2"
              y="-44"
              width="4"
              height="10"
              rx="2"
              :class="tick <= activeGaugeTicks ? 'gauge-tick--active' : 'gauge-tick--idle'"
              :transform="`rotate(${(tick - 1) * (360 / TASK_GAUGE_TICKS)})`"
            />
          </g>
        </svg>

        <div class="task-gauge-center text-subtitle-1 font-weight-medium tabular-nums">
          {{ progressValue }}%
        </div>
      </div>

      <!-- Thanh tiến độ ngang & trạng thái hiện tại -->
      <div class="task-hero-content flex-grow-1">
        <div class="d-flex justify-space-between align-center flex-wrap gap-2 mb-3">
          <div class="text-subtitle-1 font-weight-medium tabular-nums">
            Đã xử lý {{ doneStepsCount }} / {{ totalStepsCount }} bước
          </div>

          <VChip
            size="small"
            :color="statusMeta.color"
            variant="tonal"
            prepend-icon="tabler-clock"
          >
            Thời lượng: {{ elapsedText }}
          </VChip>
        </div>

        <VProgressLinear
          :model-value="progressValue"
          :color="statusMeta.color"
          height="10"
          rounded
          class="mb-3"
        />

        <VSheet
          border
          rounded
          class="px-3 py-2 d-inline-flex align-center gap-2 task-current-pill"
        >
          <VIcon
            icon="tabler-activity-heartbeat"
            :color="statusMeta.color"
            size="16"
            class="flex-shrink-0"
          />
          <span class="text-caption text-medium-emphasis text-truncate">
            Trạng thái hiện tại:
            <span class="text-high-emphasis font-weight-medium">
              {{ lastMessage || statusMeta.label }}
            </span>
          </span>
        </VSheet>
      </div>
    </div>

    <VDivider />

    <div class="px-4 py-2 d-flex align-center gap-2 text-caption text-medium-emphasis">
      <VIcon
        icon="tabler-info-circle"
        color="primary"
        size="16"
        class="flex-shrink-0"
      />
      <span>Bạn có thể tiếp tục làm việc, hệ thống sẽ xử lý nền và cập nhật tự động.</span>
    </div>
  </VSheet>
</template>

<style scoped>
.task-hero-content {
  min-inline-size: 0;
  overflow: hidden;
}

.task-progress-hero {
  background-color: rgba(var(--v-theme-primary), 0.05);
}

.task-segmented-gauge {
  inline-size: 96px;
  block-size: 96px;
}

.gauge-tick--active {
  fill: rgb(var(--v-theme-primary));
}

.gauge-tick--idle {
  fill: rgba(var(--v-theme-primary), 0.2);
}

.task-gauge-center {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
}

.task-current-pill {
  max-inline-size: 100%;
}

.tabular-nums {
  font-variant-numeric: tabular-nums;
}
</style>
