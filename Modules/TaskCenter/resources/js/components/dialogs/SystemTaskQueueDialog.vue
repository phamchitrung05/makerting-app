<!--
  =====================================================================
  CHỨC NĂNG FILE: Khay theo dõi tiến trình nền trong ngày — góc dưới phải Admin.
  =====================================================================

  - Giữ nguyên ô bong bóng (FAB) góc dưới phải hiển thị badge số tác vụ đang chạy/chờ.
  - Bấm vào mở panel nổi (960px, chiều cao cố định 460px gồm 3 tab "Tiến trình AI", "AI Tự Học" và "Tiến trình thường"), tự reset qua 00:00 (riêng "AI Tự Học" tự ẩn task xong và giữ task lỗi chờ thử lại).
  - Mỗi dòng hiển thị tiêu đề cắt `...` khi dài, thanh tiến trình + % thẳng hàng,
  nút "Xem" mở TaskRunDetailDialog (chuẩn AppDialogLayout) và nút "Hủy".

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - tabCount(key) / tabActiveCount(key): đếm số tác vụ theo tab AI / Thường.
  - toggle()                           : đóng/mở panel nổi và kích hoạt polling.
  - cancel(task)                       : gọi store.cancelTask hủy tác vụ đang chạy.
  - openDetail(task)                   : mở TaskRunDetailDialog cho tác vụ được chọn.
  - activeCount / visibleItems / formattedDayLabel: dữ liệu hiển thị theo tab & ngày.
  - watcher activeCount                : tự đóng panel khi xong nếu preferences.autoCloseOnDone bật.

  INPUT/OUTPUT CỦA COMPONENT:
  - INPUT : đọc dữ liệu từ useTaskCenterStore (không props).
  - OUTPUT: render FAB + panel nổi + TaskRunDetailDialog; không emit ra ngoài.
  =====================================================================
-->
<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useTaskCenterStore } from '../../stores/taskCenter'
import {
  DEFAULT_TASK_POLL_MS,
  TASK_TAB_ITEMS,
  canCancelTask,
  canRetryTask,
  formatTaskTime,
  getTaskStatusMeta,
  isActiveTaskStatus,
} from '../../utils/taskRunUi'
import TaskRunDetailDialog from './TaskRunDetailDialog.vue'

const store = useTaskCenterStore()
const open = ref(false)
const activeTab = ref('ai')
const retryingId = ref(null)

const detailOpen = ref(false)
const selectedTaskId = ref(null)
const selectedTask = ref(null)

const activeCount = computed(() => store.activeCount)
const todayCount = computed(() => store.todayCount)
const aiTasks = computed(() => store.aiTasks)
const aiLearningTasks = computed(() => store.aiLearningTasks)
const aiLearningFailedCount = computed(() => store.aiLearningFailedCount)
const normalTasks = computed(() => store.normalTasks)

const aiActiveCount = computed(() => aiTasks.value.filter(i => isActiveTaskStatus(i.status)).length)
const aiLearningActiveCount = computed(() => aiLearningTasks.value.filter(i => isActiveTaskStatus(i.status)).length)
const normalActiveCount = computed(() => normalTasks.value.filter(i => isActiveTaskStatus(i.status)).length)

const fabBadgeCount = computed(() => activeCount.value + aiLearningFailedCount.value)

const visibleItems = computed(() => {
  if (activeTab.value === 'ai')
    return aiTasks.value
  if (activeTab.value === 'ai_learning')
    return aiLearningTasks.value

  return normalTasks.value
})

const activeTabMeta = computed(() => (
  TASK_TAB_ITEMS.find(t => t.key === activeTab.value) || TASK_TAB_ITEMS[0]
))

const formattedDayLabel = computed(() => {
  if (!store.dayKey)
    return 'hôm nay'

  const parts = store.dayKey.split('-')
  if (parts.length !== 3)
    return store.dayKey

  return `${parts[2]}/${parts[1]}/${parts[0]}`
})

/**
 * =====================================================================
 * CHỨC NĂNG: Trả tổng số tác vụ hiển thị trên badge từng tab.
 * =====================================================================
 * INPUT: key ('ai' | 'normal'). OUTPUT: number. SIDE EFFECT: không.
 * =====================================================================
 */
function tabCount(key) {
  if (key === 'ai')
    return aiTasks.value.length
  if (key === 'ai_learning')
    return aiLearningTasks.value.length

  return normalTasks.value.length
}

/**
 * =====================================================================
 * CHỨC NĂNG: Trả số tác vụ đang queued/running trong tab tương ứng.
 * =====================================================================
 * INPUT: key ('ai' | 'ai_learning' | 'normal'). OUTPUT: number. SIDE EFFECT: không.
 * =====================================================================
 */
function tabActiveCount(key) {
  if (key === 'ai')
    return aiActiveCount.value
  if (key === 'ai_learning')
    return aiLearningActiveCount.value

  return normalActiveCount.value
}

/**
 * =====================================================================
 * CHỨC NĂNG: Xác định màu badge của từng tab (ưu tiên đỏ khi AI Tự Học có lỗi).
 * =====================================================================
 * INPUT: key ('ai' | 'ai_learning' | 'normal'). OUTPUT: string. SIDE EFFECT: không.
 * =====================================================================
 */
function tabChipColor(key) {
  if (key === 'ai_learning' && aiLearningFailedCount.value > 0)
    return 'error'

  return tabActiveCount(key) > 0 ? 'primary' : 'secondary'
}

function tabChipVariant(key) {
  if (key === 'ai_learning' && aiLearningFailedCount.value > 0)
    return 'flat'

  return tabActiveCount(key) > 0 ? 'flat' : 'tonal'
}

/**
 * =====================================================================
 * CHỨC NĂNG: Đóng/mở panel tiến trình nổi và nạp mới danh sách khi mở.
 * =====================================================================
 * INPUT: không. OUTPUT: void.
 * SIDE EFFECT: đổi ref open; gọi store.refresh() và startPolling khi có tác vụ chạy.
 * =====================================================================
 */
async function toggle() {
  open.value = !open.value
  if (open.value) {
    await store.refresh()
    if (store.activeCount > 0)
      store.ensurePolling(DEFAULT_TASK_POLL_MS)
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Hủy tác vụ đang queued/running.
 * =====================================================================
 * INPUT: t (Object) - bản ghi tác vụ cần hủy.
 * OUTPUT: Promise<void>. SIDE EFFECT: gọi store.cancelTask(t.id).
 * =====================================================================
 */
async function cancel(t) {
  try {
    await store.cancelTask(t.id)
  } catch {
    // lỗi đã xử lý trong interceptor/API.
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Chạy lại thủ công một tác vụ thất bại (vd AI Tự Học bị lỗi mạng).
 * =====================================================================
 * INPUT: t (Object) - bản ghi tác vụ cần thử lại.
 * OUTPUT: Promise<void>. SIDE EFFECT: gọi store.retryTask(t.id).
 * =====================================================================
 */
async function retry(t) {
  if (!t?.id || retryingId.value === t.id)
    return

  retryingId.value = t.id
  try {
    await store.retryTask(t.id)
  } catch {
    // lỗi đã xử lý trong interceptor/API.
  } finally {
    if (retryingId.value === t.id)
      retryingId.value = null
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Mở Dialog chi tiết chuẩn hóa cho tác vụ được chọn.
 * =====================================================================
 * INPUT: t (Object) - bản ghi tác vụ từ panel.
 * OUTPUT: void. SIDE EFFECT: gán selectedTask, selectedTaskId và bật detailOpen.
 * =====================================================================
 */
function openDetail(t) {
  selectedTask.value = t
  selectedTaskId.value = t.id
  detailOpen.value = true
}

watch(activeCount, (nextCount, prevCount) => {
  if (prevCount > 0 && nextCount === 0 && store.preferences.autoCloseOnDone)
    open.value = false
})

onMounted(async () => {
  await store.refresh()
  if (store.activeCount > 0)
    store.startPolling(DEFAULT_TASK_POLL_MS, false)
})

onBeforeUnmount(() => store.stopPolling())
</script>

<template>
  <!-- Nút bong bóng góc dưới phải -->
  <div class="task-queue-fab">
    <VBtn
      icon
      color="primary"
      size="large"
      elevation="4"
      aria-label="Mở bảng tiến trình nền"
      @click="toggle"
    >
      <VIcon
        :icon="activeCount > 0 ? 'tabler-loader-2' : 'tabler-activity'"
        :class="{ 'task-spin': activeCount > 0 }"
        size="22"
      />
      <VBadge
        v-if="fabBadgeCount > 0"
        :content="fabBadgeCount"
        color="error"
        location="top end"
        floating
      />
    </VBtn>
  </div>

  <!-- Panel nổi danh sách tiến trình nền trong ngày -->
  <VCard
    v-show="open"
    class="task-queue-panel"
    elevation="8"
  >
    <div class="d-flex align-center justify-space-between px-5 py-4 border-b">
      <div class="d-flex align-center gap-3">
        <VAvatar
          color="primary"
          variant="tonal"
          size="36"
          rounded
        >
          <VIcon
            icon="tabler-activity"
            size="20"
          />
        </VAvatar>
        <div>
          <div class="text-subtitle-1 font-weight-medium">
            Bảng tiến trình nền
          </div>
          <div class="text-caption text-medium-emphasis">
            Hiển thị trong ngày {{ formattedDayLabel }} · Tổng {{ todayCount }} tác vụ
          </div>
        </div>
      </div>

      <div class="d-flex align-center gap-2">
        <VChip
          v-if="aiLearningFailedCount > 0"
          size="small"
          color="error"
          variant="tonal"
          class="cursor-pointer"
          @click="activeTab = 'ai_learning'"
        >
          {{ aiLearningFailedCount }} lỗi AI học
        </VChip>
        <VChip
          v-if="activeCount > 0"
          size="small"
          color="primary"
          variant="tonal"
        >
          {{ activeCount }} đang chạy
        </VChip>
        <VBtn
          icon
          size="small"
          variant="text"
          :loading="store.loading"
          title="Làm mới"
          aria-label="Làm mới tiến trình"
          @click="store.refresh()"
        >
          <VIcon
            icon="tabler-refresh"
            size="18"
          />
        </VBtn>
        <VBtn
          icon
          size="small"
          variant="text"
          title="Thu gọn"
          aria-label="Thu gọn bảng tiến trình"
          @click="toggle"
        >
          <VIcon
            icon="tabler-x"
            size="18"
          />
        </VBtn>
      </div>
    </div>

    <!-- 3 Tab phân tách Tiến trình AI, AI Tự Học và Tiến trình thường -->
    <VTabs
      v-model="activeTab"
      density="comfortable"
      grow
      class="border-b"
    >
      <VTab
        v-for="tab in TASK_TAB_ITEMS"
        :key="tab.key"
        :value="tab.key"
      >
        <VIcon
          :icon="tab.icon"
          size="16"
          class="me-2"
        />
        <span>{{ tab.label }}</span>
        <VChip
          size="x-small"
          :color="tabChipColor(tab.key)"
          :variant="tabChipVariant(tab.key)"
          class="ms-2 tabular-nums"
        >
          {{ tabCount(tab.key) }}
        </VChip>
      </VTab>
    </VTabs>

    <div class="task-queue-list position-relative">
      <VProgressLinear
        v-if="store.loading"
        indeterminate
        color="primary"
        height="2"
        class="task-queue-loading-bar"
      />

      <div
        v-if="store.loading && visibleItems.length === 0"
        class="task-queue-empty pa-8 text-center text-medium-emphasis text-body-2"
      >
        <VProgressCircular
          indeterminate
          color="primary"
          size="32"
          class="mb-3"
        />
        <div>
          Đang tải danh sách tiến trình...
        </div>
      </div>

      <div
        v-else-if="visibleItems.length === 0"
        class="task-queue-empty pa-8 text-center text-medium-emphasis text-body-2"
      >
        <VIcon
          icon="tabler-inbox"
          size="36"
          color="secondary"
          class="mb-2"
        />
        <div>
          {{ activeTabMeta.emptyText }}
        </div>
      </div>

      <div
        v-for="t in visibleItems"
        :key="t.id"
        class="task-queue-row px-5 py-3 border-b"
      >
        <!-- Cột 1: Tên tiến trình (cắt ... nếu tràn) & metadata -->
        <div class="d-flex align-start gap-3 task-info-col">
          <VAvatar
            :color="getTaskStatusMeta(t.status).color"
            variant="tonal"
            size="34"
            rounded
            class="mt-1 flex-shrink-0"
          >
            <VIcon
              :icon="t.ui?.icon || (t.category === 'ai' ? 'tabler-sparkles' : 'tabler-player-play')"
              :class="{ 'task-spin': t.status === 'running' }"
              size="18"
            />
          </VAvatar>

          <div class="task-info-body">
            <div class="d-flex align-center gap-2 task-title-line">
              <span
                class="text-body-2 font-weight-medium task-row-title"
                :title="t.title"
              >
                {{ t.title }}
              </span>
              <VChip
                size="x-small"
                :color="getTaskStatusMeta(t.status).color"
                variant="tonal"
                label
                class="flex-shrink-0"
              >
                {{ getTaskStatusMeta(t.status).label }}
              </VChip>
            </div>

            <div class="text-caption text-medium-emphasis task-ellipsis mt-1">
              {{ t.ui?.label || t.task_type }} · {{ t.module }} · {{ formatTaskTime(t.created_at) }}
            </div>

            <div
              v-if="t.status === 'failed' && t.error_message"
              class="text-caption text-error task-ellipsis mt-1"
              :title="t.error_message"
            >
              {{ t.error_message }}
            </div>
            <div
              v-else-if="t.meta?.last_message"
              class="text-caption text-medium-emphasis task-ellipsis mt-1"
              :title="t.meta.last_message"
            >
              {{ t.meta.last_message }}
            </div>
          </div>
        </div>

        <!-- Cột 2: Thanh tiến trình + số % (thẳng hàng mọi dòng) -->
        <div class="d-flex align-center gap-3 task-progress-col">
          <VProgressLinear
            :model-value="t.progress"
            :color="getTaskStatusMeta(t.status).color"
            height="8"
            rounded
            class="flex-grow-1"
          />
          <span class="text-caption font-weight-medium text-no-wrap tabular-nums task-percent-label">
            {{ t.progress }}%
          </span>
        </div>

        <!-- Cột 3: Nút Thử lại (khi failed + retryable), Xem & slot Hủy cố định -->
        <div class="d-flex align-center justify-end gap-2 task-actions-col">
          <VBtn
            v-if="canRetryTask(t)"
            size="small"
            variant="tonal"
            color="warning"
            prepend-icon="tabler-refresh"
            :loading="retryingId === t.id"
            @click="retry(t)"
          >
            Thử lại
          </VBtn>
          <VBtn
            size="small"
            variant="tonal"
            color="primary"
            prepend-icon="tabler-eye"
            @click="openDetail(t)"
          >
            Xem
          </VBtn>
          <div class="task-cancel-slot">
            <VBtn
              v-if="canCancelTask(t)"
              icon
              size="small"
              variant="text"
              color="error"
              title="Hủy tác vụ"
              aria-label="Hủy tác vụ"
              @click="cancel(t)"
            >
              <VIcon
                icon="tabler-x"
                size="16"
              />
            </VBtn>
          </div>
        </div>
      </div>
    </div>
  </VCard>

  <!-- Dialog xem chi tiết 1 tiến trình (chuẩn AppDialogLayout) -->
  <TaskRunDetailDialog
    v-model="detailOpen"
    :task-id="selectedTaskId"
    :initial-task="selectedTask"
    @navigate="open = false"
  />
</template>

<style scoped>
.task-queue-fab {
  position: fixed;
  right: 24px;
  bottom: 24px;
  z-index: 1200;
}

.task-queue-panel {
  position: fixed;
  right: 24px;
  bottom: 88px;
  width: 960px;
  max-width: calc(100vw - 32px);
  z-index: 1200;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.task-queue-list {
  height: 460px;
  max-height: calc(100vh - 240px);
  overflow-y: auto;
}

.task-queue-loading-bar {
  position: sticky;
  top: 0;
  z-index: 2;
}

.task-queue-empty {
  height: 100%;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
}

.task-queue-row {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 200px 210px;
  align-items: center;
  column-gap: 16px;
}

.task-queue-row:last-child {
  border-bottom: none !important;
}

.task-info-col,
.task-info-body,
.task-title-line {
  min-width: 0;
  overflow: hidden;
}

.task-info-body {
  flex: 1 1 auto;
}

.task-row-title {
  display: block;
  flex: 0 1 auto;
  min-width: 0;
  max-width: 390px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.task-ellipsis {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.task-progress-col {
  width: 100%;
}

.task-percent-label {
  width: 40px;
  text-align: right;
}

.task-actions-col {
  width: 100%;
}

.task-cancel-slot {
  width: 30px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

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

@media (max-width: 720px) {
  .task-queue-row {
    grid-template-columns: 1fr;
    row-gap: 10px;
  }

  .task-row-title {
    max-width: 100%;
  }

  .task-actions-col {
    justify-content: flex-end;
  }
}
</style>
