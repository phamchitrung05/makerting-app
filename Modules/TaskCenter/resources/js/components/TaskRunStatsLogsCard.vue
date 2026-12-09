<!--
  =====================================================================
  CHỨC NĂNG FILE: Thẻ thống kê 2x2, Nhật ký hệ thống và tùy chọn thông báo
  trong `TaskRunDetailDialog.vue`.
  =====================================================================

  Gồm 3 khối trong cột phải:
  1. 4 thẻ thống kê tiến trình (`statCards`).
  2. Nhật ký hệ thống kèm segmented toggle sắp xếp mới nhất / cũ nhất.
  3. Công tắc gửi thông báo và tự đóng panel từ `useTaskCenterStore`.

  CÁC HÀM/COMPUTED TRONG FILE:
  - Computed: displayedLogs.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `detail` (Object), `statCards` (Array).
  - OUTPUT: Đọc & cập nhật `store.preferences`.
  =====================================================================
-->
<script setup>
import { computed, ref } from 'vue'
import { useTaskCenterStore } from '../stores/taskCenter'
import { TASK_LOG_SORT_OPTIONS, buildTaskLogs } from '../utils/taskRunUi'

const props = defineProps({
  detail: {
    type: Object,
    required: true,
  },
  statCards: {
    type: Array,
    default: () => [],
  },
})

const store = useTaskCenterStore()
const logOrder = ref('latest')

const displayedLogs = computed(() => {
  const logs = buildTaskLogs(props.detail)

  return logOrder.value === 'latest' ? [...logs].reverse() : logs
})
</script>

<template>
  <VSheet
    border
    rounded
    class="pa-4 h-100 d-flex flex-column justify-space-between gap-4"
  >
    <div>
      <!-- 1. Thông tin tiến trình (2x2) -->
      <div class="mb-4">
        <div class="d-flex align-center gap-2 mb-3">
          <VIcon
            icon="tabler-chart-bar"
            color="primary"
            size="18"
          />
          <span class="text-subtitle-1 font-weight-medium">
            Thông tin tiến trình
          </span>
        </div>

        <VRow dense>
          <VCol
            v-for="stat in statCards"
            :key="stat.label"
            cols="6"
          >
            <VSheet
              border
              rounded
              class="pa-3 d-flex align-center gap-3"
            >
              <VAvatar
                :color="stat.color"
                variant="tonal"
                size="34"
                rounded
                class="flex-shrink-0"
              >
                <VIcon
                  :icon="stat.icon"
                  size="18"
                />
              </VAvatar>
              <div class="task-stat-text">
                <div class="text-caption text-medium-emphasis text-truncate">
                  {{ stat.label }}
                </div>
                <div class="text-body-1 font-weight-medium text-truncate tabular-nums">
                  {{ stat.value }}
                </div>
              </div>
            </VSheet>
          </VCol>
        </VRow>
      </div>

      <!-- 2. Nhật ký hệ thống -->
      <div>
        <div class="d-flex justify-space-between align-center gap-2 mb-2">
          <div class="d-flex align-center gap-2">
            <VIcon
              icon="tabler-clipboard-text"
              color="primary"
              size="18"
            />
            <span class="text-body-1 font-weight-medium">
              Nhật ký hệ thống
            </span>
          </div>

          <!-- Segmented Toggle theo chuẩn Kiến trúc 3.4 -->
          <div class="task-segmented-sort d-inline-flex pa-1 rounded border">
            <VBtn
              v-for="opt in TASK_LOG_SORT_OPTIONS"
              :key="opt.value"
              size="x-small"
              :variant="logOrder === opt.value ? 'flat' : 'text'"
              :color="logOrder === opt.value ? 'primary' : 'secondary'"
              @click="logOrder = opt.value"
            >
              {{ opt.label }}
            </VBtn>
          </div>
        </div>

        <VSheet
          border
          rounded
          class="pa-3 d-flex flex-column gap-2"
        >
          <div
            v-if="displayedLogs.length === 0"
            class="text-caption text-medium-emphasis text-center py-2"
          >
            Chưa ghi nhận nhật ký cho tiến trình này.
          </div>

          <div
            v-for="(log, idx) in displayedLogs"
            :key="idx"
            class="d-flex align-center justify-space-between gap-2 text-caption"
          >
            <div class="task-log-message d-flex align-center gap-2">
              <span
                class="task-log-dot flex-shrink-0"
                :class="`task-log-dot--${log.color}`"
              />
              <span class="text-truncate">{{ log.message }}</span>
            </div>
            <span class="text-medium-emphasis flex-shrink-0 tabular-nums">
              {{ log.time }}
            </span>
          </div>
        </VSheet>
      </div>
    </div>

    <!-- 3. Tùy chọn thông báo & tự động đóng -->
    <div>
      <VDivider class="mb-3" />

      <div class="d-flex align-center justify-space-between mb-2">
        <div class="d-flex align-center gap-2 text-body-2">
          <VIcon
            icon="tabler-bell"
            color="primary"
            size="18"
          />
          <span>Gửi thông báo khi hoàn tất</span>
        </div>
        <VSwitch
          v-model="store.preferences.notifyOnComplete"
          color="primary"
        />
      </div>

      <VCheckbox
        v-model="store.preferences.autoCloseOnDone"
        label="Tự đóng panel tiến trình khi hoàn tất"
        color="primary"
      />
    </div>
  </VSheet>
</template>

<style scoped>
.task-stat-text,
.task-log-message {
  min-inline-size: 0;
  overflow: hidden;
}

.task-log-dot {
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
</style>
