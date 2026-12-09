<!--
  =====================================================================
  CHỨC NĂNG FILE: Khung xem trước tệp media trong MediaDetailSidebar.
  =====================================================================
  Hỗ trợ hiển thị ảnh (có phóng to lightbox), video, audio và fallback
  icon theo loại tệp, kèm nhãn Private cho tài nguyên riêng tư.
  =====================================================================
-->
<script setup>
import { ref } from 'vue'
import { extOf, KIND_ICONS, KIND_LABELS } from '../../utils/mediaFormat'

defineProps({
  asset: { type: Object, required: true },
  previewUrl: { type: String, default: null },
  altText: { type: String, default: '' },
  previewFailed: { type: Boolean, default: false },
  canZoom: { type: Boolean, default: false },
})

const emit = defineEmits(['openLightbox', 'preloadFullscreen', 'previewError'])

const wrapRef = ref(null)

function getPreviewEl() {
  return wrapRef.value
}

defineExpose({ getPreviewEl })
</script>

<template>
  <div
    ref="wrapRef"
    class="position-relative rounded overflow-hidden mb-4 border preview-thumb-wrap"
    :class="{ 'preview-thumb-wrap--zoomable': canZoom }"
    @pointerenter="emit('preloadFullscreen')"
  >
    <VImg
      v-if="asset.kind === 'image' && previewUrl && !previewFailed"
      :src="previewUrl"
      :alt="altText || asset.title"
      class="h-100 w-100"
      @click="emit('openLightbox')"
      @error="emit('previewError')"
    />

    <video
      v-else-if="asset.kind === 'video' && previewUrl"
      :src="previewUrl"
      controls
      preload="metadata"
      class="preview-media-el"
    />

    <div
      v-else-if="asset.kind === 'audio'"
      class="preview-fallback d-flex flex-column align-center justify-center pa-4 gap-3"
    >
      <VAvatar
        color="info"
        variant="tonal"
        size="44"
      >
        <VIcon
          icon="tabler-music"
          size="24"
        />
      </VAvatar>
      <audio
        v-if="previewUrl"
        :src="previewUrl"
        controls
        class="w-100"
      />
    </div>

    <div
      v-else
      class="preview-fallback d-flex flex-column align-center justify-center pa-4 text-medium-emphasis gap-2"
    >
      <VAvatar
        color="secondary"
        variant="tonal"
        size="48"
      >
        <VIcon
          :icon="KIND_ICONS[asset.kind] || 'tabler-file'"
          size="24"
        />
      </VAvatar>
      <span class="text-caption font-weight-medium">
        {{ extOf(asset) || KIND_LABELS[asset.kind] || 'MEDIA' }}
      </span>
    </div>

    <VChip
      v-if="asset.visibility === 'private'"
      size="x-small"
      color="warning"
      variant="flat"
      prepend-icon="tabler-lock"
      label
      class="preview-visibility-badge"
    >
      Private
    </VChip>

    <button
      v-if="canZoom"
      type="button"
      class="preview-zoom-btn"
      aria-label="Phóng to xem toàn màn hình"
      title="Phóng to toàn màn hình"
      @click.stop="emit('openLightbox')"
    >
      <VIcon
        icon="tabler-zoom-in"
        size="20"
      />
    </button>
  </div>
</template>

<style scoped lang="scss">
.preview-thumb-wrap {
  background: rgba(var(--v-theme-on-surface), 0.08);
  block-size: 180px;
  inline-size: 100%;
}

.preview-thumb-wrap :deep(.v-img) {
  block-size: 100%;
  inline-size: 100%;
}

.preview-thumb-wrap :deep(.v-responsive__sizer) {
  display: none;
}

.preview-thumb-wrap :deep(.v-img__img),
.preview-fallback,
.preview-media-el {
  block-size: 100%;
  inline-size: 100%;
  object-fit: contain;
}

.preview-visibility-badge {
  position: absolute;
  z-index: 3;
  inset-block-start: 8px;
  inset-inline-start: 8px;
}

.preview-thumb-wrap--zoomable {
  cursor: zoom-in;
}

.preview-thumb-wrap--zoomable::after {
  position: absolute;
  z-index: 1;
  background: rgba(15, 23, 42, 24%);
  content: "";
  inset: 0;
  opacity: 0;
  pointer-events: none;
  transition: opacity 0.18s ease;
}

.preview-thumb-wrap--zoomable:hover::after,
.preview-thumb-wrap--zoomable:focus-within::after {
  opacity: 1;
}

.preview-zoom-btn {
  position: absolute;
  z-index: 2;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  border: 1px solid rgba(255, 255, 255, 35%);
  border-radius: 999px;
  backdrop-filter: blur(4px);
  background: rgba(15, 23, 42, 72%);
  block-size: 40px;
  color: #fff;
  cursor: pointer;
  inline-size: 40px;
  inset-block-start: 50%;
  inset-inline-start: 50%;
  opacity: 0;
  transform: translate(-50%, -50%) scale(0.9);
  transition: opacity 0.18s ease, transform 0.18s ease, background 0.18s ease;
}

.preview-zoom-btn:hover {
  background: rgb(var(--v-theme-primary));
  transform: translate(-50%, -50%) scale(1.06);
}

.preview-zoom-btn:focus-visible {
  opacity: 1;
  outline: 2px solid #fff;
  outline-offset: 2px;
  transform: translate(-50%, -50%) scale(1);
}

.preview-thumb-wrap--zoomable:hover .preview-zoom-btn,
.preview-thumb-wrap--zoomable:focus-within .preview-zoom-btn {
  opacity: 1;
  transform: translate(-50%, -50%) scale(1);
}

@media (hover: none) {
  .preview-zoom-btn {
    opacity: 0.92;
    transform: translate(-50%, -50%) scale(1);
  }
}
</style>
