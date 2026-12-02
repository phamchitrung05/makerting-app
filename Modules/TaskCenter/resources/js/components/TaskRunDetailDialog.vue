<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog chi tiết 1 tiến trình nền (TaskRunDetailDialog).
  =====================================================================

  Dùng khung 3 vùng AppDialogLayout chuẩn Vuexy để hiển thị đầy đủ tiến
  độ (vòng chia vạch + thanh ngang), các bước xử lý dạng timeline, thống kê
  2x2, nhật ký hệ thống, tùy chọn thông báo và dữ liệu ngữ cảnh AI/Meta.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - loadDetail(id)       : gọi store.fetchTaskDetail(id) nạp chi tiết từ API.
  - stepMeta(status)     : lấy metadata hiển thị theo trạng thái từng bước.
  - isStepExpanded(id)   : kiểm tra nhánh cây của bước có đang mở rộng không.
  - toggleStepExpand(id) : đóng/mở nhánh con của một bước trên Timeline Tree.
  - toggleAllSteps()     : mở rộng hoặc thu gọn toàn bộ nhánh Timeline Tree.
  - resetAfterLeave()    : dọn state sau hiệu ứng đóng dialog (@after-leave).
  - handleCancelTask()   : hủy tiến trình đang chạy và đồng bộ lại dữ liệu.
  - handleNavigateDetail(): điều hướng sang màn hình module gốc nếu có detailRoute.
  - lifecycleSteps       : danh sách bước + nhánh con từ buildTaskLifecycleSteps.
  - statCards            : 4 thẻ thống kê 2x2 từ buildTaskStatCards.
  - displayedLogs        : nhật ký sắp xếp theo 'latest' hoặc 'oldest'.
  - watcher [isOpen, props.taskId]: nạp chi tiết khi mở dialog.

  INPUT/OUTPUT CỦA COMPONENT:
  - INPUT : modelValue (Boolean), taskId (String|Number|null), initialTask (Object|null)
  - OUTPUT: emit('update:modelValue'), emit('cancelled', id), emit('navigate', route)
  =====================================================================
-->
<script setup>
import { computed, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useTaskCenterStore } from '../stores/taskCenter'
import {
  TASK_GAUGE_TICKS,
  TASK_LOG_SORT_OPTIONS,
  TASK_STEP_STATUS_META,
  buildTaskLifecycleSteps,
  buildTaskLogs,
  buildTaskStatCards,
  canCancelTask,
  formatTaskDuration,
  formatTaskJson,
  getTaskCategoryMeta,
  getTaskStatusMeta,
  isActiveTaskStatus,
  resolveDetailLocation,
} from '../utils/taskRunUi'

const props = defineProps({
  taskId: { type: [String, Number], default: null },
  initialTask: { type: Object, default: null },
})

const emit = defineEmits(['cancelled', 'navigate'])

const isOpen = defineModel({ type: Boolean, default: false })

const router = useRouter()
const store = useTaskCenterStore()

const loading = ref(false)
const detailLoaded = ref(false)
const cancelling = ref(false)
const errorText = ref('')
const detail = ref(null)
const logOrder = ref('latest')
const expandedStepIds = ref([])

const currentStatusMeta = computed(() => getTaskStatusMeta(detail.value?.status))
const currentCategoryMeta = computed(() => getTaskCategoryMeta(detail.value?.category))
const progressValue = computed(() => Math.min(100, Math.max(0, Number(detail.value?.progress ?? 0))))
const activeGaugeTicks = computed(() => Math.round((progressValue.value / 100) * TASK_GAUGE_TICKS))

const lifecycleSteps = computed(() => buildTaskLifecycleSteps(detail.value))
const doneStepsCount = computed(() => lifecycleSteps.value.filter(step => step.status === 'done').length)

const allStepsExpanded = computed(() => {
  const expandable = lifecycleSteps.value.filter(step => step.children?.length > 0)

  return expandable.length > 0 && expandable.every(step => expandedStepIds.value.includes(step.id))
})

const statCards = computed(() => buildTaskStatCards(detail.value))
const metaJsonText = computed(() => formatTaskJson(detail.value?.meta))

const displayedLogs = computed(() => {
  const logs = buildTaskLogs(detail.value)

  return logOrder.value === 'latest' ? [...logs].reverse() : logs
})

const headerSubtitle = computed(() => {
  if (!detail.value)
    return 'Theo dõi thông số chi tiết và nhật ký thực thi của tiến trình'

  return `${detail.value.ui?.label || detail.value.task_type || 'Tác vụ'} · Module ${detail.value.module || 'Hệ thống'}`
})

const elapsedText = computed(() => {
  if (!detail.value)
    return '—'

  return formatTaskDuration(detail.value.started_at || detail.value.created_at, detail.value.completed_at)
})

const imagePreview = computed(() => detail.value?.image_preview || null)
const hasImageColumn = computed(() => Boolean(detail.value?.ui?.hasImageColumn || imagePreview.value))
const detailColMd = computed(() => (hasImageColumn.value ? 4 : 6))

const imageDimensionsText = computed(() => {
  const width = imagePreview.value?.width
  const height = imagePreview.value?.height
  if (width && height)
    return `${width} × ${height} px`

  return ''
})

const trackedStoreTask = computed(() => {
  if (!props.taskId)
    return null

  return store.items.find(item => item.id === props.taskId) || null
})

/**
 * =====================================================================
 * CHỨC NĂNG: Nạp thông tin chi tiết tiến trình từ API /tasks/{id}.
 * =====================================================================
 * INPUT: id (String|Number) - UUID hoặc ID tiến trình.
 * OUTPUT: Promise<void> - cập nhật ref detail sau khi API phản hồi.
 * SIDE EFFECT: Bật/tắt loading; gán errorText nếu request thất bại.
 * =====================================================================
 */
async function loadDetail(id) {
  if (!id)
    return

  loading.value = true
  errorText.value = ''

  try {
    const res = await store.fetchTaskDetail(id)
    if (res) {
      const resolvedMeta = (res.meta && !Array.isArray(res.meta))
        ? res.meta
        : (detail.value?.meta ?? null)

      detail.value = {
        ...props.initialTask,
        ...res,
        meta: resolvedMeta,
      }
    }
  } catch {
    errorText.value = 'Không thể tải đầy đủ chi tiết tiến trình từ máy chủ.'
  } finally {
    loading.value = false
    detailLoaded.value = true
  }
}

watch(
  () => [isOpen.value, props.taskId],
  ([open, taskId]) => {
    if (!open || !taskId)
      return

    detailLoaded.value = false
    detail.value = props.initialTask ? { ...props.initialTask } : null
    loadDetail(taskId)
  },
  { immediate: true },
)

watch(
  () => [trackedStoreTask.value?.status, trackedStoreTask.value?.progress],
  ([nextStatus, nextProgress], [prevStatus, prevProgress]) => {
    if (!isOpen.value || !props.taskId || loading.value)
      return

    if (nextStatus !== prevStatus || nextProgress !== prevProgress)
      loadDetail(props.taskId)
  },
)

/**
 * =====================================================================
 * CHỨC NĂNG: Trả về metadata màu sắc & icon chuẩn cho trạng thái một bước.
 * =====================================================================
 * INPUT: status (String). OUTPUT: Object. SIDE EFFECT: không.
 * =====================================================================
 */
function stepMeta(status) {
  return TASK_STEP_STATUS_META[status] || TASK_STEP_STATUS_META.pending
}

/**
 * =====================================================================
 * CHỨC NĂNG: Kiểm tra nhánh con của một bước trên Timeline Tree có đang mở.
 * =====================================================================
 * INPUT: stepId (String|Number). OUTPUT: Boolean. SIDE EFFECT: không.
 * =====================================================================
 */
function isStepExpanded(stepId) {
  return expandedStepIds.value.includes(stepId)
}

/**
 * =====================================================================
 * CHỨC NĂNG: Đảo trạng thái mở/đóng nhánh con của một bước trên cây.
 * =====================================================================
 * INPUT: stepId (String|Number). OUTPUT: void. SIDE EFFECT: cập nhật expandedStepIds.
 * =====================================================================
 */
function toggleStepExpand(stepId) {
  if (expandedStepIds.value.includes(stepId))
    expandedStepIds.value = expandedStepIds.value.filter(id => id !== stepId)
  else
    expandedStepIds.value = [...expandedStepIds.value, stepId]
}

/**
 * =====================================================================
 * CHỨC NĂNG: Mở rộng hoặc thu gọn toàn bộ các nhánh trong Timeline Tree.
 * =====================================================================
 * INPUT: không. OUTPUT: void. SIDE EFFECT: cập nhật expandedStepIds.
 * =====================================================================
 */
function toggleAllSteps() {
  if (allStepsExpanded.value) {
    expandedStepIds.value = []

    return
  }

  expandedStepIds.value = lifecycleSteps.value
    .filter(step => step.children?.length > 0)
    .map(step => step.id)
}

/**
 * =====================================================================
 * CHỨC NĂNG: Đóng dialog an toàn khi người dùng bấm Đóng hoặc Ẩn xuống nền.
 * =====================================================================
 * INPUT: không. OUTPUT: void. SIDE EFFECT: cập nhật modelValue = false.
 * =====================================================================
 */
function requestClose() {
  if (!cancelling.value)
    isOpen.value = false
}

/**
 * =====================================================================
 * CHỨC NĂNG: Dọn toàn bộ state tạm sau khi animation đóng dialog hoàn tất.
 * =====================================================================
 * INPUT: không. OUTPUT: void. SIDE EFFECT: reset detail, loading, errorText.
 * =====================================================================
 */
function resetAfterLeave() {
  if (isOpen.value)
    return

  loading.value = false
  detailLoaded.value = false
  cancelling.value = false
  errorText.value = ''
  detail.value = null
  expandedStepIds.value = []
}

/**
 * =====================================================================
 * CHỨC NĂNG: Gửi yêu cầu hủy tiến trình đang chạy và tải lại chi tiết.
 * =====================================================================
 * INPUT: không. OUTPUT: Promise<void>.
 * SIDE EFFECT: gọi store.cancelTask, reload chi tiết và emit('cancelled').
 * =====================================================================
 */
async function handleCancelTask() {
  if (!detail.value?.id || !canCancelTask(detail.value))
    return

  cancelling.value = true
  try {
    await store.cancelTask(detail.value.id)
    await loadDetail(detail.value.id)
    emit('cancelled', detail.value.id)
  } finally {
    cancelling.value = false
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Đóng dialog và điều hướng tới màn hình chi tiết của module gốc.
 * =====================================================================
 * INPUT: không. OUTPUT: void.
 * SIDE EFFECT: đóng dialog, emit('navigate') và gọi router.push(location).
 * =====================================================================
 */
function handleNavigateDetail() {
  const location = resolveDetailLocation(detail.value?.ui?.detailRoute)
  if (!location)
    return

  isOpen.value = false
  emit('navigate', location)
  router.push(location)
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    :max-width="hasImageColumn ? 1800 : 1536"
    width="96vw"
    height="min(1108px, calc(100dvh - 36px))"
    max-height="calc(100dvh - 36px)"
    scrollable
    :persistent="cancelling"
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      class="task-detail-layout"
      height="100%"
      :title="detail?.title || 'Chi tiết tiến trình'"
      :subtitle="headerSubtitle"
      :close-disabled="cancelling"
      @close="requestClose"
    >
      <template #header>
        <div class="d-flex align-start gap-4 pa-5">
          <VAvatar
            :color="currentStatusMeta.color"
            variant="tonal"
            rounded
            size="44"
            class="flex-shrink-0"
          >
            <VIcon
              :icon="detail?.ui?.icon || currentCategoryMeta.icon"
              size="22"
            />
          </VAvatar>

          <div class="task-detail-heading flex-grow-1">
            <div class="d-flex align-center flex-wrap gap-2 mb-1">
              <h5 class="text-h5 font-weight-medium">
                {{ detail?.title || 'Tiến trình chạy nền' }}
              </h5>
              <VChip
                v-if="detail"
                size="x-small"
                :color="currentStatusMeta.color"
                variant="tonal"
                label
              >
                {{ currentStatusMeta.label }}
              </VChip>
              <VChip
                v-if="detail"
                size="x-small"
                :color="currentCategoryMeta.color"
                variant="tonal"
                label
              >
                {{ currentCategoryMeta.label }}
              </VChip>
            </div>
            <p class="text-body-2 text-medium-emphasis mb-0">
              {{ headerSubtitle }}
            </p>
          </div>
        </div>
      </template>

      <VCardText
        class="position-relative"
        :class="{ 'h-100': loading && !detailLoaded }"
      >
        <VProgressLinear
          v-if="loading && detailLoaded"
          indeterminate
          color="primary"
          height="2"
          class="task-detail-refresh-bar"
        />

        <div
          v-if="loading && !detailLoaded"
          class="task-detail-loading d-flex flex-column align-center justify-center gap-3 py-12"
        >
          <VProgressCircular
            indeterminate
            color="primary"
            size="42"
          />
          <span class="text-body-2 text-medium-emphasis">
            Đang tải chi tiết tiến trình...
          </span>
        </div>

        <div
          v-else-if="detail"
          class="d-flex flex-column gap-4"
        >
          <VAlert
            v-if="errorText"
            type="warning"
            variant="tonal"
          >
            {{ errorText }}
          </VAlert>

          <VAlert
            v-if="detail.error_message"
            type="error"
            variant="tonal"
          >
            <div class="text-body-2 font-weight-medium">
              {{ detail.error_code ? `[${detail.error_code}] ` : '' }}{{ detail.error_message }}
            </div>
          </VAlert>

          <!-- Khối trên: Tổng quan tiến độ (Vòng chia vạch + thanh Linear Progress) -->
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
                    Đã xử lý {{ doneStepsCount }} / {{ lifecycleSteps.length }} bước
                  </div>

                  <VChip
                    size="small"
                    :color="currentStatusMeta.color"
                    variant="tonal"
                    prepend-icon="tabler-clock"
                  >
                    Thời lượng: {{ elapsedText }}
                  </VChip>
                </div>

                <VProgressLinear
                  :model-value="progressValue"
                  :color="currentStatusMeta.color"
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
                    :color="currentStatusMeta.color"
                    size="16"
                    class="flex-shrink-0"
                  />
                  <span class="text-caption text-medium-emphasis text-truncate">
                    Trạng thái hiện tại:
                    <span class="text-high-emphasis font-weight-medium">
                      {{ detail.meta?.last_message || currentStatusMeta.label }}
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

          <!-- Khối dưới: Lưới 2 hoặc 3 cột chi tiết (có cột ảnh bên trái nếu module đăng ký) -->
          <VRow align="stretch">
            <!-- Cột trái (tùy chọn): Ảnh xem trước do module đăng ký -->
            <VCol
              v-if="hasImageColumn"
              cols="12"
              md="4"
            >
              <VSheet
                border
                rounded
                class="pa-4 h-100 d-flex flex-column gap-3"
              >
                <div class="d-flex align-center justify-space-between flex-wrap gap-2 flex-shrink-0">
                  <div class="d-flex align-center gap-2">
                    <VIcon
                      icon="tabler-photo"
                      color="primary"
                      size="18"
                    />
                    <span class="text-subtitle-1 font-weight-medium">
                      {{ imagePreview?.title || 'Hình ảnh kết quả' }}
                    </span>
                  </div>

                  <VBtn
                    v-if="imagePreview?.url"
                    size="x-small"
                    variant="text"
                    color="primary"
                    prepend-icon="tabler-external-link"
                    :href="imagePreview.url"
                    target="_blank"
                    rel="noopener noreferrer"
                  >
                    Mở ảnh
                  </VBtn>
                </div>

                <VSheet
                  border
                  rounded
                  class="task-image-frame flex-grow-1 d-flex align-center justify-center overflow-hidden pa-2"
                >
                  <VImg
                    v-if="imagePreview?.url"
                    :src="imagePreview.url"
                    :lazy-src="imagePreview.thumb_url || undefined"
                    :alt="imagePreview.title || detail.title || 'Hình ảnh tiến trình'"
                    contain
                    max-height="456"
                    class="w-100 rounded"
                  />

                  <div
                    v-else-if="imagePreview?.status === 'pending' || (!imagePreview && isActiveTaskStatus(detail.status))"
                    class="text-center pa-6 d-flex flex-column align-center gap-3"
                  >
                    <VProgressCircular
                      indeterminate
                      color="primary"
                      size="34"
                    />
                    <span class="text-body-2 text-medium-emphasis">
                      {{ imagePreview?.empty_text || 'Đang xử lý và khởi tạo hình ảnh...' }}
                    </span>
                  </div>

                  <div
                    v-else
                    class="text-center pa-6 d-flex flex-column align-center gap-2"
                  >
                    <VIcon
                      icon="tabler-photo-off"
                      size="34"
                      class="text-medium-emphasis"
                    />
                    <span class="text-body-2 text-medium-emphasis">
                      {{ imagePreview?.empty_text || 'Tiến trình chưa có hình ảnh hiển thị.' }}
                    </span>
                  </div>
                </VSheet>

                <div
                  v-if="imagePreview && (imagePreview.aspect_ratio || imageDimensionsText || imagePreview.media_asset_id || imagePreview.model || imagePreview.caption)"
                  class="d-flex flex-column gap-2 flex-shrink-0"
                >
                  <div class="d-flex flex-wrap gap-2">
                    <VChip
                      v-if="imagePreview.aspect_ratio"
                      size="x-small"
                      variant="tonal"
                      color="primary"
                      label
                    >
                      Tỷ lệ {{ imagePreview.aspect_ratio }}
                    </VChip>
                    <VChip
                      v-if="imageDimensionsText"
                      size="x-small"
                      variant="tonal"
                      color="secondary"
                      label
                      class="tabular-nums"
                    >
                      {{ imageDimensionsText }}
                    </VChip>
                    <VChip
                      v-if="imagePreview.media_asset_id"
                      size="x-small"
                      variant="tonal"
                      color="info"
                      label
                      class="tabular-nums"
                    >
                      Media #{{ imagePreview.media_asset_id }}
                    </VChip>
                    <VChip
                      v-if="imagePreview.model"
                      size="x-small"
                      variant="tonal"
                      color="secondary"
                      label
                    >
                      {{ imagePreview.model }}
                    </VChip>
                  </div>

                  <div
                    v-if="imagePreview.caption"
                    class="task-image-caption text-caption text-medium-emphasis"
                    :title="imagePreview.caption"
                  >
                    {{ imagePreview.caption }}
                  </div>
                </div>
              </VSheet>
            </VCol>

            <!-- Cột giữa/trái: Timeline Tree các bước xử lý -->
            <VCol
              cols="12"
              :md="detailColMd"
            >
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
                      ({{ lifecycleSteps.length }} bước)
                    </span>
                  </div>

                  <VBtn
                    v-if="lifecycleSteps.some(step => step.children?.length > 0)"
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
                      v-for="step in lifecycleSteps"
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
            </VCol>

            <!-- Cột phải: Thông tin tiến trình (2x2), Nhật ký hệ thống & Tùy chọn -->
            <VCol
              cols="12"
              :md="detailColMd"
            >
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
            </VCol>
          </VRow>

          <!-- Thông tin AI Agent & Meta JSON (khi có) -->
          <VSheet
            v-if="detail.ai_execution || metaJsonText"
            border
            rounded
            class="pa-4"
          >
            <div class="d-flex align-center justify-space-between flex-wrap gap-2 mb-3">
              <div class="d-flex align-center gap-2">
                <VIcon
                  icon="tabler-braces"
                  color="secondary"
                  size="18"
                />
                <span class="text-subtitle-1 font-weight-medium">
                  Thông tin kỹ thuật & Ngữ cảnh
                </span>
              </div>
              <span class="text-caption text-medium-emphasis">
                ID: <code>{{ detail.id }}</code>
              </span>
            </div>

            <div
              v-if="detail.ai_execution"
              class="d-flex flex-wrap gap-4 text-body-2 mb-3"
            >
              <div>
                Agent:
                <span class="font-weight-medium">
                  {{ detail.ai_execution.agent_name || detail.ai_execution.agent_code || '—' }}
                </span>
              </div>
              <div v-if="detail.ai_execution.usage">
                Model:
                <code>{{ detail.ai_execution.usage.provider }} / {{ detail.ai_execution.usage.model }}</code>
              </div>
              <div v-if="detail.ai_execution.usage">
                Token:
                <span class="tabular-nums">
                  in {{ detail.ai_execution.usage.input_units }} / out {{ detail.ai_execution.usage.output_units }}
                </span>
              </div>
            </div>

            <pre
              v-if="metaJsonText"
              class="task-json-pre text-caption"
            >{{ metaJsonText }}</pre>
          </VSheet>
        </div>
      </VCardText>

      <template #footer>
        <VCardActions class="justify-space-between">
          <div class="d-flex align-center gap-2 text-caption text-medium-emphasis">
            <VIcon
              icon="tabler-info-circle"
              size="16"
            />
            <span>Tiến trình vẫn tiếp tục chạy nền ngay cả khi bạn chuyển màn hình.</span>
          </div>

          <div class="d-flex align-center flex-wrap gap-2 ms-auto">
            <VBtn
              variant="outlined"
              color="secondary"
              prepend-icon="tabler-minus"
              @click="requestClose"
            >
              Ẩn xuống nền
            </VBtn>

            <VBtn
              v-if="detail?.ui?.detailRoute"
              variant="outlined"
              color="primary"
              prepend-icon="tabler-external-link"
              @click="handleNavigateDetail"
            >
              Mở màn hình gốc
            </VBtn>

            <VBtn
              v-if="canCancelTask(detail)"
              variant="tonal"
              color="error"
              prepend-icon="tabler-ban"
              :loading="cancelling"
              @click="handleCancelTask"
            >
              Hủy tiến trình
            </VBtn>

            <VBtn
              variant="flat"
              color="primary"
              prepend-icon="tabler-player-play"
              @click="requestClose"
            >
              Tiếp tục chạy nền
            </VBtn>
          </div>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>

<style scoped>
.task-detail-heading,
.task-hero-content,
.task-tree-node,
.task-step-info,
.task-step-text,
.task-tree-leaf__main,
.task-stat-text,
.task-log-message {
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

.task-detail-refresh-bar {
  position: absolute;
  inset-block-start: 0;
  inset-inline: 0;
  z-index: 2;
}

.task-detail-loading {
  min-block-size: 420px;
  block-size: 100%;
}

.task-image-frame {
  min-block-size: 336px;
  background-color: rgba(var(--v-theme-on-surface), 0.03);
}

.task-image-caption {
  display: -webkit-box;
  -webkit-line-clamp: 3;
  -webkit-box-orient: vertical;
  overflow: hidden;
  word-break: break-word;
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

.task-json-pre {
  margin: 0;
  padding: 12px;
  border-radius: 6px;
  background-color: rgba(var(--v-theme-on-surface), 0.04);
  overflow: auto;
  max-block-size: 180px;
  white-space: pre-wrap;
  word-break: break-word;
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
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
</style>
