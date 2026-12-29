<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog chi tiết 1 tiến trình nền (Shell gọn).
  =====================================================================

  Tuân thủ chuẩn Dialog 3 vùng `AppDialogLayout` và chuẩn thư mục
  `docs/architecture/FRONTEND_FOLDER_NAMING_STANDARD.md` (`components/dialogs/`):
  - Kết nối composable `useTaskRunDetailPolling` để nạp/đồng bộ chi tiết
  và xử lý hủy tiến trình.
  - Gắn 5 component con chuyên biệt: `TaskRunOverviewHeader`,
  `TaskRunImagePreviewCard`, `TaskRunStepsCard`, `TaskRunStatsLogsCard`,
  `TaskRunPayloadCard`.

  CÁC HÀM/COMPUTED TRONG FILE:
  - requestClose(): Đóng dialog an toàn khi không đang hủy tác vụ.
  - resetAfterLeave(): Dọn state tạm sau khi dialog đóng hẳn.
  - handleNavigateDetail(): Đóng dialog và điều hướng tới màn hình module gốc.

  INPUT/OUTPUT CỦA COMPONENT:
  - INPUT : modelValue (Boolean), taskId (String|Number|null), initialTask (Object|null).
  - OUTPUT: emit('update:modelValue'), emit('cancelled', id), emit('navigate', route).
  =====================================================================
-->
<script setup>
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useTaskRunDetailPolling } from '../../composables/useTaskRunDetailPolling'
import { canCancelTask, resolveDetailLocation } from '../../utils/taskRunUi'
import TaskRunImagePreviewCard from '../TaskRunImagePreviewCard.vue'
import TaskRunOverviewHeader from '../TaskRunOverviewHeader.vue'
import TaskRunPayloadCard from '../TaskRunPayloadCard.vue'
import TaskRunStatsLogsCard from '../TaskRunStatsLogsCard.vue'
import TaskRunStepsCard from '../TaskRunStepsCard.vue'

const props = defineProps({
  taskId: { type: [String, Number], default: null },
  initialTask: { type: Object, default: null },
})

const emit = defineEmits(['cancelled', 'navigate', 'synced'])

const isOpen = defineModel({ type: Boolean, default: false })

const router = useRouter()
const stepsCardRef = ref(null)

const {
  loading,
  detailLoaded,
  cancelling,
  errorText,
  detail,
  currentStatusMeta,
  currentCategoryMeta,
  progressValue,
  lifecycleSteps,
  doneStepsCount,
  statCards,
  metaJsonText,
  headerSubtitle,
  elapsedText,
  imagePreview,
  hasImageColumn,
  detailColMd,
  handleCancelTask,
  resetDetailState,
} = useTaskRunDetailPolling({
  taskId: () => props.taskId,
  initialTask: () => props.initialTask,
  isOpen,
  onCancelled: id => emit('cancelled', id),
  onSynced: task => emit('synced', task),
})

/**
 * CHỨC NĂNG: Đóng dialog an toàn khi người dùng bấm Đóng hoặc Ẩn xuống nền.
 */
function requestClose() {
  if (!cancelling.value)
    isOpen.value = false
}

/**
 * CHỨC NĂNG: Dọn toàn bộ state tạm sau khi animation đóng dialog hoàn tất.
 */
function resetAfterLeave() {
  if (isOpen.value)
    return

  resetDetailState()
  stepsCardRef.value?.resetExpanded?.()
}

/**
 * CHỨC NĂNG: Đóng dialog và điều hướng tới màn hình chi tiết của module gốc.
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

          <!-- Khối trên: Tổng quan tiến độ -->
          <TaskRunOverviewHeader
            :progress-value="progressValue"
            :done-steps-count="doneStepsCount"
            :total-steps-count="lifecycleSteps.length"
            :elapsed-text="elapsedText"
            :status-meta="currentStatusMeta"
            :last-message="detail.meta?.last_message || ''"
          />

          <!-- Khối dưới: Lưới 2 hoặc 3 cột chi tiết -->
          <VRow align="stretch">
            <VCol
              v-if="hasImageColumn"
              cols="12"
              md="4"
            >
              <TaskRunImagePreviewCard
                :image-preview="imagePreview"
                :task-title="detail.title || ''"
                :task-status="detail.status || ''"
              />
            </VCol>

            <VCol
              cols="12"
              :md="detailColMd"
            >
              <TaskRunStepsCard
                ref="stepsCardRef"
                :steps="lifecycleSteps"
              />
            </VCol>

            <VCol
              cols="12"
              :md="detailColMd"
            >
              <TaskRunStatsLogsCard
                :detail="detail"
                :stat-cards="statCards"
              />
            </VCol>
          </VRow>

          <!-- Thông tin kỹ thuật AI Agent & Meta JSON -->
          <TaskRunPayloadCard
            :task-id="detail.id"
            :ai-execution="detail.ai_execution || null"
            :meta-json-text="metaJsonText"
          />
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
.task-detail-heading {
  min-inline-size: 0;
  overflow: hidden;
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
</style>
