<!--
  =====================================================================
  CHỨC NĂNG FILE: Chế độ xem Lưới (Grid 6 cột vuông) cho cột giữa
  Thư viện Media, bao gồm skeleton nạp lần đầu, card đang tải lên và thẻ tệp.
  =====================================================================

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - showSkeleton : hiển thị 12 thẻ skeleton khi đang tải lần đầu chưa có dữ liệu.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `items`, `uploadingFiles`, `loading`, `selectedAssetId`,
  `selectedIdSet`.
  - OUTPUT: emits `select(file)`, `toggleSelect(file)`.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import { extOf, fmtDate, fmtDuration, fmtSize, kindMeta, thumbOf } from '../utils/mediaFormat'
import GoogleDriveLogo from './GoogleDriveLogo.vue'

const props = defineProps({
  items: {
    type: Array,
    default: () => [],
  },
  uploadingFiles: {
    type: Array,
    default: () => [],
  },
  loading: {
    type: Boolean,
    default: false,
  },
  selectedAssetId: {
    type: Number,
    default: null,
  },
  selectedIdSet: {
    type: Object,
    default: () => new Set(),
  },
})

const emit = defineEmits(['select', 'toggleSelect'])

const showSkeleton = computed(() => props.loading && !props.items.length && !props.uploadingFiles.length)
</script>

<template>
  <!-- Skeleton lần nạp đầu -->
  <div
    v-if="showSkeleton"
    class="media-grid"
  >
    <div
      v-for="n in 12"
      :key="`skeleton-${n}`"
      class="media-card rounded border pa-2"
    >
      <div class="rounded overflow-hidden mb-2 thumb-wrap thumb-square">
        <VSkeletonLoader
          type="image"
          class="media-skeleton-thumb h-100 w-100 bg-transparent"
        />
      </div>
      <VSkeletonLoader
        type="text"
        class="media-skeleton-line bg-transparent mb-1"
      />
      <VSkeletonLoader
        type="text"
        class="media-skeleton-line media-skeleton-line--short bg-transparent"
      />
    </div>
  </div>

  <!-- Danh sách card Media -->
  <div
    v-else
    class="media-grid"
    :class="{ 'media-grid--loading': loading }"
  >
    <!-- Card tạm trong lúc file đang tải lên cột giữa -->
    <div
      v-for="item in uploadingFiles"
      :key="item.key"
      class="media-card media-card--uploading rounded border pa-2"
    >
      <div class="rounded overflow-hidden mb-2 thumb-wrap thumb-square d-flex flex-column align-center justify-center pa-2 text-center">
        <VProgressCircular
          indeterminate
          color="primary"
          size="28"
          width="3"
          class="mb-2"
        />
        <span class="text-caption text-primary font-weight-medium">
          Đang tải lên...
        </span>
      </div>
      <div class="text-body-2 font-weight-medium text-high-emphasis text-truncate mb-1">
        {{ item.name }}
      </div>
      <div class="text-caption text-medium-emphasis text-truncate">
        {{ fmtSize(item.size) }}
      </div>
    </div>

    <div
      v-for="file in items"
      :key="file.id"
      class="media-card rounded border pa-2 cursor-pointer"
      :class="{ 'media-card--selected': selectedAssetId === file.id }"
      @click="emit('select', file)"
    >
      <div class="media-card-body">
        <!-- Thumbnail (vuông) — checkbox + menu phủ lên góc ảnh -->
        <div class="position-relative rounded overflow-hidden mb-2 thumb-wrap thumb-square">
          <VImg
            v-if="file.kind === 'image' && thumbOf(file)"
            :src="thumbOf(file)"
            aspect-ratio="1"
            class="h-100 w-100"
          />
          <div
            v-else-if="file.kind === 'image'"
            class="thumb-fallback d-flex align-center justify-center text-medium-emphasis"
          >
            <VIcon
              icon="tabler-photo-off"
              size="32"
            />
          </div>
          <div
            v-else
            class="thumb-fallback d-flex align-center justify-center"
            :class="kindMeta(file.kind).bgClass"
          >
            <VIcon
              :icon="kindMeta(file.kind).icon"
              size="32"
              color="white"
            />
          </div>

          <!-- Checkbox góc trên-trái -->
          <div class="thumb-corner thumb-corner--tl">
            <VCheckboxBtn
              :model-value="selectedIdSet.has(file.id)"
              color="primary"
              density="compact"
              class="ma-0 pa-0 bg-surface rounded"
              @click.stop="emit('toggleSelect', file)"
            />
          </div>

          <!-- Menu góc trên-phải -->
          <div class="thumb-corner thumb-corner--tr">
            <IconBtn
              size="x-small"
              class="bg-surface"
              @click.stop="emit('select', file)"
            >
              <VIcon icon="tabler-dots-vertical" />
            </IconBtn>
          </div>

          <span
            v-if="file.kind !== 'image' && extOf(file)"
            class="media-badge"
          >
            {{ extOf(file) }}
          </span>
          <span
            v-if="file.kind === 'video' && fmtDuration(file.duration_ms)"
            class="media-badge media-badge--dur d-flex align-center"
          >
            <VIcon
              icon="tabler-player-play"
              size="10"
              color="white"
              class="me-1"
            />
            {{ fmtDuration(file.duration_ms) }}
          </span>
        </div>

        <div class="text-body-2 font-weight-medium text-high-emphasis text-truncate mb-1">
          {{ file.title }}
        </div>
        <div class="d-flex align-center flex-wrap gap-1 text-caption text-medium-emphasis">
          <span class="text-truncate">
            {{ fmtSize(file.size) }} • {{ fmtDate(file.created_at) }}
          </span>
          <VChip
            v-if="file.google_drive?.file_id"
            size="x-small"
            color="#1A73E8"
            variant="tonal"
            class="flex-shrink-0"
          >
            <template #prepend>
              <GoogleDriveLogo
                :size="13"
                class="me-1"
              />
            </template>
            Google Drive
          </VChip>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped lang="scss">
.media-card--uploading {
  border-style: dashed !important;
  border-color: rgba(var(--v-theme-primary), 0.5) !important;
  background: rgba(var(--v-theme-primary), 0.03);
}

/* Lưới media: 6 cột bằng nhau tuyệt đối (minmax(0,1fr) ngăn tên dài kéo giãn cột), mọi hàng cao đều nhau. */
.media-grid {
  display: grid;
  gap: 12px;
  grid-auto-rows: 1fr;
  grid-template-columns: repeat(6, minmax(0, 1fr));
  transition: opacity 0.15s ease;
}

.media-grid--loading {
  opacity: 0.55;
  pointer-events: none;
}

.media-skeleton-thumb :deep(.v-skeleton-loader__image) {
  block-size: 100%;
  inline-size: 100%;
}

.media-skeleton-line :deep(.v-skeleton-loader__text) {
  margin-block: 4px;
  margin-inline: 0;
}

.media-skeleton-line--short :deep(.v-skeleton-loader__text) {
  inline-size: 65%;
  max-inline-size: 65%;
}

@media (max-width: 1280px) {
  .media-grid { grid-template-columns: repeat(4, minmax(0, 1fr)); }
}

@media (max-width: 900px) {
  .media-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
}

@media (max-width: 600px) {
  .media-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}

.media-card {
  display: flex;
  flex-direction: column;
  border-color: rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgb(var(--v-theme-surface));
  block-size: 100%;
  min-inline-size: 0;
  transition: border-color 0.15s ease, box-shadow 0.15s ease;
}

.media-card-body {
  display: flex;
  flex: 1 1 auto;
  flex-direction: column;
  min-inline-size: 0;
}

.media-card:hover {
  border-color: rgb(var(--v-theme-primary));
  box-shadow: 0 4px 14px rgba(var(--v-theme-primary), 0.14);
}

.media-card--selected {
  border-color: rgb(var(--v-theme-primary)) !important;
  background: rgba(var(--v-theme-primary), 0.04);
  box-shadow: 0 0 0 1px rgb(var(--v-theme-primary));
}

.media-card--selected:hover {
  box-shadow: 0 0 0 1px rgb(var(--v-theme-primary)), 0 4px 14px rgba(var(--v-theme-primary), 0.18);
}

.thumb-wrap {
  background: rgba(var(--v-theme-on-surface), 0.08);
}

.thumb-square {
  flex-shrink: 0;
  aspect-ratio: 1;
  inline-size: 100%;
}

.thumb-square :deep(.v-img__img) {
  object-fit: contain;
}

.thumb-square :deep(.v-img) {
  block-size: 100%;
  inline-size: 100%;
  transition: transform 0.3s ease;
  will-change: transform;
}

.thumb-square:hover :deep(.v-img) {
  transform: scale(1.08);
}

.thumb-fallback {
  inline-size: 100%;
  block-size: 100%;
  transition: transform 0.3s ease;
}

.thumb-square:hover .thumb-fallback {
  transform: scale(1.08);
}

.thumb-corner {
  position: absolute;
  z-index: 2;
}

.thumb-corner--tl { inset-block-start: 4px; inset-inline-start: 4px; }
.thumb-corner--tr { inset-block-start: 4px; inset-inline-end: 4px; }

.media-badge {
  position: absolute;
  inset-block-end: 6px;
  inset-inline-end: 6px;
  background: rgba(0, 0, 0, 0.65);
  color: #fff;
  font-size: 10px;
  font-weight: 500;
  padding: 1px 5px;
  border-radius: 4px;
}
</style>
