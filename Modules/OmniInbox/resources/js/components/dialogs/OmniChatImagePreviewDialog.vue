<!--
  =====================================================================
  CHỨC NĂNG FILE: Hộp thoại xem lớn hình ảnh trong khung chat kèm trạng
  thái & mô tả AI Vision (`OmniChatImagePreviewDialog.vue`).
  =====================================================================

  Tuân thủ chuẩn Dialog 3 vùng `AppDialogLayout` (`VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md` §4):
  - `scrollable` trên `VDialog` (header & footer cố định, chỉ body cuộn).
  - Hiển thị ảnh phóng to, chip trạng thái AI Vision (`AI đã đọc` / `Bỏ qua do chùm album` / `Chưa gửi AI đọc`),
  model đã đọc, thời điểm đọc và toàn văn `aiVisionSummary`.
  - Hỗ trợ nút **"Cho AI đọc ảnh này"** (cho ảnh chưa đọc / bị bỏ qua album) hoặc
  **"Đọc lại bằng AI"** (cho ảnh đã đọc) để cập nhật trực tiếp vào ngữ cảnh hội thoại.

  CÁC HÀM/COMPUTED TRONG FILE:
  - statusMeta: cấu hình chip màu/icon/nhãn theo `visionStatus`.
  - formattedVisionAt: định dạng thời điểm AI đọc theo múi giờ Việt Nam.
  - canAnalyze: kiểm tra ảnh có đủ `attachmentIndex` để gọi API đọc thủ công.
  - requestClose() / handleAnalyze(): đóng hộp thoại và phát sự kiện gọi AI Vision.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : model `isOpen` (Boolean), props `image` (Object|null), `analyzing` (Boolean).
  - OUTPUT: emit `analyze({ force: boolean })` và `closed`.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'

const props = defineProps({
  image: {
    type: Object,
    default: null,
  },
  analyzing: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['analyze', 'closed'])

const isOpen = defineModel({ type: Boolean, default: false })

defineOptions({ name: 'OmniChatImagePreviewDialog' })

const visionStatus = computed(() => {
  if (!props.image)
    return 'pending'

  if (props.image.aiVisionSummary)
    return 'analyzed'

  if (props.image.aiVisionSkipped)
    return 'skipped'

  return props.image.visionStatus || 'pending'
})

const isAnalyzed = computed(() => visionStatus.value === 'analyzed')

const canAnalyze = computed(() => (
  props.image !== null
  && props.image.attachmentIndex !== null
  && props.image.attachmentIndex !== undefined
))

const statusMeta = computed(() => {
  if (visionStatus.value === 'analyzed') {
    return {
      color: 'success',
      icon: 'tabler-eye-check',
      label: 'AI đã đọc & ghi mô tả',
    }
  }

  if (visionStatus.value === 'skipped') {
    return {
      color: 'secondary',
      icon: 'tabler-eye-off',
      label: 'Bỏ qua do chùm album',
    }
  }

  return {
    color: 'warning',
    icon: 'tabler-eye-question',
    label: 'Chưa gửi AI đọc',
  }
})

const formattedVisionAt = computed(() => {
  const raw = props.image?.aiVisionAt
  if (!raw)
    return ''

  const date = new Date(raw)
  if (Number.isNaN(date.getTime()))
    return ''

  return date.toLocaleString('vi-VN', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  })
})

/**
 * CHỨC NĂNG: Đóng hộp thoại xem trước hình ảnh.
 * INPUT: không. OUTPUT: void.
 */
function requestClose() {
  isOpen.value = false
}

/**
 * CHỨC NĂNG: Gửi yêu cầu AI Vision đọc (hoặc đọc lại) hình ảnh đang xem.
 * INPUT: không. OUTPUT: void.
 */
function handleAnalyze() {
  if (!canAnalyze.value || props.analyzing)
    return

  emit('analyze', { force: isAnalyzed.value })
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="780"
    scrollable
    @after-leave="emit('closed')"
  >
    <AppDialogLayout
      :title="image?.name || 'Xem trước hình ảnh'"
      subtitle="Kiểm tra nội dung ảnh và mô tả AI Vision đã ghi nhận vào ngữ cảnh hội thoại."
      close-label="Đóng xem trước"
      @close="requestClose"
    >
      <VCardText class="pa-5 d-flex flex-column gap-4">
        <div class="omni-img-preview-stage rounded-lg border d-flex align-center justify-center pa-3">
          <img
            v-if="image?.url"
            :src="image.url"
            alt="Hình ảnh phóng to"
            class="omni-img-preview-photo rounded"
          >
        </div>

        <div class="d-flex flex-wrap align-center gap-2">
          <VChip
            size="small"
            :color="statusMeta.color"
            variant="tonal"
            :prepend-icon="statusMeta.icon"
            label
          >
            {{ statusMeta.label }}
          </VChip>

          <VChip
            v-if="image?.aiVisionModel"
            size="small"
            color="info"
            variant="tonal"
            prepend-icon="tabler-cpu"
            label
          >
            {{ image.aiVisionModel }}
          </VChip>

          <VChip
            v-if="formattedVisionAt"
            size="small"
            color="secondary"
            variant="tonal"
            prepend-icon="tabler-clock"
            label
          >
            {{ formattedVisionAt }}
          </VChip>
        </div>

        <div
          v-if="isAnalyzed"
          class="pa-4 rounded-lg border bg-var-theme-background"
        >
          <div class="d-flex align-center gap-2 text-caption font-weight-semibold text-success mb-2">
            <VIcon
              icon="tabler-sparkles"
              size="16"
            />
            <span>Mô tả AI Vision đã ghi nhận</span>
          </div>
          <div class="text-body-2 text-high-emphasis omni-vision-summary-text">
            {{ image.aiVisionSummary }}
          </div>
        </div>

        <VAlert
          v-else-if="visionStatus === 'skipped'"
          type="info"
          variant="tonal"
          density="compact"
          icon="tabler-photo-off"
        >
          Ảnh này nằm trong chùm album shop gửi liên tiếp nên hệ thống tự động bỏ qua đọc Vision để tiết kiệm token.
          Bấm <strong>Cho AI đọc ảnh này</strong> nếu bạn muốn AI đọc và ghi nhớ nội dung ảnh vào lịch sử tư vấn.
        </VAlert>

        <VAlert
          v-else
          type="warning"
          variant="tonal"
          density="compact"
          icon="tabler-eye-question"
        >
          Ảnh này chưa được gửi tới model AI Vision (chưa tới lượt xử lý hoặc nằm ngoài cửa sổ lượt AI trước).
          Bấm <strong>Cho AI đọc ảnh này</strong> để AI đọc và lưu mô tả ngay.
        </VAlert>
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end flex-wrap gap-2">
          <VBtn
            v-if="image?.url"
            :href="image.url"
            target="_blank"
            rel="noopener noreferrer"
            variant="tonal"
            color="secondary"
            prepend-icon="tabler-external-link"
          >
            Mở ảnh gốc
          </VBtn>

          <VBtn
            v-if="canAnalyze"
            color="primary"
            :variant="isAnalyzed ? 'tonal' : 'flat'"
            :prepend-icon="isAnalyzed ? 'tabler-refresh' : 'tabler-eye-spark'"
            :loading="analyzing"
            :disabled="analyzing"
            @click="handleAnalyze"
          >
            {{ isAnalyzed ? 'Đọc lại bằng AI' : 'Cho AI đọc ảnh này' }}
          </VBtn>

          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="analyzing"
            @click="requestClose"
          >
            Đóng
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>

<style scoped>
.omni-img-preview-stage {
  background-color: rgba(var(--v-theme-on-surface), 0.03);
  min-block-size: 200px;
}

.omni-img-preview-photo {
  display: block;
  max-block-size: 46vh;
  max-inline-size: 100%;
  object-fit: contain;
}

.omni-vision-summary-text {
  line-height: 1.55;
  white-space: pre-wrap;
}
</style>
