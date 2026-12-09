<!--
  =====================================================================
  CHỨC NĂNG FILE: Cột ảnh xem trước kết quả (tùy chọn theo module đăng ký)
  bên trong `TaskRunDetailDialog.vue`.
  =====================================================================

  Hiển thị hình ảnh kết quả (hoặc trạng thái đang khởi tạo / chưa có ảnh),
  nút mở ảnh gốc, các chip thông số (tỷ lệ, kích thước, Media ID, model)
  và mô tả ngắn.

  CÁC HÀM/COMPUTED TRONG FILE:
  - Computed: imageDimensionsText, isPendingImage.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `imagePreview` (Object|null), `taskTitle` (String), `taskStatus` (String).
  - OUTPUT: Hiển thị thuần (read-only).
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import { isActiveTaskStatus } from '../utils/taskRunUi'

const props = defineProps({
  imagePreview: {
    type: Object,
    default: null,
  },
  taskTitle: {
    type: String,
    default: '',
  },
  taskStatus: {
    type: String,
    default: '',
  },
})

const imageDimensionsText = computed(() => {
  const width = props.imagePreview?.width
  const height = props.imagePreview?.height
  if (width && height)
    return `${width} × ${height} px`

  return ''
})

const isPendingImage = computed(() => {
  return props.imagePreview?.status === 'pending' || (!props.imagePreview && isActiveTaskStatus(props.taskStatus))
})
</script>

<template>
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
        :alt="imagePreview.title || taskTitle || 'Hình ảnh tiến trình'"
        contain
        max-height="456"
        class="w-100 rounded"
      />

      <div
        v-else-if="isPendingImage"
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
</template>

<style scoped>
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

.tabular-nums {
  font-variant-numeric: tabular-nums;
}
</style>
